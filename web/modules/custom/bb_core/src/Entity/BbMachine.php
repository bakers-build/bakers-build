<?php

declare(strict_types=1);

namespace Drupal\bb_core\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\bb_core\Form\BbContentEntityDeleteForm;
use Drupal\Core\Entity\EntityPublishedTrait;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\bb_core\Conductor\MachineConnectionUrl;
use Drupal\bb_core\Field\AvailabilityItemList;
use Drupal\bb_core\Field\MachineConnectionUrlItemList;
use Drupal\bb_core\Field\MachineLastRunItemList;
use Drupal\bb_core\Field\MachineRunnerStatusItemList;
use Drupal\bb_core\Field\MachineTicketsTakenItemList;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\entity\EntityPermissionProvider;
use Drupal\bb_core\Access\BbMachineAccessControlHandler;
use Drupal\bb_core\Access\BbMachineQueryAccessHandler;
use Drupal\bb_core\ListBuilder\BbMachineListBuilder;
use Drupal\bb_core\Routing\BbMachineRouteProvider;
use Drupal\user\EntityOwnerInterface;
use Drupal\user\EntityOwnerTrait;
use Drupal\views\EntityViewsData;
use Drupal\bb_core\Form\BbEntityDetailCardForm;
use Drupal\bb_core\Form\BbMachineDisableForm;
use Drupal\bb_core\Form\BbMachineForm;
use Drupal\bb_core\Form\BbRestartRunsForm;

/**
 * Represents a bakers.build machine — host capacity for tickets.
 *
 * Capacity belongs to the machine, not to each per-project conductor:
 * max_parallel (set here, default 5) is the number of tickets it takes on,
 * tickets_taken how many it has. current_load is the runs its conductors
 * report. host_key is
 * the machine-context stem; it is not the composed conductor registration
 * key.
 */
#[ContentEntityType(
  id: 'bb_machine',
  label: new TranslatableMarkup('bakers.build machine'),
  label_collection: new TranslatableMarkup('bakers.build machines'),
  label_singular: new TranslatableMarkup('bakers.build machine'),
  label_plural: new TranslatableMarkup('bakers.build machines'),
  entity_keys: ['id' => 'id', 'uuid' => 'uuid', 'label' => 'name', 'owner' => 'owner_user_id', 'published' => 'active'],
  handlers: [
    'access' => BbMachineAccessControlHandler::class,
    // Owner rows, plus site-wide view for agent identities. Machines are
    // account-owned and are not in the workspace read-scope set.
    'query_access' => BbMachineQueryAccessHandler::class,
    'permission_provider' => EntityPermissionProvider::class,
    'list_builder' => BbMachineListBuilder::class,
    // Views integration is declared HERE rather than attached by a hook.
    'views_data' => EntityViewsData::class,
    'form' => [
      // The read-only detail card; Settings edits the machine.
      'identity' => BbEntityDetailCardForm::class,
      'settings' => BbMachineForm::class,
      'delete' => BbContentEntityDeleteForm::class,
      'restart' => BbRestartRunsForm::class,
      'disable' => BbMachineDisableForm::class,
    ],
    // The canonical route pins the `full` entity view whose Display Builder
    // tree composes the Overview and its cards.
    'route_provider' => ['html' => BbMachineRouteProvider::class],
    // Tabs are declared statically in bb_core.links.task.yml, so no
    // `local_task_provider` handler is registered. The default one would
    // synthesise a View/Edit tab row from the `edit-form` link.
  ],
  // Product View sits next to the account Machines listing.
  links: [
    'canonical' => '/user/{user}/machine/{bb_machine}',
    'delete-form' => '/user/{user}/machine/{bb_machine}/delete',
    'disable-form' => '/user/{user}/machine/{bb_machine}/disable',
  ],
  admin_permission: 'administer bakers',
  base_table: 'bb_machine',
  constraints: ['MachineConnectionUrl' => []],
  additional: [
    // The team condition (`id IN`) is unmappable by the entity module, so
    // JSON:API filter access is granted here; query access bounds the rows,
    // and the `bb_machine_access` query alter bounds filters through a machine
    // reference.
    'bb_jsonapi_filter_scope' => TRUE,
  ],
)]
final class BbMachine extends BbContentEntityBase implements BbMachineInterface, EntityOwnerInterface {

  // The owner field is defined in ::baseFieldDefinitions() with its own label
  // and default, so ownerBaseFieldDefinitions() is deliberately not called — it
  // would overwrite both.
  use EntityOwnerTrait;
  use EntityPublishedTrait;
  use BbNameTrait;
  use BbBaseFieldsTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);
    $fields['name'] = static::nameBaseFieldDefinition(0);
    // Host identity from machine-context machine_id (stem, not composed).
    $fields['host_key'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Host key'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255)
      ->addConstraint('UniqueField')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('form', ['type' => 'string_textfield', 'weight' => 1]);
    $fields['max_parallel'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Max parallel'))
      ->setDescription(new TranslatableMarkup('How many tickets this machine takes on at the same time. A ticket keeps its place between its runs, until it is done, cancelled or frozen.'))
      ->setDefaultValue(5)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('form', ['type' => 'number', 'weight' => 2]);
    $fields['current_load'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Current load'))
      ->setDefaultValue(0)
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('form', ['type' => 'number', 'weight' => 3])
      ->setDisplayConfigurable('view', TRUE);
    $fields['owner_user_id'] = static::ownerBaseFieldDefinition();
    // ActivitySwitch writes it; AccessFenceHooks closes it to editors.
    $fields['active'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Active'))
      ->setDescription(new TranslatableMarkup('No runner of an inactive machine gets work.'))
      ->setDefaultValue(TRUE)
      // Fills the existing rows when bb_core_update_11021 installs the field.
      ->setInitialValue(TRUE);
    // Registration alone writes direct_url and vpn_joined
    // (BbMachineAccessControlHandler::checkFieldAccess()).
    $fields['connection_url'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Connection URL'))
      ->setDescription(new TranslatableMarkup('The direct address, or else the one of the private network (computed; never writable).'))
      ->setComputed(TRUE)
      ->setReadOnly(TRUE)
      ->setClass(MachineConnectionUrlItemList::class)
      ->setDisplayConfigurable('view', TRUE);
    $fields['direct_url'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Direct URL'))
      ->setDescription(new TranslatableMarkup('The SSH or HTTPS address that works without the private network.'))
      ->setSetting('max_length', 2048);
    $fields['vpn_joined'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('In the private network'))
      ->setDescription(new TranslatableMarkup('Whether this machine is in the private network, as its runner reported it last.'))
      ->setDefaultValue(FALSE)
      // Fills the existing rows when bb_core_update_11018 installs the field.
      ->setInitialValue(FALSE);
    // Owner-only (AccessFenceHooks); registration never writes it.
    $fields['assignment'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Assignment'))
      ->setDescription(new TranslatableMarkup('Whether others may assign the runners of this machine to tickets.'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values', ['allow' => 'Allow', 'forbid' => 'Forbid'])
      ->setDefaultValue('forbid')
      ->setDisplayConfigurable('form', TRUE)
      ->setDisplayOptions('form', ['type' => 'options_select', 'weight' => 4]);
    // Owner-only (AccessFenceHooks); MachineVisibility::mayJoinNetwork().
    $fields['vpn_opt_in'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Private network'))
      ->setDescription(new TranslatableMarkup("Whether this machine joins the workspace's private network, where only you reach it."))
      ->setDefaultValue(FALSE)
      // Fills the existing rows when bb_core_update_11010 installs the field.
      ->setInitialValue(FALSE)
      ->setDisplayConfigurable('form', TRUE);
    // MachineVisibility::maySetSshUser() decides who sets it. The VPN sync
    // repeats the pattern, as it must not trust this check.
    $fields['ssh_user'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('SSH user'))
      ->setDescription(new TranslatableMarkup('The local user SSH signs in as over the private network.'))
      ->setSetting('max_length', 32)
      ->addPropertyConstraints('value', [
        'Regex' => [
          'pattern' => '/^(?!root$)[a-z_][a-z0-9._-]{0,31}$/iD',
          'message' => 'The SSH user is a plain local user name other than root: a letter or _, then letters, digits, ., _ or -.',
        ],
      ])
      ->setDefaultValue('bakers')
      // Fills the existing rows when bb_core_update_11012 installs the field.
      ->setInitialValue('bakers')
      ->setDisplayConfigurable('form', TRUE);
    $fields['daemon'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Daemon'))
      ->setDescription(new TranslatableMarkup('Whether the runner daemon is installed or running on this machine, as the last heartbeat reported it.'))
      ->setSetting('allowed_values', ['none' => 'None', 'installed' => 'Installed', 'running' => 'Running'])
      ->setDefaultValue('none')
      // Fills the existing rows when bb_core_update_11005 installs the field.
      ->setInitialValue('none');
    $fields['tickets_taken'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Tickets taken'))
      ->setDescription(new TranslatableMarkup('How many tickets hold one of the max_parallel places now (computed; never writable).'))
      ->setComputed(TRUE)
      ->setReadOnly(TRUE)
      ->setClass(MachineTicketsTakenItemList::class);
    // The listing row's caption: the latest heartbeat of its conductors.
    $fields['last_run'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Last run'))
      ->setComputed(TRUE)
      ->setClass(MachineLastRunItemList::class)
      ->setInternal(TRUE);
    // The badge of a disabled machine.
    $fields['availability'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Availability'))
      ->setSetting('allowed_values', AvailabilityItemList::LABELS)
      ->setComputed(TRUE)
      ->setClass(AvailabilityItemList::class)
      ->setInternal(TRUE);
    // The team listing's badge: online while any of its runners is.
    $fields['runner_status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setSetting('allowed_values', ['online' => 'Online', 'offline' => 'Offline'])
      ->setComputed(TRUE)
      ->setClass(MachineRunnerStatusItemList::class)
      ->setInternal(TRUE);

    return $fields;
  }

  /**
   * {@inheritdoc}
   *
   * The old owner's SSH user must not open the new owner's machine.
   */
  public function preSave(EntityStorageInterface $storage): void {
    parent::preSave($storage);
    $original = $this->getOriginal();
    if ($original instanceof self && (int) $original->getOwnerId() !== (int) $this->getOwnerId()) {
      $this->set('ssh_user', 'bakers');
    }
  }

  /**
   * {@inheritdoc}
   *
   * Product templates carry `{user}`; parent only fills `{bb_workspace}`
   * when that slot is present. The owner is the account the listing already
   * scopes by.
   */
  protected function urlRouteParameters($rel) {
    $parameters = parent::urlRouteParameters($rel);
    $template = $this->getEntityType()->getLinkTemplate($rel);
    if (!is_string($template) || !str_contains($template, '{user}')) {
      return $parameters;
    }
    $owner_id = $this->getOwnerId();
    if ($owner_id) {
      $parameters['user'] = $owner_id;
    }
    return $parameters;
  }

  /**
   * {@inheritdoc}
   */
  public function setName(string $name): static {
    $this->set('name', $name);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getHostKey(): string {
    return (string) $this->get('host_key')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setHostKey(string $host_key): static {
    $this->set('host_key', $host_key);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getMaxParallel(): int {
    return (int) $this->get('max_parallel')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setMaxParallel(int $max_parallel): static {
    $this->set('max_parallel', $max_parallel);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentLoad(): int {
    return (int) $this->get('current_load')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function setCurrentLoad(int $current_load): static {
    $this->set('current_load', $current_load);
    return $this;
  }

  /**
   * {@inheritdoc}
   */
  public function getTicketsTaken(): int {
    return MachineTicketsTakenItemList::valuesFor([$this->id() => $this], 'tickets_taken')[$this->id()];
  }

  /**
   * {@inheritdoc}
   */
  public function getAssignment(): string {
    return (string) $this->get('assignment')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getSshUser(): string {
    return (string) $this->get('ssh_user')->value ?: 'bakers';
  }

  /**
   * {@inheritdoc}
   */
  public function getDirectUrl(): ?string {
    return $this->get('direct_url')->value;
  }

  /**
   * {@inheritdoc}
   */
  public function getPrivateUrl(): ?string {
    $host = $this->get('vpn_joined')->value ? MachineConnectionUrl::privateHost($this->getHostKey()) : NULL;
    return $host === NULL ? NULL : 'ssh://' . $this->getSshUser() . '@' . $host;
  }

}
