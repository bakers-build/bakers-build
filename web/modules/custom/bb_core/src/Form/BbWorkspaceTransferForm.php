<?php

declare(strict_types=1);

namespace Drupal\bb_core\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Workspace\Transfer\TransferInventory;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransfer;
use Drupal\bb_core\Workspace\Transfer\WorkspaceTransferRefused;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Transfers a workspace into another one its owner owns, in two steps.
 *
 * The first step picks the target; the second shows what moves, what the
 * transfer changes and what refuses it, and confirms by the typed slug like
 * the delete form. Nothing is written before that confirmation.
 */
final class BbWorkspaceTransferForm extends EntityForm {

  use DeleteDialogFormTrait;

  /**
   * The transfer service.
   *
   * Protected, not private: the form object is serialized into the form cache
   * between the steps, and its service references are restored from the
   * parent class, which cannot reach a private property.
   */
  protected WorkspaceTransfer $transfer;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->transfer = $container->get('bb_core.workspace_transfer');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_workspace_transfer_form';
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state): array {
    // A native round trip, as on the delete form.
    $form['#attributes']['data-hx-boost'] = 'false';
    $form['messages'] = ['#type' => 'status_messages', '#weight' => -100];
    $target = $this->target($form_state);
    return $target === NULL ? $this->chooseStep($form, $form_state) : $this->confirmStep($form, $target);
  }

  /**
   * Step one: which of the owner's other workspaces takes everything.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function chooseStep(array $form, FormStateInterface $form_state): array {
    $targets = $this->transfer->targets($this->workspace(), $this->currentUser());
    if ($targets === []) {
      $form['none'] = ['#markup' => $this->t('You own no other workspace.')];
      return $form;
    }
    $form['target'] = [
      '#type' => 'select',
      '#title' => $this->t('Move everything of %name into', ['%name' => $this->workspace()->label()]),
      '#options' => $targets,
      '#required' => TRUE,
      '#default_value' => $form_state->getValue('target'),
    ];
    return $form;
  }

  /**
   * Step two: what moves, what changes, what refuses; then the typed slug.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\bb_core\Entity\BbWorkspaceInterface $target
   *   The chosen target.
   *
   * @return array<string, mixed>
   *   The form.
   */
  private function confirmStep(array $form, BbWorkspaceInterface $target): array {
    $inventory = $this->transfer->preview($this->workspace(), $target, $this->currentUser());
    $form['summary'] = $this->note('neutral', $this->t('Into %target', ['%target' => $target->label()]), $this->countLines($inventory));
    if ($inventory->warnings() !== []) {
      $form['warnings'] = $this->note('attention', $this->t('Consequences'), $inventory->warnings());
    }
    if ($inventory->refusals() !== []) {
      $form['refusals'] = [
        '#type' => 'component',
        '#component' => 'bb_theme:message',
        '#props' => ['status' => 'warning'],
        '#slots' => ['body' => ['#theme' => 'item_list', '#items' => $inventory->refusals()]],
      ];
      return $form;
    }
    $form['confirm_slug'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Type the workspace slug %slug to confirm', ['%slug' => $this->workspace()->getSlug()]),
      '#required' => TRUE,
    ];
    return $form;
  }

  /**
   * A note with a lead and one line per item.
   *
   * @param string $tone
   *   The note's tone.
   * @param \Stringable $lead
   *   The lead.
   * @param list<string|\Stringable> $lines
   *   The lines.
   *
   * @return array<string, mixed>
   *   The component.
   */
  private function note(string $tone, \Stringable $lead, array $lines): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['tone' => $tone, 'lead' => (string) $lead],
      '#slots' => ['body' => ['#theme' => 'item_list', '#items' => $lines]],
    ];
  }

  /**
   * One "Kind: count" line per kind that moves.
   *
   * @return list<string>
   *   The lines.
   */
  private function countLines(TransferInventory $inventory): array {
    $lines = [];
    foreach ($inventory->counts() as $kind => $count) {
      $lines[] = $kind . ': ' . $count;
    }
    return $lines === [] ? [(string) $this->t('Nothing to move.')] : $lines;
  }

  /**
   * {@inheritdoc}
   */
  protected function actions(array $form, FormStateInterface $form_state): array {
    $target = $this->target($form_state);
    $actions = ['submit' => ['#type' => 'submit', '#button_type' => 'primary']];
    if ($target === NULL) {
      $actions['submit']['#value'] = $this->t('Continue');
      $actions['submit']['#submit'] = ['::chooseTarget'];
      $actions['submit']['#access'] = isset($form['target']);
      return $actions;
    }
    $actions['submit']['#value'] = $this->t('Transfer workspace');
    $actions['submit']['#submit'] = ['::submitForm'];
    $actions['submit']['#access'] = isset($form['confirm_slug']);
    return $actions;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form = parent::buildForm($form, $form_state);
    $this->attachDeleteDialog($form);
    return $form;
  }

  /**
   * Keeps the chosen target and shows the confirmation step.
   *
   * @param array<string, mixed> $form
   *   The form; unused.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @SuppressWarnings("PHPMD.UnusedFormalParameter")
   */
  public function chooseTarget(array &$form, FormStateInterface $form_state): void {
    $form_state->set('target', (int) $form_state->getValue('target'));
    $form_state->setRebuild();
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): BbWorkspaceInterface {
    if ($this->target($form_state) !== NULL && trim((string) $form_state->getValue('confirm_slug')) !== $this->workspace()->getSlug()) {
      $form_state->setErrorByName('confirm_slug', $this->t('The slug does not match. Type %slug to transfer this workspace.', ['%slug' => $this->workspace()->getSlug()]));
    }
    return $this->workspace();
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $target = $this->target($form_state);
    if ($target === NULL) {
      return;
    }
    try {
      $this->transfer->transfer($this->workspace(), $target, $this->currentUser());
    }
    catch (WorkspaceTransferRefused $refused) {
      // Something changed since the confirmation step was shown.
      $this->messenger()->addError($this->t('The transfer was refused: @reasons', ['@reasons' => strip_tags($refused->getMessage())]));
      $form_state->setRebuild();
      return;
    }
    catch (\Throwable $error) {
      // Everything was rolled back; say so instead of an error page.
      $this->logger('bb_core')->error('Transfer of workspace @id failed: @message', [
        '@id' => $this->workspace()->id(),
        '@message' => $error->getMessage(),
      ]);
      $this->messenger()->addError($this->t('The transfer failed; nothing was moved.'));
      $form_state->setRebuild();
      return;
    }
    $this->messenger()->addStatus($this->t('Moved everything into @target. @source can now be deleted.', [
      '@target' => $target->label(),
      '@source' => $this->workspace()->label(),
    ]));
    $form_state->setRedirectUrl(Url::fromRoute('bb_core.bb_workspace.settings', ['bb_workspace' => $this->workspace()->getSlug()]));
  }

  /**
   * {@inheritdoc}
   *
   * The transfer writes through its own service; the entity is not saved.
   */
  public function save(array $form, FormStateInterface $form_state): int {
    return 0;
  }

  /**
   * The chosen target, once the first step is done.
   */
  private function target(FormStateInterface $form_state): ?BbWorkspaceInterface {
    $id = $form_state->get('target');
    if (!$id) {
      return NULL;
    }
    $target = $this->entityTypeManager->getStorage('bb_workspace')->load($id);
    return $target instanceof BbWorkspaceInterface ? $target : NULL;
  }

  /**
   * The workspace being transferred.
   */
  private function workspace(): BbWorkspaceInterface {
    $entity = $this->getEntity();
    assert($entity instanceof BbWorkspaceInterface);
    return $entity;
  }

}
