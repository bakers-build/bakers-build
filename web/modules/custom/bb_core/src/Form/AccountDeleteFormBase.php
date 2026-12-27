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

  use DeleteDialogFormTrait;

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
    $form['#attributes']['data-hx-boost'] = 'false';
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
      $this->attachDeleteDialog($form);
      return $form;
    }
    foreach ($this->consequences($this->deletion->effects($user)) as $tone => $lines) {
      $form['consequences'][$tone] = [
        '#type' => 'component',
        '#component' => 'bb_theme:note',
        '#props' => ['tone' => $tone],
        '#slots' => ['body' => ['#theme' => 'item_list', '#items' => $lines]],
      ];
    }
    $this->attachDeleteDialog($form);
    return $form;
  }

  /**
   * One sentence per effect; an effect that touches nothing is left out.
   *
   * What is lost for good needs attention; what lets go of the account is
   * neutral.
   *
   * @param array{workspaces: array<int|string, \Drupal\Core\Entity\ContentEntityInterface>, tickets: array<int|string, mixed>, deleted_machines: array<int|string, mixed>, disabled_machines: array<int|string, mixed>, triggers: array<int|string, mixed>, networks: array<int|string, \Drupal\Core\Entity\ContentEntityInterface>, private_projects: array<int|string, mixed>, authored: array<string, int>} $effects
   *   The effects, as AccountDeletion::effects() returns them.
   *
   * @return array{attention: list<\Drupal\Core\StringTranslation\TranslatableMarkup|\Drupal\Core\StringTranslation\PluralTranslatableMarkup>, neutral: list<\Drupal\Core\StringTranslation\TranslatableMarkup|\Drupal\Core\StringTranslation\PluralTranslatableMarkup>}
   *   The sentences by the tone of their note.
   */
  protected function consequences(array $effects): array {
    $lost = [];
    $detached = [];
    if ($effects['tickets'] !== []) {
      $detached[] = $this->formatPlural(count($effects['tickets']), 'The account is removed as assignee, reviewer and runner from 1 open ticket.', 'The account is removed as assignee, reviewer and runner from @count open tickets.');
    }
    if ($effects['deleted_machines'] !== []) {
      $lost[] = $this->formatPlural(count($effects['deleted_machines']), '1 machine is deleted with its runners.', '@count machines are deleted with their runners.');
    }
    if ($effects['disabled_machines'] !== []) {
      $detached[] = $this->formatPlural(count($effects['disabled_machines']), '1 machine with run or ticket history is disabled, not deleted.', '@count machines with run or ticket history are disabled, not deleted.');
    }
    if ($effects['triggers'] !== []) {
      $detached[] = $this->formatPlural(count($effects['triggers']), '1 ticket trigger that acts as this account stops.', '@count ticket triggers that act as this account stop.');
    }
    if ($effects['networks'] !== []) {
      $lost[] = $this->t('The sync of the private network of @names stops. Choose another sync account in the workspace settings.', ['@names' => implode(', ', array_map(static fn ($workspace): string => (string) $workspace->label(), $effects['networks']))]);
    }
    if ($effects['private_projects'] !== []) {
      $lost[] = $this->formatPlural(count($effects['private_projects']), '1 private project stays, but only the site administrator can open it and its tickets afterwards.', '@count private projects stay, but only the site administrator can open them and their tickets afterwards.');
    }
    $lost[] = $this->authorship($effects['authored']);
    $detached[] = $this->t('Teams, groups and projects it owns stay.');
    return ['attention' => $lost, 'neutral' => $detached];
  }

  /**
   * What becomes of the content the account wrote.
   *
   * @param array<string, int> $authored
   *   The count per entity type.
   */
  private function authorship(array $authored): TranslatableMarkup {
    $counts = [];
    foreach ($authored as $type => $count) {
      $counts[] = (string) match ($type) {
        'bb_ticket' => $this->formatPlural($count, '1 ticket', '@count tickets'),
        'bb_comment' => $this->formatPlural($count, '1 comment', '@count comments'),
        'bb_run' => $this->formatPlural($count, '1 run', '@count runs'),
        'bb_thread' => $this->formatPlural($count, '1 thread', '@count threads'),
        default => $this->formatPlural($count, '1 worklog', '@count worklogs'),
      };
    }
    return $counts === []
      ? $this->t('Whatever the account wrote stays and shows "Unknown user" as author. The author cannot be restored.')
      : $this->t('What the account wrote stays and shows "Unknown user" as author: @counts. The author cannot be restored.', ['@counts' => implode(', ', $counts)]);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->account !== NULL) {
      // Blocked since the form was opened: show the refusal.
      if ($this->deletion->refusal($this->account, $this->currentUser()) !== NULL || $this->deletion->busyMachines($this->account) !== []) {
        $form_state->setRebuild();
        return;
      }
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
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
