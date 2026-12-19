<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_addon\Kernel;

use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_inbox\Kernel\InboxWorldTrait;
use Drupal\bb_addon\Controller\LinkEntryController;
use Drupal\bb_addon\LinkAnswerGateInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_inbox\Entity\BbInboxMessageInterface;
use Drupal\bb_inbox\Resource\InboxPendingResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The ticket's link pages: sending, progress, outcomes, redirect and access.
 */
#[Group('bb_addon')]
#[RunTestsInSeparateProcesses]
final class LinkEntryPointTest extends KernelTestBase {

  use AddonFixtureTrait;
  use InboxWorldTrait;

  private const TARGET = 'https://preview.example.test/user/reset/1?x=1';
  private const ANSWER = '[Log in to the preview](<' . self::TARGET . '>)';
  private const WAITING = [
    'pending' => 'Waiting for the runner',
    'running' => 'Starting the environment and creating the link',
  ];

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og', 'file', 'image',
    'serialization', 'jsonapi', 'jsonapi_resources',
    'island', 'ui_patterns', 'bb_core', 'bb_inbox', 'bb_addon',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->buildInboxWorld();
    $this->installEntitySchema('bb_addon');
    $this->container->get('theme_installer')->install(['bb_theme']);
    $this->config('system.theme')->set('default', 'bb_theme')->save();
    $this->fixture('a', 'bb_workspace')->set('slug', 'side-a')->save();
    $this->container->get('router.builder')->rebuild();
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
   * Only ticket-update holders reach the entry; guests and outsiders do not.
   */
  public function testEntryNeedsTicketUpdateAccess(): void {
    self::assertTrue($this->allowed('link_entry', $this->contributor));
    self::assertFalse($this->allowed('link_entry', $this->guest));
    self::assertFalse($this->allowed('link_entry', $this->outsider));
    self::assertFalse($this->allowed('link_entry', $this->createAccount('no-membership')));
  }

  /**
   * Status and redirect belong to the sender, not to every update holder.
   */
  public function testAnswerRoutesNeedAccessToTheMessage(): void {
    $message = $this->send($this->contributor, 'links.login', ['user' => 'north-lead']);
    $other = $this->workspaceMember('a', $this->createAccount('contributor-other'), 'contributor');
    foreach (['link_status', 'link_follow'] as $route) {
      self::assertTrue($this->allowed($route, $this->contributor, $message), "$route: sender");
      self::assertFalse($this->allowed($route, $other, $message), "$route: other contributor");
      self::assertFalse($this->allowed($route, $this->guest, $message), "$route: guest");
      self::assertFalse($this->allowed($route, $this->outsider, $message), "$route: outsider");
    }
  }

  /**
   * A message of another ticket, addon or link key is not served.
   */
  public function testAnswerRoutesRefuseForeignMessages(): void {
    $this->storeAddon([
      'name' => 'demo',
      'version' => '1.0.0',
      'contract' => 2,
      'label' => 'Demo',
      'messages' => ['login' => ['label' => 'Demo', 'access' => 'update']],
    ], [$this->conductor]);
    $second = $this->createEntity('bb_ticket', [
      'project_id' => $this->fixture('a', 'bb_project')->id(),
      'title' => 'Second',
      'conductor_id' => $this->conductor->id(),
    ]);
    self::assertInstanceOf(BbTicketInterface::class, $second);
    $login = $this->send($this->contributor, 'links.login', ['user' => 'north-lead']);
    $foreign = [
      'other ticket' => [$this->send($this->contributor, 'links.login', ['user' => 'north-lead'], $second), 'login'],
      'other addon' => [$this->send($this->contributor, 'demo.login'), 'login'],
      'other key' => [$login, 'preview'],
    ];
    foreach (['link_status', 'link_follow'] as $route) {
      foreach ($foreign as $case => [$message, $key]) {
        self::assertFalse($this->allowed($route, $this->contributor, $message, $key), "$route: $case");
      }
    }
  }

  /**
   * Opening sends one message and goes to its page without an answer.
   */
  public function testOpenSendsOneMessageAndShowsItsPage(): void {
    $response = $this->open('login', ['user' => 'north-lead']);

    $messages = $this->messages();
    self::assertCount(1, $messages);
    $message = reset($messages);
    self::assertSame('pending', $message->status());
    self::assertSame(['links.login', ['user' => 'north-lead']], [$message->messageId(), $message->payload()]);
    self::assertInstanceOf(Response::class, $response);
    self::assertSame(302, $response->getStatusCode());
    self::assertStringEndsWith('/link/login/' . $message->uuid(), (string) $response->headers->get('Location'));
  }

  /**
   * Waiting is one state: a heading and one status line; reading sends nothing.
   */
  public function testWaitingPageShowsOneState(): void {
    $message = $this->sent();
    foreach (self::WAITING as $status => $text) {
      if ($status === 'running') {
        self::assertSame([], $this->writeResult($message, $status, NULL));
      }
      $page = $this->page($message);
      self::assertSame('Link is being generated', $page->filter('h1')->text());
      self::assertSame($text, $page->filter('[role=status]')->text());
      self::assertCount(1, $page->filter('[role=status] svg[aria-hidden=true]'), "$status: the signpost is decoration.");
      self::assertCount(1, $page->filter('p'), "$status: the status is the only text.");
      self::assertCount(0, $page->filter('ol, a, button'), "$status: nothing else to read or press.");
    }
    self::assertCount(1, $this->messages());
  }

  /**
   * The status line polls for itself; without JavaScript the page refreshes.
   */
  public function testWaitingPagePollsAndRefreshes(): void {
    $message = $this->sent();
    foreach (array_keys(self::WAITING) as $status) {
      if ($status === 'running') {
        $this->writeResult($message, $status, NULL);
      }
      $page = $this->page($message);
      self::assertCount(1, $page->filter('[data-hx-get]'));
      // The live region itself stays on the page when the line is replaced.
      $poll = $page->filter('[role=status] > div > #bb-link-status');
      self::assertCount(1, $poll);
      self::assertStringContainsString("seen=$status", (string) $poll->attr('data-hx-get'));
      self::assertSame('every 3s', $poll->attr('data-hx-trigger'));
      self::assertSame('#bb-link-status', $poll->attr('data-hx-select'));
      self::assertSame('#bb-link-status', $poll->attr('data-hx-target'));
      self::assertStringStartsWith('outerHTML', (string) $poll->attr('data-hx-swap'));
      [$refresh] = $this->refresh($message);
      self::assertTrue($refresh['#noscript']);
      self::assertSame('3', $refresh['#attributes']['content']);
    }
  }

  /**
   * The poll is empty without a change, and brings the next status line.
   */
  public function testPollReportsOnlyChanges(): void {
    $message = $this->sent();
    $this->assertUnchanged($message, 'pending');

    $this->writeResult($message, 'running', NULL);
    $line = $this->crawl($this->statusAnswer($message, ['seen' => 'pending']));
    self::assertSame(self::WAITING['running'], $line->filter('body > #bb-link-status')->text());
    self::assertStringContainsString('seen=running', (string) $line->filter('#bb-link-status')->attr('data-hx-get'));
    self::assertCount(0, $line->filter('h1, [role=status]'), 'Only the line is replaced.');
    $this->assertUnchanged($message, 'running');

    $this->age($message);
    $this->assertReloadsOnce($message, 'running');
    self::assertCount(1, $this->messages());
  }

  /**
   * An answer reloads the page, also when the runner never reported a start.
   */
  public function testPollReloadsOnceAnswered(): void {
    foreach (['done', 'failed'] as $status) {
      $this->assertReloadsOnce($this->sent($status, self::ANSWER), 'pending');
    }
  }

  /**
   * The status page of a done message opens the link, as often as it is read.
   */
  public function testDoneStatusPageOpensTheLink(): void {
    $message = $this->sent('done', self::ANSWER);
    foreach (['first', 'again'] as $visit) {
      $this->assertOpens(self::TARGET, $this->statusAnswer($message), $visit);
    }
    self::assertCount(1, $this->messages());
  }

  /**
   * A protected link stops on its page with its access to copy, then opens.
   *
   * The credentials never join the URL: a page opened as `user:pass@host`
   * cannot rewrite its own history, which every htmx click does.
   */
  public function testProtectedLinkShowsItsAccess(): void {
    $message = $this->sent('done', self::ANSWER, ['user' => 'preview', 'password' => 'p@ss:w/rd']);
    $page = $this->page($message);
    self::assertSame('The preview asks for a password', $page->filter('h1')->text());
    self::assertSame(['preview', 'p@ss:w/rd'], $page->filter('pre code')->each(static fn(Crawler $code): string => $code->text()));
    self::assertStringContainsString('Open', $page->filter('a[href$="/' . $message->uuid() . '/open"]')->text());
    self::assertStringNotContainsString('@preview.example.test', $page->html());
    self::assertSame([], $this->refresh($message));
  }

  /**
   * Following a done message redirects, uncacheable, without credentials.
   */
  public function testFollowRedirectsToTheLink(): void {
    $message = $this->sent('done', self::ANSWER, ['user' => 'preview', 'password' => 'p@ss:w/rd']);
    $this->assertOpens(self::TARGET, $this->follow($message));
  }

  /**
   * Without a gate module every link opens directly, a preview zone or not.
   */
  public function testFollowWithoutGateOpensTheLinkDirectly(): void {
    self::assertFalse($this->container->has(LinkAnswerGateInterface::class));
    $this->setSetting('bakers_preview', ['domain' => 'example.test', 'secret' => 's']);
    $this->assertOpens(self::TARGET, $this->follow($this->sent('done', self::ANSWER)));
  }

  /**
   * Without a link to open, following leads back to the status page.
   */
  public function testFollowWithoutLinkShowsTheStatus(): void {
    $messages = [$this->sent(), $this->sent('failed', self::ANSWER), $this->sent('done', 'No link here.')];
    foreach ($messages as $message) {
      $location = (string) $this->follow($message)->headers->get('Location');
      self::assertStringEndsWith('/link/login/' . $message->uuid(), $location);
    }
  }

  /**
   * Refused before sending: an explained page and no message.
   *
   * @param string $key
   *   The link key.
   * @param array<string, string> $query
   *   The link arguments.
   * @param string $title
   *   The page title.
   */
  #[DataProvider('refusalProvider')]
  public function testRefusalsAreExplainedAndSendNothing(string $key, array $query, string $title): void {
    $this->assertOutcome($title, $this->crawl($this->open($key, $query)));
    self::assertSame([], $this->messages());
  }

  /**
   * Requests the server refuses, and the page each one gets.
   *
   * @return array<string, array{string, array<string, string>, string}>
   *   Key, query and title.
   */
  public static function refusalProvider(): array {
    return [
      'unknown key' => ['nope', ['user' => 'north-lead'], 'This link is not set up'],
      'unknown account' => ['login', ['user' => 'admin'], 'This link cannot be opened'],
      'unknown argument' => ['login', ['user' => 'north-lead', 'role' => 'x'], 'This link cannot be opened'],
      'missing argument' => ['login', [], 'This link cannot be opened'],
    ];
  }

  /**
   * A refusal says what to do, not which schema rule refused it.
   */
  public function testRefusalReadsWithoutSchemaTerms(): void {
    $page = $this->crawl($this->open('login', ['user' => 'admin']));
    self::assertStringContainsString('Use a link the ticket offers', $page->text());
    self::assertStringNotContainsString('payload', $page->text());
    self::assertStringNotContainsString('north-lead', $page->text());
  }

  /**
   * A runner whose owner left the workspace is named as a possible cause.
   */
  public function testRunnerThatLeftTheWorkspaceIsExplained(): void {
    $this->conductor->set('owner_user_id', $this->outsider->id())->save();
    $page = $this->crawl($this->open('login', ['user' => 'north-lead']));
    $this->assertOutcome('This link cannot be opened', $page);
    self::assertStringContainsString('the runner no longer serves this workspace', $page->text());
    self::assertSame([], $this->messages());
  }

  /**
   * A link key from the address reads as typed and is never markup.
   */
  public function testUnknownKeyIsEscapedOnce(): void {
    $page = $this->crawl($this->open("a'<b>", []));
    self::assertStringContainsString("\"a'<b>\"", $page->text());
    self::assertCount(0, $page->filter('b'));
  }

  /**
   * An offline or missing runner: explained, and no message.
   */
  public function testOfflineRunnerIsExplainedAndSendsNothing(): void {
    $this->conductor->set('status', 'offline')->save();
    $this->assertOutcome('The runner is offline', $this->crawl($this->open('login', ['user' => 'north-lead'])));
    $this->reloadTicket()->set('conductor_id', NULL)->save();
    $this->assertOutcome('The runner is offline', $this->crawl($this->open('login', ['user' => 'north-lead'])));
    self::assertSame([], $this->messages());
  }

  /**
   * A failed or unusable answer is explained and can be tried again.
   */
  public function testUnusableAnswersOfferTryAgain(): void {
    $failed = $this->page($this->sent('failed', "No <b>worktree</b> on Kim's runner"));
    $this->assertOutcome('The runner could not create the link', $failed);
    self::assertSame("No <b>worktree</b> on Kim's runner. Fix the cause, then try again.", $failed->filter('p')->text());
    self::assertCount(0, $failed->filter('b'), 'The reason is text, not markup.');
    $this->assertTryAgain($failed);

    $silent = $this->page($this->sent('failed', ''));
    self::assertSame("The link's command failed on the runner's machine. Fix the cause, then try again.", $silent->filter('p')->text());

    $empty = $this->page($this->sent('done', '[Log in](javascript:alert(1))'));
    $this->assertOutcome('The runner answered without a link', $empty);
    self::assertStringNotContainsString('javascript:alert', $empty->html());
    $this->assertTryAgain($empty);
  }

  /**
   * A message left pending or running past the answer window timed out.
   */
  public function testNoAnswerTimesOut(): void {
    foreach (['pending', 'running'] as $status) {
      $message = $this->sent();
      if ($status === 'running') {
        $this->writeResult($message, $status, NULL);
      }
      $page = $this->page($this->age($message));
      $this->assertOutcome('The runner did not answer in time', $page);
      $this->assertTryAgain($page);
      self::assertCount(0, $page->filter('[data-hx-get]'), 'A page that gave up stops polling.');
      self::assertSame([], $this->refresh($message));
      self::assertSame($status, $this->reloadMessage($message)->status(), 'Reading changes nothing.');
    }
  }

  /**
   * A late answer still opens.
   */
  public function testLateAnswerStillOpens(): void {
    $message = $this->age($this->sent('done', self::ANSWER));
    $this->assertOpens(self::TARGET, $this->statusAnswer($message));
  }

  /**
   * A local-only link stops on its page, with a way to open it anyway.
   */
  public function testLocalOnlyLinkIsExplained(): void {
    $message = $this->sent('done', self::ANSWER . "\n\n_local only — no tunnel runs_");
    $page = $this->page($message);
    $this->assertOutcome("This link works only on the runner's machine", $page);
    self::assertStringContainsString('tunnel: true', $page->text());
    self::assertStringContainsString('Open on this machine', $page->filter('a[href$="/' . $message->uuid() . '/open"]')->text());
    self::assertStringNotContainsString('preview.example.test', $page->html());
    self::assertSame([], $this->refresh($message));
    $this->assertTryAgain($page);
  }

  /**
   * Whether the account may open a link route of the ticket.
   */
  private function allowed(string $route, AccountInterface $account, ?BbInboxMessageInterface $message = NULL, string $key = 'login'): bool {
    $parameters = ['bb_workspace' => 'side-a', 'bb_ticket' => $this->ticket->id(), 'key' => $key];
    if ($message !== NULL) {
      $parameters['bb_inbox_message'] = $message->uuid();
    }
    return $this->container->get('access_manager')->checkNamedRoute("bb_addon.$route", $parameters, $account);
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
   * A sent login message, answered as the runner owner unless pending.
   *
   * @param string $status
   *   The status.
   * @param string $markdown
   *   The answer markdown.
   * @param array<string, string>|null $access
   *   Access credentials of the answer, if any.
   */
  private function sent(string $status = 'pending', string $markdown = '', ?array $access = NULL): BbInboxMessageInterface {
    $message = $this->send($this->contributor, 'links.login', ['user' => 'north-lead']);
    if ($status !== 'pending') {
      $result = ['markdown' => $markdown] + ($access === NULL ? [] : ['access' => $access]);
      self::assertSame([], $this->writeResult($message, $status, $result));
    }
    return $message;
  }

  /**
   * Moves the sending time just past the answer window.
   */
  private function age(BbInboxMessageInterface $message): BbInboxMessageInterface {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $message->set('created', $now - InboxPendingResource::ANSWER_WINDOW - 1)->save();
    return $message;
  }

  /**
   * The status route's answer, as the contributor.
   *
   * @param \Drupal\bb_inbox\Entity\BbInboxMessageInterface $message
   *   The message.
   * @param array<string, string> $query
   *   The query.
   *
   * @return array<string, mixed>|\Symfony\Component\HttpFoundation\Response
   *   What the controller returned.
   */
  private function statusAnswer(BbInboxMessageInterface $message, array $query = []): array|Response {
    $this->container->get('current_user')->setAccount($this->contributor);
    return LinkEntryController::create($this->container)
      ->status($this->reloadTicket(), 'login', $this->reloadMessage($message), Request::create('/', 'GET', $query));
  }

  /**
   * The poll's answer is empty and asks for nothing.
   */
  private function assertUnchanged(BbInboxMessageInterface $message, string $seen): void {
    $this->assertEmptyAnswer(NULL, $message, $seen);
  }

  /**
   * The poll ends: the next line asks a single time, and that answer reloads.
   *
   * The page stays until a slow link answers; a poll that went on would start
   * the navigation again each time.
   */
  private function assertReloadsOnce(BbInboxMessageInterface $message, string $seen): void {
    $line = $this->crawl($this->statusAnswer($message, ['seen' => $seen]))->filter('body > #bb-link-status');
    self::assertSame(self::WAITING['running'], $line->text());
    self::assertSame('load', $line->attr('data-hx-trigger'));
    self::assertStringContainsString('seen=ended', (string) $line->attr('data-hx-get'));
    $this->assertEmptyAnswer('true', $message, 'ended');
  }

  /**
   * The answer is an empty 204 with the given `HX-Refresh`.
   */
  private function assertEmptyAnswer(?string $refresh, BbInboxMessageInterface $message, string $seen): void {
    $response = $this->statusAnswer($message, ['seen' => $seen]);
    self::assertInstanceOf(Response::class, $response);
    self::assertSame([204, ''], [$response->getStatusCode(), $response->getContent()]);
    self::assertSame($refresh, $response->headers->get('HX-Refresh'));
  }

  /**
   * The answer is an uncacheable redirect to the URL.
   *
   * @param string $url
   *   The expected target, credentials included.
   * @param array<string, mixed>|\Symfony\Component\HttpFoundation\Response $response
   *   What the controller returned.
   * @param string $case
   *   Names the case in a failure.
   */
  private function assertOpens(string $url, array|Response $response, string $case = ''): void {
    self::assertInstanceOf(TrustedRedirectResponse::class, $response, $case);
    self::assertSame([302, $url], [$response->getStatusCode(), $response->getTargetUrl()], $case);
    self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    self::assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());
  }

  /**
   * The rendered status page.
   */
  private function page(BbInboxMessageInterface $message): Crawler {
    return $this->crawl($this->statusAnswer($message));
  }

  /**
   * The meta refresh elements the status page adds to the head.
   *
   * @return list<array<string, mixed>>
   *   The elements.
   */
  private function refresh(BbInboxMessageInterface $message): array {
    $build = $this->statusAnswer($message);
    self::assertIsArray($build);
    return array_column($build['#attached']['html_head'] ?? [], 0);
  }

  /**
   * Where following the message leads.
   */
  private function follow(BbInboxMessageInterface $message): Response {
    return LinkEntryController::create($this->container)->follow($this->reloadTicket(), 'login', $this->reloadMessage($message));
  }

  /**
   * Renders a page the controller returned.
   *
   * @param array<string, mixed>|\Symfony\Component\HttpFoundation\Response $build
   *   The controller's result.
   */
  private function crawl(array|Response $build): Crawler {
    self::assertIsArray($build, 'A page, not a response.');
    self::assertSame(0, $build['#cache']['max-age']);
    return new Crawler((string) $this->container->get('renderer')->renderInIsolation($build));
  }

  /**
   * The page has the title as its h1 and one explanation beside its signpost.
   */
  private function assertOutcome(string $title, Crawler $page): void {
    self::assertSame($title, $page->filter('h1')->text());
    self::assertCount(1, $page->filter('p'), 'One explanation.');
    self::assertNotSame('', $page->filter('p')->text());
    self::assertCount(1, $page->filter('svg'));
    self::assertCount(0, $page->filter('ol, [role=status]'), 'An outcome shows no progress.');
  }

  /**
   * The page offers the entry point again, with the same arguments.
   */
  private function assertTryAgain(Crawler $page): void {
    $retry = $page->filter('a[href$="/link/login?user=north-lead"]');
    self::assertCount(1, $retry);
    self::assertStringContainsString('Try again', $retry->text());
    self::assertSame('false', $retry->attr('data-hx-boost'), 'It loads a full page.');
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
