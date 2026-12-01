<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Access\BbWorkspaceCreateAccess;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates a team in one workspace under the scoped create check.
 */
#[Tool(
  id: 'bakers_team_create',
  label: new TranslatableMarkup('Create team'),
  description: new TranslatableMarkup('Creates a team in a workspace and returns it.'),
  operation: ToolOperation::Write,
  destructive: FALSE,
  permission: 'create bb_team',
  input_definitions: [
    'workspace' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Workspace'),
      description: new TranslatableMarkup('Workspace UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'name' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('The team name.'),
      constraints: ['NotBlank' => []],
    ),
  ],
  output_definitions: [
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The team UUID.'),
    ),
    'name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('The team name.'),
    ),
  ],
)]
final class TeamCreate extends ToolBase {

  use TicketInputTrait;
  use PagedQueryTrait;
  use WorkspaceInputTrait;

  /**
   * The web form's rank check in THIS workspace, not the permission union.
   */
  protected BbWorkspaceCreateAccess $createAccess;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->createAccess = $container->get('bb_core.workspace_create_access');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $workspace = $this->readableWorkspace($values['workspace']);
    if (!$this->createAccess->check('bb_team', $workspace, $this->currentUser)->isAllowed()) {
      throw new \InvalidArgumentException(sprintf('You may not create teams in workspace %s.', $values['workspace']));
    }
    $fields = ['name' => $values['name'], 'workspace_id' => $workspace->id()];
    $storage = $this->entities()->getStorage('bb_team');
    $team = $storage->create($fields);
    assert($team instanceof ContentEntityInterface);
    foreach (array_keys($fields) as $field) {
      if (!$team->get($field)->access('edit', $this->currentUser)) {
        throw new \InvalidArgumentException(sprintf('You may not set %s of a team.', $field));
      }
    }
    $this->assertValid($team);
    $team->save();
    $stored = $storage->loadUnchanged($team->id());
    assert($stored instanceof ContentEntityInterface);
    return ExecutableResult::success(new TranslatableMarkup('Team created.'), [
      'uuid' => $stored->uuid(),
      'name' => (string) $stored->label(),
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Access depends on the workspace; doExecute() checks it.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
