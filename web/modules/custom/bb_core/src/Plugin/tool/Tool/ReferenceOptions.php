<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Reference\ReferenceOptions as ReferenceOptionsReader;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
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
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists the candidates a ticket's entity-reference field accepts.
 *
 * The field's own selection handler decides, the same one that checks a
 * submitted value, so a picker offers exactly what a save accepts.
 */
#[Tool(
  id: 'bakers_reference_options',
  label: new TranslatableMarkup('List reference options'),
  description: new TranslatableMarkup("Lists the values a ticket field accepts, e.g. who may be assigned (assignee_user_id) or review (reviewers) in the ticket's workspace. Name a ticket, or a project for a ticket not yet created."),
  operation: ToolOperation::Read,
  permission: 'view bb_ticket',
  input_definitions: [
    'ticket' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Ticket'),
      description: new TranslatableMarkup('Ticket identifier (e.g. BAKERS-15) or UUID; or give project instead.'),
      required: FALSE,
    ),
    'project' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Project'),
      description: new TranslatableMarkup('Project key or UUID, for a ticket not yet created; or give ticket instead.'),
      required: FALSE,
    ),
    'field' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Field'),
      description: new TranslatableMarkup('The ticket field; default assignee_user_id.'),
      required: FALSE,
    ),
    'query' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Query'),
      description: new TranslatableMarkup('Only labels containing this text.'),
      required: FALSE,
    ),
    'limit' => new InputDefinition(
      data_type: 'integer',
      label: new TranslatableMarkup('Limit'),
      description: new TranslatableMarkup('Options to return, 1-100; default 50.'),
      required: FALSE,
    ),
  ],
  output_definitions: [
    'target_type' => new OutputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Target type'),
      description: new TranslatableMarkup('The entity type the options are, e.g. user.'),
    ),
    'options' => new ListOutputDefinition(
      label: new TranslatableMarkup('Options'),
      description: new TranslatableMarkup('The accepted values, by label.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Option'),
        description: new TranslatableMarkup('One accepted value.'),
        property_definitions: [
          'uuid' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('UUID'),
            description: new TranslatableMarkup('The value to set.'),
          ),
          'label' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Label'),
            description: new TranslatableMarkup('The label to show.'),
          ),
        ],
      ),
    ),
  ],
)]
final class ReferenceOptions extends ToolBase {

  use TicketInputTrait;
  use ProjectInputTrait;

  /**
   * The selection-handler read the web pickers use too.
   */
  protected ReferenceOptionsReader $reader;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->reader = $container->get('bb_core.reference_options');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $host = $this->host($values['ticket'] ?? NULL, $values['project'] ?? NULL);
    $field = (string) ($values['field'] ?? '') ?: 'assignee_user_id';
    if (!$host->hasField($field) || !$host->get($field) instanceof EntityReferenceFieldItemListInterface) {
      throw new \InvalidArgumentException(sprintf('%s is not a reference field of a ticket.', $field));
    }
    $limit = (int) ($values['limit'] ?? 50);
    if ($limit < 1 || $limit > 100) {
      throw new \InvalidArgumentException('limit must be 1-100.');
    }
    $query = (string) ($values['query'] ?? '');
    $labels = $this->reader->for($host, $field, $query === '' ? NULL : $query, $limit);
    $target_type = (string) $host->getFieldDefinition($field)->getSetting('target_type');
    $targets = $this->entities()->getStorage($target_type)->loadMultiple(array_keys($labels));
    $options = [];
    foreach ($labels as $id => $label) {
      if (isset($targets[$id])) {
        $options[] = ['uuid' => (string) $targets[$id]->uuid(), 'label' => $label];
      }
    }
    return ExecutableResult::success(new TranslatableMarkup('@count options found.', ['@count' => count($options)]), [
      'target_type' => $target_type,
      'options' => $options,
    ]);
  }

  /**
   * The readable ticket, or an unsaved ticket of the readable project.
   *
   * @throws \InvalidArgumentException
   */
  private function host(?string $ticket, ?string $project): BbTicketInterface {
    $ticket = (string) $ticket;
    $project = (string) $project;
    if (($ticket === '') === ($project === '')) {
      throw new \InvalidArgumentException('Give either ticket or project.');
    }
    if ($ticket !== '') {
      return $this->readableTicket($ticket);
    }
    $host = $this->entities()->getStorage('bb_ticket')->create([
      'project_id' => $this->readableProject($project)->id(),
    ]);
    assert($host instanceof BbTicketInterface);
    return $host;
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // The access-checked host read and the field's handler decide.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
