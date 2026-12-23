<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Utility\Error;
use Drupal\bb_core\Account\AccountCleanupException;
use Drupal\bb_core\Account\AccountDeletion;
use Drupal\bb_core\Conductor\MachineRemovalGuard;
use Drupal\user\UserInterface;

/**
 * Confirms deleting a user account, naming what goes with it.
 */
abstract class AccountDeleteFormBase extends ConfirmFormBase {

  /**
   * The account being deleted.
   */
  protected ?UserInterface $account = NULL;

  public function __construct(
    protected AccountDeletion $deletion,
    protected MachineRemovalGuard $machineGuard,
  ) {}

  /**
   * Deletes the account as the current user.
   */
  abstract protected function deleteAccount(UserInterface $user): void;

  /**
   * The message after the delete.
   */
  abstract protected function deletedMessage(string $name): TranslatableMarkup;

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Delete');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?UserInterface $user = NULL): array {
    $this->account = $user;
    $form = parent::buildForm($form, $form_state);
    if ($user === NULL) {
      return $form;
    }
    $form['consequences'] = ['#weight' => -10];
    $refusal = $this->deletion->refusal($user, $this->currentUser());
    if ($refusal !== NULL) {
      $form['consequences']['refusal'] = [
        '#type' => 'component',
        '#component' => 'bb_theme:message',
        '#props' => ['status' => 'warning'],
        '#slots' => ['body' => ['#markup' => $refusal]],
      ];
    }
    $busy = $this->deletion->busyMachines($user);
    foreach ($busy as $id => $machine) {
      $form['consequences'][$id] = $this->machineGuard->blockedMessage($machine, $this->machineGuard->blockers($machine));
    }
    if ($refusal !== NULL || $busy !== []) {
      $form['actions']['submit']['#access'] = FALSE;
      unset($form['description']);
      return $form;
    }
    $form['consequences']['effects'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['tone' => 'attention'],
      '#slots' => [
        'body' => ['#theme' => 'item_list', '#items' => $this->consequences($this->deletion->effects($user))],
      ],
    ];
    return $form;
  }

  /**
   * One sentence per effect; an effect that touches nothing is left out.
   *
   * @param array{workspaces: array<int|string, \Drupal\Core\Entity\ContentEntityInterface>, tickets: array<int|string, mixed>, deleted_machines: array<int|string, mixed>, disabled_machines: array<int|string, mixed>, triggers: array<int|string, mixed>, authored: array<string, int>} $effects
   *   The effects, as AccountDeletion::effects() returns them.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup|\Drupal\Core\StringTranslation\PluralTranslatableMarkup>
   *   The sentences.
   */
  protected function consequences(array $effects): array {
    $lines = [];
    if ($effects['tickets'] !== []) {
      $lines[] = $this->formatPlural(count($effects['tickets']), 'The account is removed as assignee, reviewer and runner from 1 open ticket.', 'The account is removed as assignee, reviewer and runner from @count open tickets.');
    }
    if ($effects['deleted_machines'] !== []) {
      $lines[] = $this->formatPlural(count($effects['deleted_machines']), '1 machine is deleted with its runners.', '@count machines are deleted with their runners.');
    }
    if ($effects['disabled_machines'] !== []) {
      $lines[] = $this->formatPlural(count($effects['disabled_machines']), '1 machine with run or ticket history is disabled, not deleted.', '@count machines with run or ticket history are disabled, not deleted.');
    }
    if ($effects['triggers'] !== []) {
      $lines[] = $this->formatPlural(count($effects['triggers']), '1 ticket trigger that acts as this account stops.', '@count ticket triggers that act as this account stop.');
    }
    $counts = [];
    foreach ($effects['authored'] as $type => $count) {
      $counts[] = (string) match ($type) {
        'bb_ticket' => $this->formatPlural($count, '1 ticket', '@count tickets'),
        'bb_comment' => $this->formatPlural($count, '1 comment', '@count comments'),
        'bb_run' => $this->formatPlural($count, '1 run', '@count runs'),
        default => $this->formatPlural($count, '1 worklog', '@count worklogs'),
      };
    }
    $lines[] = $counts === []
      ? $this->t('Whatever the account wrote stays and shows "Unknown user" as author. The author cannot be restored.')
      : $this->t('What the account wrote stays and shows "Unknown user" as author: @counts. The author cannot be restored.', ['@counts' => implode(', ', $counts)]);
    $lines[] = $this->t('Teams, groups and projects it owns stay.');
    return $lines;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->account !== NULL) {
      $name = $this->account->getDisplayName();
      try {
        $this->deleteAccount($this->account);
        $this->messenger()->addStatus($this->deletedMessage((string) $name));
      }
      catch (AccountCleanupException $error) {
        Error::logException($this->logger('bb_core'), $error->getPrevious() ?? $error);
        $this->messenger()->addError($this->t('The account is blocked, but it could not be deleted completely. Try Delete again.'));
      }
      catch (\RuntimeException | \InvalidArgumentException $error) {
        $this->messenger()->addError($error->getMessage());
      }
    }
    // Core drops redirects on htmx submits; the boosted shell posts this form.
    TicketNavigation::finishAt($this->getCancelUrl(), $form_state, $this->getRequest());
  }

}
