<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Access\AccessException;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Htmx\Htmx;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_addon\AddonRepository;
use Drupal\bb_addon\LinkAnswer;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;
use Drupal\bb_inbox\InboxRejected;
use Drupal\bb_inbox\InboxSender;
use Drupal\bb_inbox\Resource\InboxPendingResource;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens a project link: the ticket's runner creates it, the clicker follows.
 *
 * Every open sends a new `links.<key>` message; its page follows the message
 * status and no request waits for the runner.
 */
final class LinkEntryController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  /**
   * How often a waiting page looks again: as htmx trigger, and without it.
   */
  private const POLL = 'every 3s';
  private const REFRESH_SECONDS = '3';

  public function __construct(
    private readonly InboxSender $sender,
    private readonly AddonRepository $repository,
    private readonly AccountInterface $currentUser,
    private readonly TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('bb_inbox.sender'),
      $container->get('bb_addon.repository'),
      $container->get('current_user'),
      $container->get('datetime.time'),
    );
  }

  /**
   * Sends the message and goes to its page, or explains why it cannot.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $bb_ticket
   *   The ticket.
   * @param string $key
   *   The link key, e.g. `login`.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request; its query is the link's arguments.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\Response
   *   The redirect, or the explanation's render array.
   */
  public function open(BbTicketInterface $bb_ticket, string $key, Request $request): array|Response {
    $conductor = $bb_ticket->getConductor();
    if ($conductor?->getStatus() !== 'online') {
      return $this->page(
        $this->t('The runner is offline'),
        $this->t('Nothing was sent: no runner is online for this ticket.'),
        [$this->text($this->t('The runner creates the link on its own machine, so it has to be running. Start it, or ask its owner to, then open the link again.'))],
      );
    }
    if ($this->repository->resolve($conductor, "links.$key") === NULL) {
      return $this->page(
        $this->t('This link is not set up'),
        $this->t('Nothing was sent: the runner of this ticket offers no link named "@key".', ['@key' => $key]),
        [$this->text($this->t("Links are configured under hooks.links in the project's .bakers/project.config.js. Add the link there and restart the runner, or check the address for a typo."))],
      );
    }
    try {
      $message = $this->sender->send($bb_ticket, "links.$key", $request->query->all(), $this->currentUser);
    }
    catch (InboxRejected | AccessException $e) {
      return $this->page(
        $this->t('This link cannot be opened'),
        $this->t('Nothing was sent: the request was refused.'),
        [
          $this->text($e->getMessage()),
          $this->text($this->t('The address names an account or an argument this link does not accept. Use a link the ticket offers, or check the address.')),
        ],
      );
    }
    return new RedirectResponse($this->url('link_status', $bb_ticket, $key, $message)->toString());
  }

  /**
   * Shows where the request stands; with `?seen=<status>` answers the poll.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $bb_ticket
   *   The ticket.
   * @param string $key
   *   The link key.
   * @param \Drupal\bb_inbox\Entity\BbInboxMessageInterface $bb_inbox_message
   *   The message the entry sent.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\Response
   *   The page, or the poll's empty answer.
   */
  public function status(BbTicketInterface $bb_ticket, string $key, BbInboxMessageInterface $bb_inbox_message, Request $request): array|Response {
    $status = $bb_inbox_message->status();
    $open = in_array($status, [BbInboxMessageInterface::STATUS_PENDING, BbInboxMessageInterface::STATUS_RUNNING], TRUE);
    // Only read here: a later answer still opens.
    $timedOut = $open && (int) $bb_inbox_message->get('created')->value + InboxPendingResource::ANSWER_WINDOW < $this->time->getRequestTime();
    if ($request->query->has('seen')) {
      $changed = $timedOut || $request->query->get('seen') !== $status;
      $htmx = $changed ? (new Htmx())->refreshHeader(TRUE) : new Htmx();
      return new Response('', Response::HTTP_NO_CONTENT, $htmx->getHeaders()->all());
    }
    if ($open && !$timedOut) {
      return $this->waiting($bb_ticket, $key, $bb_inbox_message);
    }
    $retry = $this->button($this->t('Try again'), $this->url('link_entry', $bb_ticket, $key)->setOption('query', $bb_inbox_message->payload()));
    if ($timedOut) {
      return $this->page(
        $this->t('The runner did not answer in time'),
        $this->t('No link arrived within @seconds seconds.', ['@seconds' => InboxPendingResource::ANSWER_WINDOW]),
        [
          $this->text($this->t('The runner may be busy, or the environment takes long to start. Trying again sends a new request; by then the environment is often up.')),
          $retry,
        ],
      );
    }
    if ($status === BbInboxMessageInterface::STATUS_FAILED) {
      return $this->page(
        $this->t('The runner could not create the link'),
        $this->t("The link's command failed on the runner's machine."),
        [
          $this->text((string) ($bb_inbox_message->result()['markdown'] ?? '')),
          $this->text($this->t('Fix the cause named above, then try again.')),
          $retry,
        ],
      );
    }
    return $this->answered($bb_ticket, $key, $bb_inbox_message, $retry);
  }

  /**
   * Redirects to the runner's link, or back to the status page without one.
   */
  public function follow(BbTicketInterface $bb_ticket, string $key, BbInboxMessageInterface $bb_inbox_message): Response {
    $url = $bb_inbox_message->status() === BbInboxMessageInterface::STATUS_DONE
      ? LinkAnswer::fromResult($bb_inbox_message->result())->url
      : NULL;
    if ($url === NULL) {
      return new RedirectResponse($this->url('link_status', $bb_ticket, $key, $bb_inbox_message)->toString());
    }
    $response = new TrustedRedirectResponse($url);
    $response->headers->set('Cache-Control', 'no-store');
    $response->getCacheableMetadata()->setCacheMaxAge(0);
    return $response;
  }

  /**
   * Only this ticket's message for this link, and only for who may view it.
   */
  public function access(BbTicketInterface $bb_ticket, string $key, BbInboxMessageInterface $bb_inbox_message, AccountInterface $account): AccessResultInterface {
    $belongs = $bb_inbox_message->ticket()?->id() === $bb_ticket->id() && $bb_inbox_message->messageId() === "links.$key";
    return AccessResult::allowedIf($belongs)
      ->addCacheableDependency($bb_inbox_message)
      ->andIf($bb_inbox_message->access('view', $account, TRUE));
  }

  /**
   * The progress page: it polls, or reloads itself without JavaScript.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function waiting(BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message): array {
    $status = $message->status();
    $build = $this->page(
      $this->t('Opening the link'),
      $this->t('The runner of this ticket is creating a fresh link for you. This page goes there by itself.'),
      [
        $this->steps($status === BbInboxMessageInterface::STATUS_PENDING ? 0 : 1),
        $this->text($this->t('A first start can take a minute or two. You can leave this page open.')),
      ],
    );
    (new Htmx())
      ->get($this->url('link_status', $ticket, $key, $message)->setOption('query', ['seen' => $status]))
      ->trigger(self::POLL)
      ->swap('none')
      ->applyTo($build);
    // applyTo() replaces the page's max-age with the Htmx object's own.
    $build['#cache']['max-age'] = 0;
    return $this->refresh($build, self::REFRESH_SECONDS, TRUE);
  }

  /**
   * The page of a done message: on to the link, or why that stops here.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string $key
   *   The link key.
   * @param \Drupal\bb_inbox\Entity\BbInboxMessageInterface $message
   *   The done message.
   * @param array<string, mixed> $retry
   *   The Try again button.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function answered(BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message, array $retry): array {
    $answer = LinkAnswer::fromResult($message->result());
    if ($answer->url === NULL) {
      return $this->page(
        $this->t('The runner answered without a link'),
        $this->t('The answer holds no web address to open.'),
        [
          $this->text($this->t("The link's command has to print an http:// or https:// address as its last line. Check the command under hooks.links, then try again.")),
          $retry,
        ],
      );
    }
    $follow = $this->url('link_follow', $ticket, $key, $message);
    if ($answer->localOnly) {
      return $this->page(
        $this->t("This link works only on the runner's machine"),
        $this->t('The link is ready, but no tunnel shares it, so other devices cannot reach it.'),
        [
          $this->text($this->t("To share it, set tunnel: true in machine.config.js on the runner's machine, or run bakers ports up in the ticket's worktree there. Then try again.")),
          $this->button($this->t('Open on this machine'), $follow, 'primary'),
          $retry,
        ],
      );
    }
    $build = $this->page(
      $this->t('Your link is ready'),
      $this->t('You are being redirected.'),
      [$this->steps(2), $this->button($this->t('Open link'), $follow, 'primary')],
    );
    return $this->refresh($build, '1;url=' . $follow->toString(), FALSE);
  }

  /**
   * The three steps; those before the current one are done.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function steps(int $current): array {
    $titles = [
      $this->t('Request sent'),
      $this->t('Runner prepares the environment (may start DDEV)'),
      $this->t('Link ready, redirecting…'),
    ];
    $items = [];
    foreach ($titles as $index => $title) {
      $items[] = ['title' => (string) $title] + match ($index <=> $current) {
        -1 => ['icon' => 'check', 'meta' => (string) $this->t('Done')],
        0 => ['tone' => 'running', 'meta' => (string) $this->t('In progress')],
        1 => ['tone' => 'neutral', 'meta' => (string) $this->t('Next')],
      };
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:trail',
      '#props' => ['label' => (string) $this->t('Progress'), 'items' => $items],
    ];
  }

  /**
   * One page: its h1, what happened, and the rest of the content.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $description
   *   What happened, in one line.
   * @param list<array<string, mixed>> $content
   *   The explanation, steps and buttons.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function page(TranslatableMarkup $title, TranslatableMarkup $description, array $content): array {
    $heading = $this->text($title);
    $heading['#props'] = ['as' => 'h1', 'size' => 'section-title'] + $heading['#props'];
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:zone',
      '#title' => $title,
      '#props' => ['inset' => 'none', 'gap' => 'md'],
      '#slots' => ['content' => [$heading, $this->text($description), ...$content]],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * A paragraph; a plain string is printed escaped.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function text(TranslatableMarkup|string $text): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:text',
      '#props' => ['text' => $text],
    ];
  }

  /**
   * A link button that loads its target as a full page.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function button(TranslatableMarkup $label, Url $url, string $variant = 'neutral'): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#variant' => $variant,
      '#props' => [
        'label' => $label,
        'href' => $url->toString(),
      ],
      '#attributes' => ['data-hx-boost' => 'false'],
    ];
  }

  /**
   * Adds a meta refresh to the page's head.
   *
   * @param array<string, mixed> $build
   *   The page.
   * @param string $content
   *   The meta element's content: seconds, and where to go.
   * @param bool $noscript
   *   Whether it counts only without JavaScript.
   *
   * @return array<string, mixed>
   *   The page.
   */
  private function refresh(array $build, string $content, bool $noscript): array {
    $meta = ['#tag' => 'meta', '#attributes' => ['http-equiv' => 'refresh', 'content' => $content]];
    $build['#attached']['html_head'][] = [$meta + ($noscript ? ['#noscript' => TRUE] : []), 'bb_addon_link_refresh'];
    return $build;
  }

  /**
   * The URL of one of the link routes.
   */
  private function url(string $route, BbTicketInterface $ticket, string $key, ?BbInboxMessageInterface $message = NULL): Url {
    $parameters = $ticket->toUrl()->getRouteParameters() + ['key' => $key];
    return Url::fromRoute("bb_addon.$route", $parameters + ($message === NULL ? [] : ['bb_inbox_message' => $message->uuid()]));
  }

}
