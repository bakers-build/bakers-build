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
use Drupal\bb_addon\Preview\GateToken;
use Drupal\bb_addon\Preview\PreviewEntries;
use Drupal\bb_addon\Preview\PreviewSettings;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;
use Drupal\bb_inbox\InboxRejected;
use Drupal\bb_inbox\InboxSender;
use Drupal\bb_inbox\Resource\InboxPendingResource;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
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

  /**
   * What the last status line has seen: the waiting is over.
   */
  private const ENDED = 'ended';

  /**
   * The element a poll replaces.
   */
  private const STATUS_ID = 'bb-link-status';

  public function __construct(
    private readonly InboxSender $sender,
    private readonly AddonRepository $repository,
    private readonly AccountInterface $currentUser,
    private readonly TimeInterface $time,
    private readonly PreviewSettings $preview,
    private readonly PreviewEntries $entries,
    private readonly GateToken $gateToken,
    private readonly RequestStack $requestStack,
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
      $container->get(PreviewSettings::class),
      $container->get(PreviewEntries::class),
      $container->get(GateToken::class),
      $container->get('request_stack'),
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
      return $this->outcome(
        $this->t('The runner is offline'),
        $this->t('Nothing was sent. Start the runner, or ask its owner to, then open the link again.'),
      );
    }
    if ($this->repository->resolve($conductor, "links.$key") === NULL) {
      return $this->outcome(
        $this->t('This link is not set up'),
        $this->t('Nothing was sent: the runner offers no link named "@key". Add it under hooks.links in .bakers/project.config.js and restart the runner, or check the address for a typo.', ['@key' => $key]),
      );
    }
    try {
      $message = $this->sender->send($bb_ticket, "links.$key", $request->query->all(), $this->currentUser);
    }
    catch (InboxRejected | AccessException) {
      return $this->outcome(
        $this->t('This link cannot be opened'),
        $this->t("Nothing was sent. The address names an account or a value this link does not accept, or the runner no longer serves this workspace. Use a link the ticket offers, or ask the runner's owner."),
        icon: 'signpost-denied',
      );
    }
    return new RedirectResponse($this->url('link_status', $bb_ticket, $key, $message)->toString());
  }

  /**
   * Shows where the request stands; with `?seen=<status>` answers the poll.
   *
   * The page stays until a slow link answers, and each reload starts the
   * navigation again. So the end first replaces the polling line by one that
   * asks a single time, and only that request gets the reload.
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
   *   The page, the redirect to the link, or the poll's answer: the next
   *   status line, else empty.
   */
  public function status(BbTicketInterface $bb_ticket, string $key, BbInboxMessageInterface $bb_inbox_message, Request $request): array|Response {
    $status = $bb_inbox_message->status();
    $open = in_array($status, [BbInboxMessageInterface::STATUS_PENDING, BbInboxMessageInterface::STATUS_RUNNING], TRUE);
    // Only read here: a later answer still opens.
    $timedOut = $open && (int) $bb_inbox_message->get('created')->value + InboxPendingResource::ANSWER_WINDOW < $this->time->getRequestTime();
    $waiting = $open && !$timedOut;
    if ($request->query->has('seen')) {
      $now = $waiting ? $status : self::ENDED;
      if ($request->query->get('seen') !== $now) {
        return $this->statusLine($bb_ticket, $key, $bb_inbox_message, $now);
      }
      $htmx = $waiting ? new Htmx() : (new Htmx())->refreshHeader(TRUE);
      return new Response('', Response::HTTP_NO_CONTENT, $htmx->getHeaders()->all());
    }
    if ($waiting) {
      return $this->waiting($bb_ticket, $key, $bb_inbox_message);
    }
    $retry = $this->url('link_entry', $bb_ticket, $key)->setOption('query', $bb_inbox_message->payload());
    if ($timedOut) {
      return $this->outcome(
        $this->t('The runner did not answer in time'),
        $this->t('No link arrived within @seconds seconds. By now the environment is often up, so try again.', ['@seconds' => InboxPendingResource::ANSWER_WINDOW]),
        [$this->button($this->t('Try again'), $retry)],
      );
    }
    if ($status === BbInboxMessageInterface::STATUS_FAILED) {
      return $this->failed($bb_inbox_message, $retry);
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
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    if ($this->preview->isPreviewHost($host)) {
      $url = $this->throughGate($bb_ticket, $key, $bb_inbox_message, $url, $host);
    }
    $response = new TrustedRedirectResponse($url);
    $response->headers->set('Cache-Control', 'no-store');
    $response->getCacheableMetadata()->setCacheMaxAge(0);
    return $response;
  }

  /**
   * The preview's gate entry: a short, host-bound token and the path to open.
   *
   * The path is the one a visitor was on when the gate sent them back in,
   * else the answer's own; credentials in the answer never reach the URL.
   */
  private function throughGate(BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message, string $url, string $host): string {
    $this->entries->set($host, (string) $ticket->uuid(), $key, $message->payload());
    $session = $this->requestStack->getSession();
    $saved = (array) $session->get(PreviewGateController::SESSION_KEY, []);
    $parts = parse_url($url);
    $to = $saved[$host] ?? PreviewGateController::onHost(($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : ''));
    unset($saved[$host]);
    $session->set(PreviewGateController::SESSION_KEY, $saved);
    $origin = ($parts['scheme'] ?? 'https') . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $token = $this->gateToken->mint($host, (int) $this->currentUser->id(), 120);
    return $origin . PreviewGateController::ENTRY_PATH . '?' . http_build_query(['t' => $token, 'to' => $to]);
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
   * The waiting page: one heading and the signpost with the status.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function waiting(BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message): array {
    $build = $this->page($this->t('Link is being generated'), [
      [
        '#type' => 'component',
        '#component' => 'bb_theme:zone',
        '#props' => ['inset' => 'none'],
        '#slots' => ['content' => $this->statusLine($ticket, $key, $message, $message->status())],
        // Stays on the page while its content is swapped, so it announces.
        '#attributes' => ['role' => 'status'],
      ],
    ]);
    // Without JavaScript the page reloads itself.
    $build['#attached']['html_head'][] = [
      [
        '#tag' => 'meta',
        '#attributes' => ['http-equiv' => 'refresh', 'content' => self::REFRESH_SECONDS],
        '#noscript' => TRUE,
      ],
      'bb_addon_link_refresh',
    ];
    return $build;
  }

  /**
   * What the runner is doing: a signpost and one line, asking for the next.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $ticket
   *   The ticket.
   * @param string $key
   *   The link key.
   * @param \Drupal\bb_inbox\Entity\BbInboxMessageInterface $message
   *   The message.
   * @param string $seen
   *   The message status the line shows, or self::ENDED.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function statusLine(BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message, string $seen): array {
    $build = $seen === BbInboxMessageInterface::STATUS_PENDING
      ? $this->signpost($this->t('Waiting for the runner'), 'signpost-seeking')
      : $this->signpost($this->t('Starting the environment and creating the link'), 'signpost-near');
    $build['#attributes'] = ['id' => self::STATUS_ID];
    (new Htmx())
      ->get($this->url('link_status', $ticket, $key, $message)->setOption('query', ['seen' => $seen]))
      ->onlyMainContent()
      ->trigger($seen === self::ENDED ? 'load' : self::POLL)
      ->select('#' . self::STATUS_ID)
      ->target('#' . self::STATUS_ID)
      ->swap('outerHTML')
      ->applyTo($build);
    // applyTo() replaces the max-age with the Htmx object's own.
    $build['#cache']['max-age'] = 0;
    return $build;
  }

  /**
   * The page of a failed message, with the runner's reason.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function failed(BbInboxMessageInterface $message, Url $retry): array {
    $reason = rtrim((string) ($message->result()['markdown'] ?? ''), ". \n\r\t");
    return $this->outcome(
      $this->t('The runner could not create the link'),
      ($reason === '' ? $this->t("The link's command failed on the runner's machine") : $reason) . '. ' . $this->t('Fix the cause, then try again.'),
      [$this->button($this->t('Try again'), $retry)],
    );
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
   * @param \Drupal\Core\Url $retry
   *   Where Try again leads.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\Response
   *   The redirect, or the explanation's render array.
   */
  private function answered(BbTicketInterface $ticket, string $key, BbInboxMessageInterface $message, Url $retry): array|Response {
    $answer = LinkAnswer::fromResult($message->result());
    if ($answer->url === NULL) {
      return $this->outcome(
        $this->t('The runner answered without a link'),
        $this->t("The link's command has to print an http:// or https:// address as its last line. Check the command under hooks.links, then try again."),
        [$this->button($this->t('Try again'), $retry)],
      );
    }
    if ($answer->localOnly) {
      return $this->outcome(
        $this->t("This link works only on the runner's machine"),
        $this->t("The link is ready, but no tunnel shares it, so other devices cannot reach it. To share it, set tunnel: true in machine.config.js on that machine, or run bakers ports up in the ticket's worktree there, then try again."),
        [
          $this->button($this->t('Open on this machine'), $this->url('link_follow', $ticket, $key, $message)),
          $this->button($this->t('Try again'), $retry, 'neutral'),
        ],
        'signpost-found',
      );
    }
    return $this->follow($ticket, $key, $message);
  }

  /**
   * A page the wait ends on: what happened, what to do, and the buttons for it.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $message
   *   What happened and what to do; a plain string is printed escaped.
   * @param list<array<string, mixed>> $buttons
   *   The buttons.
   * @param string $icon
   *   The signpost, one of the `bb_theme:empty-state` icons.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function outcome(TranslatableMarkup $title, TranslatableMarkup|string $message, array $buttons = [], string $icon = 'signpost-missing'): array {
    return $this->page($title, [$this->signpost($message, $icon), ...$buttons]);
  }

  /**
   * One page, built like the error pages: its h1 over the content.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title.
   * @param list<array<string, mixed>> $content
   *   The content.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function page(TranslatableMarkup $title, array $content): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:canvas',
      '#title' => $title,
      '#slots' => [
        'header' => [
          '#type' => 'component',
          '#component' => 'bb_theme:text',
          '#props' => ['text' => $title, 'as' => 'h1', 'size' => 'page-title', 'align' => 'center'],
        ],
        'main' => $content,
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * A signpost over one message.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function signpost(TranslatableMarkup|string $message, string $icon): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:empty-state',
      '#props' => ['message' => $message, 'icon' => $icon],
    ];
  }

  /**
   * A link button that loads its target as a full page.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function button(TranslatableMarkup $label, Url $url, string $variant = 'primary'): array {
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
   * The URL of one of the link routes.
   */
  private function url(string $route, BbTicketInterface $ticket, string $key, ?BbInboxMessageInterface $message = NULL): Url {
    $parameters = $ticket->toUrl()->getRouteParameters() + ['key' => $key];
    return Url::fromRoute("bb_addon.$route", $parameters + ($message === NULL ? [] : ['bb_inbox_message' => $message->uuid()]));
  }

}
