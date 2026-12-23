<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\Core\Utility\Error;
use Drupal\bb_api_key\ServiceAccountCleanupException;
use Drupal\bb_api_key\ServiceAccountDeletion;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Conductor\MachineRemovalGuard;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\TicketNavigation;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms deleting a service account, naming what goes with it.
 */
final class ServiceAccountDeleteForm extends ConfirmFormBase {

  /**
   * The account being deleted.
   */
  protected ?UserInterface $account = NULL;

  public function __construct(
    protected ServiceAccountManager $serviceAccountManager,
    protected ServiceAccountDeletion $deletion,
    protected MachineRemovalGuard $machineGuard,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get(ServiceAccountManager::class),
      $container->get(ServiceAccountDeletion::class),
      $container->get(MachineRemovalGuard::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_service_account_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Delete the service account @name?', ['@name' => $this->account?->getDisplayName()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('The keys and tokens of @name are revoked and the account is removed. This cannot be undone.', ['@name' => $this->account?->getDisplayName()]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Delete');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return $this->listUrl();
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
    $effects = $this->deletion->effects($user);
    $form['consequences'] = ['#weight' => -10];
    foreach ($effects['busy'] as $id => $machine) {
      $form['consequences'][$id] = $this->machineGuard->blockedMessage($machine, $this->machineGuard->blockers($machine));
    }
    if ($effects['busy'] !== []) {
      $form['actions']['submit']['#access'] = FALSE;
      unset($form['description']);
      return $form;
    }
    $form['consequences']['effects'] = [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['tone' => 'attention'],
      '#slots' => ['body' => ['#theme' => 'item_list', '#items' => $this->consequences($effects)]],
    ];
    return $form;
  }

  /**
   * One sentence per effect; an effect that touches nothing is left out.
   *
   * @param array{tickets: array<int|string, mixed>, deleted_machines: array<int|string, mixed>, disabled_machines: array<int|string, mixed>, triggers: array<int|string, mixed>, authored: array<string, int>} $effects
   *   The effects, as ServiceAccountDeletion::effects() returns them.
   *
   * @return list<\Drupal\Core\StringTranslation\TranslatableMarkup|\Drupal\Core\StringTranslation\PluralTranslatableMarkup>
   *   The sentences.
   */
  private function consequences(array $effects): array {
    $lines = [];
    if ($effects['tickets'] !== []) {
      $lines[] = $this->formatPlural(count($effects['tickets']), 'It is removed as assignee, reviewer and runner from 1 open ticket.', 'It is removed as assignee, reviewer and runner from @count open tickets.');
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
      ? $this->t('Whatever it wrote stays and shows "Unknown user" as author. The author cannot be restored.')
      : $this->t('What it wrote stays and shows "Unknown user" as author: @counts. The author cannot be restored.', ['@counts' => implode(', ', $counts)]);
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
        $this->serviceAccountManager->delete($this->account, $this->currentUser());
        $this->messenger()->addStatus($this->t('Service account %name deleted.', ['%name' => $name]));
      }
      catch (ServiceAccountCleanupException $error) {
        Error::logException($this->logger('bb_api_key'), $error->getPrevious() ?? $error);
        $this->messenger()->addError($this->t('The account is blocked, but it could not be deleted completely. Try Delete again.'));
      }
      catch (\RuntimeException | \InvalidArgumentException $error) {
        $this->messenger()->addError($error->getMessage());
      }
    }
    // Core drops redirects on htmx submits; the boosted shell posts this form.
    TicketNavigation::finishAt($this->listUrl(), $form_state, $this->getRequest());
  }

  /**
   * Back to the Service Accounts list for this route's workspace.
   */
  private function listUrl(): Url {
    $workspace = $this->getRequest()->attributes->get('bb_workspace');
    return $workspace instanceof BbWorkspaceInterface
      ? Url::fromRoute('view.bb_service_accounts.settings', ['bb_workspace' => $workspace->getSlug()])
      : Url::fromRoute('<front>');
  }

}
