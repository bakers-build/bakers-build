<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Form\TicketNavigation;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A lead hands the groups and teams a provisioner owns to another one.
 *
 * ServiceAccountProvisioner::handOver() decides; this form only collects the
 * items and the new owner.
 */
final class ServiceAccountHandOverForm extends ConfirmFormBase {

  public function __construct(
    protected AccountProxyInterface $currentUserProxy,
    protected ServiceAccountProvisioner $provisioner,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('current_user'),
      $container->get(ServiceAccountProvisioner::class),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_service_account_hand_over_form';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Hand over what this service account owns?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('The new owner gets every right ownership carries, such as managing group webhooks and placing projects in teams; this account keeps none. Memberships do not change.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Hand over');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    $workspace = $this->getRequest()->attributes->get('bb_workspace');
    return $workspace instanceof BbWorkspaceInterface
      ? Url::fromRoute('view.bb_service_accounts.settings', ['bb_workspace' => $workspace->getSlug()])
      : Url::fromRoute('<front>');
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?UserInterface $user = NULL): array {
    $form = parent::buildForm($form, $form_state);
    $form_state->set('user', $user);
    $options = [];
    foreach ($user === NULL ? [] : $this->provisioner->ownedBy($user) as $item) {
      $options[(string) $item->uuid()] = $item->getEntityTypeId() === 'bb_group'
        ? $this->t('Group: @name', ['@name' => $item->label()])
        : $this->t('Team: @name', ['@name' => $item->label()]);
    }
    $form['items'] = [
      '#type' => 'checkboxes',
      '#title' => $this->t('Groups and teams'),
      '#options' => $options,
      '#default_value' => array_keys($options),
      '#required' => TRUE,
      '#weight' => -10,
    ];
    $form['to'] = [
      '#type' => 'select',
      '#title' => $this->t('New owner'),
      '#options' => $user === NULL ? [] : $this->targets($user),
      '#empty_option' => $this->t('- Select a provisioner -'),
      '#required' => TRUE,
      '#weight' => -9,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $user = $form_state->get('user');
    $to = $this->entityTypeManager->getStorage('user')->load($form_state->getValue('to'));
    if ($user instanceof UserInterface && $to instanceof UserInterface) {
      $checked = array_filter((array) $form_state->getValue('items'));
      $items = array_filter($this->provisioner->ownedBy($user), static fn (ContentEntityInterface $item): bool => isset($checked[$item->uuid()]));
      try {
        $handed = $this->provisioner->handOver($user, $to, array_values($items), $this->currentUserProxy);
        $this->messenger()->addStatus($this->formatPlural(count($handed), 'Handed over 1 group or team to @name.', 'Handed over @count groups and teams to @name.', ['@name' => $to->getAccountName()]));
      }
      catch (\InvalidArgumentException $error) {
        $this->messenger()->addError($error->getMessage());
      }
    }
    // Core drops redirects on htmx submits; the boosted shell posts this form.
    TicketNavigation::finishAt($this->getCancelUrl(), $form_state, $this->getRequest());
  }

  /**
   * The other active provisioners of the account's workspace, by uid.
   *
   * @return array<int, string>
   *   Account names, by uid.
   */
  private function targets(UserInterface $user): array {
    $storage = $this->entityTypeManager->getStorage('user');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition(ServiceAccountManager::MARKER_FIELD, $user->get(ServiceAccountManager::MARKER_FIELD)->target_id)
      ->condition(ServiceAccountProvisioner::PROVISIONER_FIELD, 1)
      ->condition('status', 1)
      ->condition('uid', $user->id(), '<>')
      ->sort('name')
      ->execute();
    return array_map(static fn (UserInterface $account): string => $account->getAccountName(), $storage->loadMultiple($ids));
  }

}
