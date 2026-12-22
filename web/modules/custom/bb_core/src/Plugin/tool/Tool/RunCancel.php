<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\tool\Tool;

use Drupal\bb_core\Entity\BbRunInterface;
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
 * Cancels a ticket's or a machine's active runs, or exactly the named runs.
 */
#[Tool(
  id: 'bakers_run_cancel',
  label: new TranslatableMarkup('Cancel active runs of a ticket or machine, or named runs'),
  description: new TranslatableMarkup('Sets claimed or running runs to cancelled and records the reason in each run’s error log; the conductor then stops the agent. With ticket: every active run of that ticket; a ticket parked after repeated failed runs has none, so its newest failed run is cancelled instead, which restarts it. Refused with no run changed when there is nothing to cancel or the caller may not cancel one of them. With machine_id: every active run of your machine’s conductors across projects that you may cancel, with one comment per affected ticket; none cancelled is no error. With runs: exactly those runs, all or nothing; each must be claimed or running and yours to cancel, or a run Restart runs covers (an open, unfrozen ticket’s active run or its newest failed run) on your machine or of a ticket you may edit.'),
  operation: ToolOperation::Write,
  destructive: TRUE,
  permission: 'view bb_ticket',
  input_definitions: [
    'ticket' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Ticket'),
      description: new TranslatableMarkup('Ticket identifier (e.g. BAKERS-15) or UUID. Give exactly one of ticket, machine_id or runs.'),
      required: FALSE,
    ),
    'machine_id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Machine ID'),
      description: new TranslatableMarkup('The machine_id of one of your machines (from ~/.bakers/machine.config.js). Give exactly one of ticket, machine_id or runs.'),
      required: FALSE,
    ),
    'runs' => new ListInputDefinition(
      label: new TranslatableMarkup('Runs'),
      description: new TranslatableMarkup('Run UUIDs to cancel, e.g. from bakers_run_list restartable. Give exactly one of ticket, machine_id or runs.'),
      required: FALSE,
      item_definition: new InputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Run'),
        description: new TranslatableMarkup('One run UUID.'),
        constraints: ['NotBlank' => []],
      ),
    ),
    'reason' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Reason'),
      description: new TranslatableMarkup('Why the run ends; appended to each run’s error log.'),
      constraints: ['NotBlank' => []],
    ),
  ],
  output_definitions: [
    'runs' => new ListOutputDefinition(
      label: new TranslatableMarkup('Runs'),
      description: new TranslatableMarkup('UUIDs of the cancelled runs.'),
      item_definition: new OutputDefinition(
        data_type: 'string',
        label: new TranslatableMarkup('Run'),
        description: new TranslatableMarkup('A cancelled run’s UUID.'),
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
  ],
)]
final class RunCancel extends ToolBase {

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
    $ticket_input = (string) ($values['ticket'] ?? '');
    $machine_input = (string) ($values['machine_id'] ?? '');
    $run_inputs = array_values(array_unique(array_map('strval', $values['runs'] ?? [])));
    if (count(array_filter([$ticket_input !== '', $machine_input !== '', $run_inputs !== []])) !== 1) {
      throw new \InvalidArgumentException('Give exactly one of ticket, machine_id or runs.');
    }
    $reason = (string) $values['reason'];
    $runs = match (TRUE) {
      $run_inputs !== [] => $this->interventions->cancelSelected($this->namedRuns($run_inputs), $this->currentUser, $reason),
      $machine_input !== '' => $this->interventions->cancelOnMachine($machine_input, $this->currentUser, $reason),
      default => $this->interventions->cancelForTicket($this->readableTicket($ticket_input), $this->currentUser, $reason, $ticket_input),
    };
    $cancelled = [];
    foreach ($runs as $run) {
      $cancelled[] = ['run' => (string) $run->uuid(), 'ticket' => (string) $run->getTicket()?->getIdentifier()];
    }
    $message = $cancelled === [] ? new TranslatableMarkup('No active run cancelled.') : new TranslatableMarkup('Runs cancelled.');
    return ExecutableResult::success($message, [
      'runs' => array_column($cancelled, 'run'),
      'cancelled' => $cancelled,
    ]);
  }

  /**
   * The runs with these uuids.
   *
   * An unknown run is refused like one the caller may not cancel.
   *
   * @param list<string> $uuids
   *   The run UUIDs.
   *
   * @return list<\Drupal\bb_core\Entity\BbRunInterface>
   *   The runs.
   */
  private function namedRuns(array $uuids): array {
    return array_map(fn (string $uuid): BbRunInterface => $this->interventions->runByUuid($uuid)
      ?? throw new \InvalidArgumentException(sprintf('You may not cancel run %s.', $uuid)), $uuids);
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
