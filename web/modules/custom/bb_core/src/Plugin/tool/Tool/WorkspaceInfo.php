<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\og\OgMembershipInterface;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

/**
 * Returns one readable workspace with its active members.
 */
#[Tool(
  id: 'bakers_workspace_info',
  label: new TranslatableMarkup('Read workspace'),
  description: new TranslatableMarkup('Returns one workspace you can view: name, slug, description, VPN login server and its members with their workspace rank, by username.'),
  operation: ToolOperation::Read,
  permission: 'view bb_workspace',
  input_definitions: [
    'workspace' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Workspace'),
      description: new TranslatableMarkup('Workspace UUID, from bakers_workspace_list.'),
      constraints: ['NotBlank' => []],
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Members per page, 1-100; default 50.'),
      required: FALSE,
    ),
    'offset' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Offset'),
      description: new TranslatableMarkup('Members to skip; default 0.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'uuid' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('UUID'),
      description: new TranslatableMarkup('The workspace UUID.'),
    ),
    'name' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Name'),
      description: new TranslatableMarkup('The workspace name.'),
    ),
    'slug' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Slug'),
      description: new TranslatableMarkup('The workspace URL slug.'),
    ),
    'description' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Description'),
      description: new TranslatableMarkup('The description, or null without one.'),
      nullable: TRUE,
    ),
    'vpn_login_server' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('VPN login server'),
      description: new TranslatableMarkup("The https address of the workspace's VPN login server, or null when none is set."),
      nullable: TRUE,
    ),
    'members' => new ListOutputDefinition(
      label: new TranslatableMarkup('Members'),
      description: new TranslatableMarkup('The active members of this page, by username.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Member'),
        description: new TranslatableMarkup('One member.'),
        property_definitions: [
          'uuid' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('UUID'),
            description: new TranslatableMarkup('The user UUID.'),
          ),
          'name' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Name'),
            description: new TranslatableMarkup('The username, as bakers_user_read takes it.'),
          ),
          'display_name' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Display name'),
            description: new TranslatableMarkup('The name the web UI shows; for a service account the name typed at creation.'),
          ),
          'full_name' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Full name'),
            description: new TranslatableMarkup('The full name, or null without one.'),
            nullable: TRUE,
          ),
          'rank' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Rank'),
            description: new TranslatableMarkup('The workspace rank: lead, contributor or guest, or null without one.'),
            nullable: TRUE,
          ),
        ],
      ),
    ),
    'next_offset' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Next offset'),
      description: new TranslatableMarkup('The offset of the next page of members, or null on the last page.'),
      nullable: TRUE,
    ),
  ],
)]
final class WorkspaceInfo extends ToolBase {

  use TicketInputTrait;
  use PagedQueryTrait;
  use WorkspaceInputTrait;
  use WorkspaceRankTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $workspace = $this->readableWorkspace((string) $values['workspace']);
    $storage = $this->entities()->getStorage('og_membership');
    // A readable workspace opens its member list: both follow the read scope.
    $query = $storage->getQuery()->accessCheck(FALSE)
      ->condition('entity_type', 'bb_workspace')
      ->condition('entity_id', $workspace->id())
      ->condition('state', OgMembershipInterface::STATE_ACTIVE)
      ->condition('uid.entity.status', 1)
      ->sort('uid.entity.name')
      ->sort('id');
    [$ids, $next] = $this->page($query, $values);
    $members = [];
    foreach ($storage->loadMultiple($ids) as $membership) {
      assert($membership instanceof OgMembershipInterface);
      $user = $membership->getOwner();
      $members[] = [
        'uuid' => (string) $user->uuid(),
        'name' => $user->getAccountName(),
        'display_name' => (string) $user->getDisplayName(),
        'full_name' => $user->get('field_full_name')->value,
        'rank' => $this->rank($membership),
      ];
    }
    return ExecutableResult::success(new TranslatableMarkup('Workspace @name read.', ['@name' => (string) $workspace->label()]), [
      'uuid' => (string) $workspace->uuid(),
      'name' => (string) $workspace->label(),
      'slug' => (string) $workspace->get('slug')->value,
      'description' => $workspace->get('description')->value,
      'vpn_login_server' => $workspace->get('vpn_login_server')->value,
      'members' => $members,
      'next_offset' => $next,
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // readableWorkspace() decides in doExecute().
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
