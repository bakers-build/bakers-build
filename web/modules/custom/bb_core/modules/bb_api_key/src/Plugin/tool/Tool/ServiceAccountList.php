<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\og\OgMembershipInterface;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\user\UserInterface;

/**
 * Lists the service accounts the caller created, with teams and keys.
 */
#[Tool(
  id: 'bakers_service_account_list',
  label: new TranslatableMarkup('List own service accounts'),
  description: new TranslatableMarkup('Lists the service accounts you created, with their workspace rank, teams and keys (no secrets). Use it before bakers_service_account_create to reuse an existing account.'),
  operation: ToolOperation::Read,
  // Every workspace rank holds it; the list holds only the caller's own bots.
  permission: 'view bb_workspace',
  input_definitions: [],
  output_definitions: [
    'accounts' => new ListOutputDefinition(
      label: new TranslatableMarkup('Accounts'),
      description: new TranslatableMarkup('The service accounts you created, oldest first.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Account'),
        description: new TranslatableMarkup('One service account.'),
        property_definitions: [
          'uuid' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('UUID'),
            description: new TranslatableMarkup('The account UUID.'),
          ),
          'name' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Name'),
            description: new TranslatableMarkup('The generated account name.'),
          ),
          'display_name' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Display name'),
            description: new TranslatableMarkup('The name given at creation, as typed.'),
          ),
          'active' => new OutputDefinition(
            data_type: 'boolean',
            label: new TranslatableMarkup('Active'),
            description: new TranslatableMarkup('False once an administrator disabled it.'),
          ),
          'workspace' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Workspace'),
            description: new TranslatableMarkup('The workspace UUID.'),
          ),
          'workspace_role' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Workspace role'),
            description: new TranslatableMarkup('guest or contributor; null without a workspace rank.'),
            nullable: TRUE,
          ),
          'teams' => new ListOutputDefinition(
            label: new TranslatableMarkup('Teams'),
            description: new TranslatableMarkup('Its teams.'),
            item_definition: new MapOutputDefinition(
              label: new TranslatableMarkup('Team'),
              description: new TranslatableMarkup('One team.'),
              property_definitions: [
                'uuid' => new OutputDefinition(data_type: 'string', label: new TranslatableMarkup('UUID'), description: new TranslatableMarkup('The team UUID.')),
                'name' => new OutputDefinition(data_type: 'string', label: new TranslatableMarkup('Name'), description: new TranslatableMarkup('The team name.')),
                'role' => new OutputDefinition(data_type: 'string', label: new TranslatableMarkup('Role'), description: new TranslatableMarkup('member or reporter.')),
              ],
            ),
          ),
          'keys' => new ListOutputDefinition(
            label: new TranslatableMarkup('Keys'),
            description: new TranslatableMarkup('Its API keys, without secrets.'),
            item_definition: new MapOutputDefinition(
              label: new TranslatableMarkup('Key'),
              description: new TranslatableMarkup('One key.'),
              property_definitions: [
                'client_id' => new OutputDefinition(data_type: 'string', label: new TranslatableMarkup('Client ID'), description: new TranslatableMarkup('The key client ID.')),
                'label' => new OutputDefinition(data_type: 'string', label: new TranslatableMarkup('Label'), description: new TranslatableMarkup('The key name.')),
                'expires' => new OutputDefinition(data_type: 'string', label: new TranslatableMarkup('Expires'), description: new TranslatableMarkup('The last valid UTC day, YYYY-MM-DD; null for a key that never expires.'), nullable: TRUE),
              ],
            ),
          ),
        ],
      ),
    ),
  ],
)]
final class ServiceAccountList extends ServiceAccountToolBase {

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $accounts = array_map(fn (UserInterface $user): array => $this->row($user), array_values($this->provisioner->createdBy($this->currentUser)));
    return ExecutableResult::success(new TranslatableMarkup('@count service accounts found.', ['@count' => count($accounts)]), [
      'accounts' => $accounts,
    ]);
  }

  /**
   * One account as the tool returns it.
   *
   * @return array<string, mixed>
   *   The account row.
   */
  private function row(UserInterface $user): array {
    $workspace = $this->manager->workspace($user);
    $keys = [];
    foreach ($this->manager->managedConsumers($user) as $consumer) {
      $keys[] = [
        'client_id' => (string) $consumer->get('client_id')->value,
        'label' => (string) $consumer->label(),
        // bb_expires is the midnight after the last valid day.
        'expires' => $this->apiKeys->neverExpires($consumer) ? NULL : gmdate('Y-m-d', (int) $consumer->get('bb_expires')->value - 1),
      ];
    }
    return [
      'uuid' => (string) $user->uuid(),
      'name' => $user->getAccountName(),
      'display_name' => (string) $user->getDisplayName(),
      'active' => $user->isActive(),
      'workspace' => (string) $workspace?->uuid(),
      'workspace_role' => $workspace ? $this->manager->roleName($workspace, $user) : NULL,
      'teams' => $this->teams($user),
      'keys' => $keys,
    ];
  }

  /**
   * The account's active teams with its rank in each.
   *
   * @return array<array{uuid: string, name: string, role: string}>
   *   One row per team.
   */
  private function teams(UserInterface $user): array {
    $storage = $this->entities->getStorage('og_membership');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('uid', $user->id())
      ->condition('entity_type', 'bb_team')
      ->condition('state', OgMembershipInterface::STATE_ACTIVE)
      ->sort('id')
      ->execute();
    $rows = [];
    foreach ($storage->loadMultiple($ids) as $membership) {
      $team = $membership instanceof OgMembershipInterface ? $membership->getGroup() : NULL;
      if ($team instanceof BbTeamInterface) {
        $rows[] = [
          'uuid' => (string) $team->uuid(),
          'name' => (string) $team->label(),
          'role' => $this->manager->roleName($team, $user) ?? 'member',
        ];
      }
    }
    return $rows;
  }

}
