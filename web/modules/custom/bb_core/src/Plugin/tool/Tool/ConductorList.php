<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Conductor\ConductorActivity;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Drupal\user\UserInterface;

/**
 * Lists the viewable conductors of one readable project.
 */
#[Tool(
  id: 'bakers_conductor_list',
  label: new TranslatableMarkup('List conductors'),
  description: new TranslatableMarkup('Lists the enabled conductors of one readable project by label, with whether each is online; include_disabled adds the disabled ones. Assign one to a ticket with bakers_ticket_update.'),
  operation: ToolOperation::Read,
  permission: 'view bb_conductor',
  input_definitions: [
    'project' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Project'),
      description: new TranslatableMarkup('Project identifier prefix (e.g. BAKERS) or UUID.'),
      constraints: ['NotBlank' => []],
    ),
    'include_disabled' => new InputDefinition(
      data_type: 'boolean',
      label: new TranslatableMarkup('Include disabled'),
      description: new TranslatableMarkup('Also list disabled conductors and those of disabled machines, with active false; default false.'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Rows per page, 1-100; default 50.'),
      required: FALSE,
    ),
    'offset' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Offset'),
      description: new TranslatableMarkup('Rows to skip; default 0.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'conductors' => new ListOutputDefinition(
      label: new TranslatableMarkup('Conductors'),
      description: new TranslatableMarkup('The viewable conductors of this page.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Conductor'),
        description: new TranslatableMarkup('One conductor.'),
        property_definitions: [
          'uuid' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('UUID'),
            description: new TranslatableMarkup('The conductor UUID, as bakers_ticket_update takes it.'),
          ),
          'conductor_id' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Conductor ID'),
            description: new TranslatableMarkup('The process registration key.'),
          ),
          'label' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Label'),
            description: new TranslatableMarkup('The conductor label.'),
            nullable: TRUE,
          ),
          'active' => new OutputDefinition(
            data_type: 'boolean',
            label: new TranslatableMarkup('Active'),
            description: new TranslatableMarkup('Whether the conductor can be assigned and claims work: it and its machine are enabled.'),
          ),
          'status' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Status'),
            description: new TranslatableMarkup('online or offline.'),
          ),
          'machine' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Machine'),
            description: new TranslatableMarkup("The machine_id (host key) of the conductor's machine, or null when it has none; details via bakers_machine_list."),
            nullable: TRUE,
          ),
          'owner' => new MapOutputDefinition(
            label: new TranslatableMarkup('Owner'),
            description: new TranslatableMarkup('The user who owns the conductor, or null when it cannot be loaded.'),
            property_definitions: [
              'uuid' => new OutputDefinition(
                data_type: 'string',
                label: new TranslatableMarkup('UUID'),
                description: new TranslatableMarkup('The owner UUID.'),
              ),
              'name' => new OutputDefinition(
                data_type: 'string',
                label: new TranslatableMarkup('Name'),
                description: new TranslatableMarkup('The owner display name.'),
              ),
            ],
            nullable: TRUE,
          ),
          'assignment_setting' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Assignment setting'),
            description: new TranslatableMarkup("The conductor's own setting: machine, allow or forbid."),
          ),
          'assignment' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Assignment'),
            description: new TranslatableMarkup('allow or forbid in force: whether others may assign this conductor; the owner always may.'),
          ),
          'autostart' => new OutputDefinition(
            data_type: 'boolean',
            label: new TranslatableMarkup('Autostart'),
            description: new TranslatableMarkup('Whether the machine daemon starts this conductor after a boot or login.'),
          ),
          'executor' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Executor'),
            description: new TranslatableMarkup('The plugin id of the executor the conductor opens its terminals with, e.g. herdr-core, or null when it has not reported one.'),
            nullable: TRUE,
          ),
        ],
      ),
    ),
    'next_offset' => new OutputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Next offset'),
      description: new TranslatableMarkup('The offset of the next page, or null on the last page.'),
      nullable: TRUE,
    ),
  ],
)]
final class ConductorList extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;
  use PagedQueryTrait;

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $project = $this->readableProject($values['project']);
    $storage = $this->entities()->getStorage('bb_conductor');
    $query = $storage->getQuery()->accessCheck(TRUE)
      ->condition('project_id', $project->id())
      ->sort('label')
      ->sort('id');
    if (!($values['include_disabled'] ?? FALSE)) {
      $query->condition(ConductorActivity::condition($this->entities(), $query));
    }
    [$ids, $next] = $this->page($query, $values);
    $conductors = [];
    foreach ($storage->loadMultiple($ids) as $conductor) {
      assert($conductor instanceof BbConductorInterface);
      if (!$conductor->access('view', $this->currentUser)) {
        continue;
      }
      $owner = $conductor->get('owner_user_id')->entity;
      $conductors[] = [
        'uuid' => $conductor->uuid(),
        'conductor_id' => (string) $conductor->get('conductor_id')->value,
        'label' => $conductor->get('label')->value,
        'active' => $conductor->isActive(),
        'status' => (string) $conductor->get('status')->value,
        'machine' => $conductor->getMachine()?->getHostKey(),
        'owner' => $owner instanceof UserInterface ? ['uuid' => $owner->uuid(), 'name' => $owner->getDisplayName()] : NULL,
        'assignment_setting' => $conductor->getAssignment(),
        'assignment' => $conductor->getEffectiveAssignment()['value'],
        'autostart' => (bool) $conductor->get('autostart')->value,
        'executor' => $conductor->get('executor')->value,
      ];
    }
    return ExecutableResult::success(new TranslatableMarkup('@count conductors found.', ['@count' => count($conductors)]), [
      'conductors' => $conductors,
      'next_offset' => $next,
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // The access-checked queries in doExecute() narrow to readable rows.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
