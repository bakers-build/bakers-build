<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Run\RunInterventions;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolBase;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\ListOutputDefinition;
use Drupal\tool\TypedData\MapOutputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Restarts tickets: cancels each one's runs as they are at the call.
 */
#[Tool(
  id: 'bakers_ticket_restart',
  label: new TranslatableMarkup('Restart tickets'),
  description: new TranslatableMarkup('Restarts each ticket as it is now: cancels its active runs, or its newest failed run, and records the reason in each run’s error log; the conductor then gives the ticket one fresh run. All or nothing: a run you may not cancel (yours, on your machine, or of a ticket you may edit) refuses the call with no run changed. A closed or frozen ticket, or one with nothing to restart, is skipped.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  permission: 'view bb_ticket',
  input_definitions: [
    'tickets' => new ListInputDefinition(
      label: new TranslatableMarkup('Tickets'),
      description: new TranslatableMarkup('Ticket identifiers (e.g. BAKERS-15) or UUIDs, at least one.'),
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('One ticket identifier or UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'reason' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Reason'),
      description: new TranslatableMarkup('Why the runs end; appended to each run’s error log.'),
      constraints: ['NotBlank' => []],
    ),
  ],
  output_definitions: [
    'restarted' => new ListOutputDefinition(
      label: new TranslatableMarkup('Restarted'),
      description: new TranslatableMarkup('Identifiers of the restarted tickets.'),
      item_definition: new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('A restarted ticket’s identifier.'),
      ),
    ),
    'cancelled' => new ListOutputDefinition(
      label: new TranslatableMarkup('Cancelled'),
      description: new TranslatableMarkup('The cancelled runs with their tickets.'),
      item_definition: new MapOutputDefinition(
        label: new TranslatableMarkup('Cancelled run'),
        description: new TranslatableMarkup('One cancelled run.'),
        property_definitions: [
          'run' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Run'),
            description: new TranslatableMarkup('The run’s UUID.'),
          ),
          'ticket' => new OutputDefinition(
            data_type: 'string',
            label: new TranslatableMarkup('Ticket'),
            description: new TranslatableMarkup('The run’s ticket identifier.'),
          ),
        ],
      ),
    ),
    'skipped' => new ListOutputDefinition(
      label: new TranslatableMarkup('Skipped'),
      description: new TranslatableMarkup('Identifiers of the tickets with nothing to restart.'),
      item_definition: new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Ticket'),
        description: new TranslatableMarkup('A skipped ticket’s identifier.'),
      ),
    ),
  ],
)]
final class TicketRestart extends ToolBase {

  use TicketInputTrait;

  /**
   * Changes the runs and says which may be changed.
   */
  protected RunInterventions $interventions;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    // ToolBase's constructor is final, so the service is set here.
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->interventions = $container->get('bb_core.run_interventions');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $inputs = array_values(array_unique(array_map('strval', $values['tickets'] ?? [])));
    if ($inputs === []) {
      throw new \InvalidArgumentException('Give at least one ticket.');
    }
    $tickets = array_map(fn (string $input) => $this->readableTicket($input), $inputs);
    $groups = $this->interventions->restart($tickets, $this->currentUser, (string) $values['reason']);
    $cancelled = [];
    $restarted = [];
    $skipped = [];
    foreach ($tickets as $ticket) {
      if (!isset($groups[$ticket->id()])) {
        $skipped[] = $ticket->getIdentifier();
        continue;
      }
      $restarted[] = $ticket->getIdentifier();
      foreach ($groups[$ticket->id()] as $run) {
        $cancelled[] = ['run' => (string) $run->uuid(), 'ticket' => $ticket->getIdentifier()];
      }
    }
    $message = $restarted === [] ? new TranslatableMarkup('No ticket restarted.') : new TranslatableMarkup('Tickets restarted.');
    return ExecutableResult::success($message, [
      'restarted' => $restarted,
      'cancelled' => $cancelled,
      'skipped' => $skipped,
    ]);
  }

  /**
   * {@inheritdoc}
   *
   * @SuppressWarnings("PHPMD.BooleanArgumentFlag")
   */
  protected function checkAccess(array $values, AccountInterface $account, bool $return_as_object = FALSE): bool|AccessResultInterface {
    // Ticket and run access depend on the values; doExecute() checks both.
    return $return_as_object ? AccessResult::allowed() : TRUE;
  }

}
