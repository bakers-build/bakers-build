<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Controller;

use Drupal\Core\Access\AccessException;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;
use Drupal\bb_inbox\InboxRejected;
use Drupal\bb_inbox\InboxSender;
use Drupal\bb_inbox\InboxWaiter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens a project link: the ticket's runner creates it, the clicker follows.
 *
 * Every open sends a new `links.<key>` message; nothing on the ticket changes.
 */
final class LinkEntryController implements ContainerInjectionInterface {

  use StringTranslationTrait;

  public function __construct(
    private readonly InboxSender $sender,
    private readonly InboxWaiter $waiter,
    private readonly AccountInterface $currentUser,
    private readonly int $waitSeconds,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $wait = $container->getParameter('bb_inbox.send_wait_seconds');
    return new static(
      $container->get('bb_inbox.sender'),
      $container->get('bb_inbox.waiter'),
      $container->get('current_user'),
      is_numeric($wait) ? (int) $wait : 30,
    );
  }

  /**
   * Redirects to a fresh link, or renders a notice why there is none.
   *
   * @param \Drupal\bb_core\Entity\BbTicketInterface $bb_ticket
   *   The ticket.
   * @param string $key
   *   The link key, e.g. `login`.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request; its query is the link's arguments.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\Response
   *   The redirect, or the notice's render array.
   */
  public function open(BbTicketInterface $bb_ticket, string $key, Request $request): array|Response {
    if ($bb_ticket->getConductor()?->getStatus() !== 'online') {
      return $this->notice($this->t('The runner of this ticket is offline. Open the link again once it is back.'));
    }
    try {
      $message = $this->sender->send($bb_ticket, "links.$key", $request->query->all(), $this->currentUser);
    }
    catch (InboxRejected | AccessException $e) {
      return $this->notice($this->t('This link cannot be opened: @reason', ['@reason' => $e->getMessage()]));
    }
    // shortcut: holds the request while the runner answers (bounded by
    // bb_inbox.send_wait_seconds); move to a polling page if that blocks
    // too many PHP workers.
    $message = $this->waiter->await($message, $this->waitSeconds);
    $retry = Url::fromRoute('<current>', [], ['query' => $request->query->all()]);
    $markdown = (string) ($message->result()['markdown'] ?? '');
    if ($message->status() === BbInboxMessageInterface::STATUS_FAILED) {
      return $this->notice($this->t('The runner could not create the link: @reason', ['@reason' => $markdown]), $retry);
    }
    if ($message->status() !== BbInboxMessageInterface::STATUS_DONE) {
      return $this->notice($this->t('The runner did not answer in time.'), $retry);
    }
    $url = self::firstWebLink($markdown);
    if ($url === NULL) {
      return $this->notice($this->t('The runner answered without a link to open.'), $retry);
    }
    $access = $message->result()['access'] ?? NULL;
    if (is_array($access) && is_string($access['user'] ?? NULL) && is_string($access['password'] ?? NULL)) {
      $url = self::withUserinfo($url, $access['user'], $access['password']);
    }
    $response = new TrustedRedirectResponse($url);
    $response->headers->set('Cache-Control', 'no-store');
    $response->getCacheableMetadata()->setCacheMaxAge(0);
    return $response;
  }

  /**
   * The first Markdown link target of the answer, if it is http(s).
   */
  private static function firstWebLink(string $markdown): ?string {
    if (!preg_match('/\[(?:[^\]\\\\]|\\\\.)*\]\((?:<([^>\s]+)>|([^)\s]+))\)/', $markdown, $match)) {
      return NULL;
    }
    $target = $match[1] !== '' ? $match[1] : $match[2];
    $scheme = strtolower((string) parse_url($target, PHP_URL_SCHEME));
    return in_array($scheme, ['http', 'https'], TRUE) ? $target : NULL;
  }

  /**
   * The URL with basic-auth userinfo, the only place the credentials meet it.
   */
  private static function withUserinfo(string $url, string $user, string $password): string {
    return substr_replace($url, rawurlencode($user) . ':' . rawurlencode($password) . '@', strpos($url, '://') + 3, 0);
  }

  /**
   * A warning notice; a retry link opens the link again with a new message.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  private function notice(TranslatableMarkup $text, ?Url $retry = NULL): array {
    $body = ['text' => ['#markup' => $text, '#suffix' => ' ']];
    if ($retry !== NULL) {
      $body['retry'] = ['#type' => 'link', '#title' => $this->t('Try again'), '#url' => $retry];
    }
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:message',
      '#props' => ['status' => 'warning'],
      '#slots' => ['body' => $body],
      '#cache' => ['max-age' => 0],
    ];
  }

}
