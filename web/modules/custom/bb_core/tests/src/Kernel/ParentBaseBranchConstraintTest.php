<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * A ticket has a parent or a base branch of its own, not both.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class ParentBaseBranchConstraintTest extends KernelTestBase {

  use WorkspaceReadScopeTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image', 'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'filter', 'field', 'og', 'views', 'serialization', 'jsonapi', 'bb_core',
  ];

  /**
   * Leads workspace A.
   */
  private UserInterface $lead;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installReadScopeEnvironment();
    $this->installConfig(['jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->buildTwoWorkspaceWorld();
    $this->lead = $this->createAccount('north-lead');
    $this->addMembership($this->fixture('a', 'bb_workspace'), $this->lead, ['lead']);
    $this->addMembership($this->fixture('a', 'bb_team'), $this->lead);
  }

  /**
   * JSON:API refuses the field that completes the combination, at that field.
   *
   * @param array<string, string> $stored
   *   The ticket's own values before the request; "epic" as parent_id is the
   *   parent.
   * @param list<string> $sent
   *   The fields the request writes.
   * @param int $status
   *   The expected status.
   * @param string|null $pointer
   *   Where the refusal points.
   */
  #[DataProvider('providerPatch')]
  public function testPatch(array $stored, array $sent, int $status, ?string $pointer): void {
    $epic = $this->ticket(['title' => 'Epic', 'branch_name' => 'feat/epic']);
    $other = $this->ticket(['title' => 'Other', 'branch_name' => 'feat/other']);
    if (isset($stored['parent_id'])) {
      $stored['parent_id'] = $epic->id();
    }
    $ticket = $this->ticket(['title' => 'Child', 'branch_name' => 'feat/child'] + $stored);
    $reference = ['type' => 'bb_ticket--bb_ticket', 'id' => $other->uuid()];
    $values = [
      'title' => ['attributes' => ['title' => 'Renamed']],
      'base' => ['attributes' => ['base_branch_override' => 'next']],
      'no base' => ['attributes' => ['base_branch_override' => NULL]],
      'parent' => ['relationships' => ['parent_id' => ['data' => $reference]]],
      'no parent' => ['relationships' => ['parent_id' => ['data' => NULL]]],
    ];
    $body = ['type' => 'bb_ticket--bb_ticket', 'id' => $ticket->uuid()];
    foreach ($sent as $name) {
      $body = array_merge_recursive($body, $values[$name]);
    }

    $this->container->get('current_user')->setAccount($this->lead);
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $response = $this->container->get('http_kernel')->handle(Request::create('/jsonapi/bb_ticket/bb_ticket/' . $ticket->uuid(), 'PATCH', [], [], [], [
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_ACCEPT' => 'application/vnd.api+json',
      // Without it, every refusal carries a second error about the client.
      'HTTP_X_BAKERS_CLIENT' => 'bakers/999.0.0',
    ], json_encode(['data' => $body], JSON_THROW_ON_ERROR)));

    self::assertSame($status, $response->getStatusCode());
    if ($pointer !== NULL) {
      $errors = json_decode((string) $response->getContent(), TRUE)['errors'];
      self::assertCount(1, $errors);
      self::assertStringContainsString($pointer, $errors[0]['source']['pointer']);
      self::assertStringContainsString($pointer === 'parent_id' ? 'feat/other' : 'feat/epic', $errors[0]['detail']);
      self::assertStringContainsString('Leave base_branch empty', $errors[0]['detail']);
    }
  }

  /**
   * The writes and their answers.
   *
   * @return array<string, array{array<string, string>, list<string>, int, string|null}>
   *   Stored values, sent fields, status and error pointer.
   */
  public static function providerPatch(): array {
    $both = ['parent_id' => 'epic', 'base_branch_override' => 'develop'];
    return [
      'base on a child' => [['parent_id' => 'epic'], ['base'], 422, 'base_branch_override'],
      'parent for a ticket with a base' => [['base_branch_override' => 'develop'], ['parent'], 422, 'parent_id'],
      'both at once' => [[], ['parent', 'base'], 422, 'parent_id'],
      'base without a parent' => [[], ['base'], 200, NULL],
      'parent without a base' => [[], ['parent'], 200, NULL],
      'parent in, base out' => [['base_branch_override' => 'develop'], ['parent', 'no base'], 200, NULL],
      'parent out, base in' => [['parent_id' => 'epic'], ['no parent', 'base'], 200, NULL],
      'stored pair, other field' => [$both, ['title'], 200, NULL],
      'stored pair, new base' => [$both, ['base'], 422, 'base_branch_override'],
      'stored pair, new parent' => [$both, ['parent'], 422, 'parent_id'],
    ];
  }

  /**
   * An unreadable parent's branch stays out of the message.
   */
  public function testUnreadableParentBranchIsNotNamed(): void {
    $this->container->get('current_user')->setAccount($this->lead);
    $this->container->get('bb_core.workspace_read_scope')->reset();
    $foreign = $this->fixture('b', 'bb_ticket');
    $ticket = $this->ticket(['title' => 'Child', 'base_branch_override' => 'develop']);
    $ticket->set('parent_id', $foreign->id());

    $messages = implode("\n", array_map(static fn ($violation): string => (string) $violation->getMessage(), iterator_to_array($ticket->validate())));
    self::assertStringContainsString('Leave base_branch empty', $messages);
    self::assertStringNotContainsString((string) $foreign->get('branch_name')->value, $messages);
  }

  /**
   * A stored ticket of workspace A's project, saved without validation.
   *
   * @param array<string, mixed> $values
   *   Field values.
   */
  private function ticket(array $values): ContentEntityInterface {
    return $this->createEntity('bb_ticket', $values + [
      'workflow' => 'bb_work',
      'project_id' => $this->fixture('a', 'bb_project')->id(),
    ]);
  }

}
