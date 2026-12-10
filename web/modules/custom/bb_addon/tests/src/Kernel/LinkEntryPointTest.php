<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_addon\Kernel;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_inbox\Kernel\InboxWorldTrait;
use Drupal\bb_addon\Controller\LinkEntryController;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;
use Drupal\bb_inbox\InboxWaiter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The ticket's link entry point: access, notices and the redirect.
 */
#[Group('bb_addon')]
#[RunTestsInSeparateProcesses]
final class LinkEntryPointTest extends KernelTestBase {

  use AddonFixtureTrait;
  use InboxWorldTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'og', 'file', 'image',
    'serialization', 'jsonapi', 'jsonapi_resources',
    'bb_core', 'bb_inbox', 'bb_addon',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->buildInboxWorld();
    $this->installEntitySchema('bb_addon');
    $user = [
      'type' => 'string',
      'enum' => ['north-lead', 'north-guest'],
      'enumLabels' => ['north-lead' => 'Northside lead', 'north-guest' => 'Northside guest'],
    ];
    $this->storeAddon([
      'name' => 'links',
      'version' => '1.0.0',
      'contract' => 2,
      'label' => 'Links',
      'messages' => [
        'login' => [
          'label' => 'Log in to the preview',
          'access' => 'update',
          'input' => ['type' => 'object', 'required' => ['user'], 'properties' => ['user' => $user]],
        ],
      ],
    ], [$this->conductor]);
  }

  /**
   * Only ticket-update holders reach the route; guests and outsiders do not.
   */
  public function testRouteNeedsTicketUpdateAccess(): void {
    $this->container->get('router.builder')->rebuild();
    $this->fixture('a', 'bb_workspace')->set('slug', 'side-a')->save();
    $parameters = [
      'bb_workspace' => 'side-a',
      'bb_ticket' => $this->ticket->id(),
      'key' => 'login',
    ];
    $access = fn (AccountInterface $account): bool => $this->container->get('access_manager')
      ->checkNamedRoute('bb_addon.link_entry', $parameters, $account);
    self::assertTrue($access($this->contributor));
    self::assertFalse($access($this->guest));
    self::assertFalse($access($this->outsider));
    self::assertFalse($access($this->createAccount('no-membership')));
  }

  /**
   * Offline runner, unknown key and invalid args: a notice and no message.
   */
  public function testRefusalsRenderNoticeAndSendNothing(): void {
    $cases = [
      'unknown key' => ['nope', ['user' => 'north-lead']],
      'unlisted enum value' => ['login', ['user' => 'admin']],
      'unknown arg' => ['login', ['user' => 'north-lead', 'role' => 'x']],
      'missing arg' => ['login', []],
    ];
    foreach ($cases as $case => [$key, $query]) {
      self::assertStringContainsString('This link cannot be opened', $this->noticeText($this->open($key, $query)), $case);
    }
    $this->conductor->set('status', 'offline')->save();
    self::assertStringContainsString('offline', $this->noticeText($this->open('login', ['user' => 'north-lead'])));
    self::assertSame([], $this->messages());
  }

  /**
   * A done answer redirects, uncacheable; the answer stays private.
   */
  public function testAnsweredMessageRedirects(): void {
    $url = 'https://preview.example.test/user/reset/1/abc?destination=/node';
    $this->answerWith('done', "[Log in to the preview]($url)\n_local only — no tunnel runs_");
    $response = $this->open('login', ['user' => 'north-lead']);

    self::assertInstanceOf(TrustedRedirectResponse::class, $response);
    self::assertSame(302, $response->getStatusCode());
    self::assertSame($url, $response->getTargetUrl());
    self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    self::assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());

    $messages = $this->messages();
    self::assertCount(1, $messages);
    $message = reset($messages);
    self::assertSame(['links.login', ['user' => 'north-lead']], [$message->messageId(), $message->payload()]);
    self::assertTrue($message->access('view', $this->contributor), 'The requester reads the answer.');
    self::assertTrue($message->access('view', $this->conductorOwner), 'The runner owner reads the answer.');
    $other = $this->workspaceMember('a', $this->createAccount('contributor-other'), 'contributor');
    self::assertFalse($message->access('view', $other), 'Another update holder does not.');
  }

  /**
   * Access credentials go into the redirect's userinfo, URL-encoded.
   */
  public function testAccessCredentialsGoIntoTheRedirect(): void {
    $this->answerWith('done', '[Log in to the preview](<https://preview.example.test/user/reset/1?x=1#top>)', [
      'user' => 'preview',
      'password' => 'p@ss:w/rd',
    ]);
    $response = $this->open('login', ['user' => 'north-lead']);

    self::assertInstanceOf(TrustedRedirectResponse::class, $response);
    self::assertSame('https://preview:p%40ss%3Aw%2Frd@preview.example.test/user/reset/1?x=1#top', $response->getTargetUrl());
  }

  /**
   * An angle-bracketed target keeps a ")" and the label may hold brackets.
   */
  public function testAngleBracketTargetWithParenthesisAndEscapedLabel(): void {
    $url = 'https://preview.example.test/a(b)?x=1';
    $this->answerWith('done', "[Log \\[in\\] now](<$url>)");
    $response = $this->open('login', ['user' => 'north-lead']);

    self::assertInstanceOf(TrustedRedirectResponse::class, $response);
    self::assertSame($url, $response->getTargetUrl());
  }

  /**
   * A non-web link, no link or a failed answer: a notice with a retry.
   */
  public function testUnusableAnswersRenderNoticeWithRetry(): void {
    $cases = [
      ['done', '[Log in](javascript:alert(1))', 'without a link'],
      ['done', 'Logged in, somewhere.', 'without a link'],
      ['done', '[Log in](/user/reset/1)', 'without a link'],
      ['failed', 'The ticket has no worktree on this runner.', 'no worktree'],
    ];
    foreach ($cases as [$status, $markdown, $expected]) {
      $this->answerWith($status, $markdown);
      $build = $this->open('login', ['user' => 'north-lead']);
      self::assertStringContainsString($expected, $this->noticeText($build));
      self::assertIsArray($build);
      self::assertArrayHasKey('retry', $build['#slots']['body']);
    }
  }

  /**
   * Opens the link as the contributor.
   *
   * @param string $key
   *   The link key.
   * @param array<string, mixed> $query
   *   The link arguments.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\Response
   *   What the controller returned.
   */
  private function open(string $key, array $query): array|Response {
    $this->container->get('current_user')->setAccount($this->contributor);
    return LinkEntryController::create($this->container)->open($this->reloadTicket(), $key, Request::create('/', 'GET', $query));
  }

  /**
   * Makes the waiter answer the sent message as the runner owner, at once.
   *
   * @param string $status
   *   The answer status.
   * @param string $markdown
   *   The answer markdown.
   * @param array<string, string>|null $access
   *   Access credentials of the answer, if any.
   */
  private function answerWith(string $status, string $markdown, ?array $access = NULL): void {
    $result = ['markdown' => $markdown] + ($access === NULL ? [] : ['access' => $access]);
    $answer = fn (BbInboxMessageInterface $message) => self::assertSame([], $this->writeResult($message, $status, $result));
    $this->container->set('bb_inbox.waiter', new class($this->container->get('entity_type.manager'), $answer) extends InboxWaiter {

      /**
       * Keeps the answer to write on await.
       */
      public function __construct(EntityTypeManagerInterface $entity_type_manager, private readonly \Closure $answer) {
        parent::__construct($entity_type_manager);
      }

      /**
       * {@inheritdoc}
       */
      public function await(BbInboxMessageInterface $message, int $seconds): BbInboxMessageInterface {
        ($this->answer)($message);
        return parent::await($message, 0);
      }

    });
  }

  /**
   * The text of a notice the controller returned.
   *
   * @param array<string, mixed>|\Symfony\Component\HttpFoundation\Response $build
   *   The controller's result.
   */
  private function noticeText(array|Response $build): string {
    self::assertIsArray($build, 'A notice, not a response.');
    self::assertSame('bb_theme:message', $build['#component']);
    return (string) $build['#slots']['body']['text']['#markup'];
  }

  /**
   * Every stored inbox message.
   *
   * @return \Drupal\bb_inbox\Entity\BbInboxMessageInterface[]
   *   The messages.
   */
  private function messages(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_inbox_message');
    $storage->resetCache();
    return array_values(array_filter(
      $storage->loadMultiple(),
      static fn ($message): bool => $message instanceof BbInboxMessageInterface,
    ));
  }

  /**
   * Reloads the ticket, so a conductor change made after setUp() is seen.
   */
  private function reloadTicket(): BbTicketInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('bb_ticket');
    $storage->resetCache([$this->ticket->id()]);
    $ticket = $storage->load($this->ticket->id());
    assert($ticket instanceof BbTicketInterface);
    return $ticket;
  }

}
