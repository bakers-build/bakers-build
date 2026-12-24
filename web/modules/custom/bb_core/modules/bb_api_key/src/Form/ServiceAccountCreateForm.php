<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\bb_api_key\ServiceAccountManager;
use Drupal\bb_core\Entity\BbTeamInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Creates a workspace service account and reveals its first key once.
 *
 * Beyond a personal key it takes three choices: the service
 * account's workspace role (Guest/Contributor), its team, and its team role
 * (Member/Reporter). `ServiceAccountManager::create()` re-validates every
 * choice and performs the atomic write; this form only shapes the input and
 * the one-time result.
 */
final class ServiceAccountCreateForm extends OneTimeKeyFormBase {

  /**
   * Performs the atomic create and the first key issuance.
   */
  protected ServiceAccountManager $serviceAccountManager;

  /**
   * Loads the workspace's teams.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    $form = parent::create($container);
    $form->serviceAccountManager = $container->get(ServiceAccountManager::class);
    $form->entityTypeManager = $container->get('entity_type.manager');
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'bb_service_account_create_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $workspace = $this->workspace();
    $form['#cache']['max-age'] = 0;
    $form['#theme'] = 'bb_create_dialog';

    $result = $this->issued($form_state);
    if ($result !== NULL) {
      return $this->buildResult(
        $form,
        $this->t('This secret is shown once. Save it now — it cannot be shown again. The account name is %name; if you lose the secret, create a new key for it from this list.', ['%name' => $result['name']]),
        $result,
        ['ci_hint' => $this->caption($this->t('Store the secret as a masked/protected CI variable, e.g. BAKERS_CONSUMER_SECRET. Keep the client ID separately; it is not secret.'))],
      );
    }

    $teams = $this->teamOptions($workspace);
    if ($teams === []) {
      $form['no_team'] = [
        '#type' => 'component',
        '#component' => 'bb_theme:note',
        '#props' => ['tone' => 'attention'],
        '#slots' => [
          'body' => (string) $this->t('This workspace has no team yet. Create a team and associate the intended project with it before creating a service account.'),
        ],
        '#picker_region' => 'lines',
      ];
      $form['actions'] = [
        '#type' => 'actions',
        'close' => $this->returnButton('ghost', $this->t('Close')),
      ];
      $this->attachDialogHtmx($form);
      return $form;
    }

    $form['nonce'] = $this->nonceElement($form_state);

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Name'),
      '#description' => $this->t('A name for this automation, e.g. the pipeline it authenticates. The stored account name is generated from it.'),
      '#maxlength' => 255,
      '#required' => TRUE,
      '#picker_region' => 'lines',
    ];
    $form['workspace_role'] = [
      '#type' => 'select',
      '#title' => $this->t('Workspace role'),
      '#options' => [
        'guest' => $this->t('Guest'),
        'contributor' => $this->t('Contributor'),
      ],
      '#default_value' => 'guest',
      '#description' => $this->t('Guest reads the projects of its team. Contributor also works on tickets and can register/claim with Runner, in its team scope.'),
      '#picker_region' => 'lines',
    ];
    $form['team_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Team'),
      '#options' => $teams,
      '#default_value' => (string) array_key_first($teams),
      '#description' => $this->t('Grants access to the projects associated with this team.'),
      '#required' => TRUE,
      '#picker_region' => 'lines',
    ];
    $form['team_role'] = [
      '#type' => 'select',
      '#title' => $this->t('Team role'),
      '#options' => [
        'reporter' => $this->t('Reporter — can create tickets in this team'),
        'member' => $this->t('Member — read only'),
      ],
      '#default_value' => 'reporter',
      '#picker_region' => 'lines',
    ];
    $form['key_label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Key name'),
      '#description' => $this->t('Shown in the key list, e.g. the pipeline or CI variable that uses this key.'),
      '#maxlength' => 255,
      '#required' => TRUE,
      '#picker_region' => 'lines',
    ];
    // Not required: a ticked box needs no date, and validateExpiry() refuses a
    // missing one otherwise.
    $form['expires'] = ['#required' => FALSE] + $this->expiresElement($this->t('UTC date. Choose any day from tomorrow through one year from today; defaults to 90 days out. The key stops working at the start of the following UTC day.'));
    $form['never_expires'] = $this->neverExpiresElement();
    $form['provisioner'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('May provision service accounts'),
      '#description' => $this->t('Lets this account create service accounts in every team of this workspace, add them to those teams, read and update the team projects of this workspace and manage the keys through the bakers tools. Cannot be changed later.'),
      '#default_value' => FALSE,
      '#picker_region' => 'lines',
    ];
    $form['actions'] = $this->actionsElement($this->t('Create service account'));
    $this->attachDialogHtmx($form);
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (is_array($form_state->get('result')) || !isset($form['label'])) {
      return;
    }
    $this->validateExpiry($form_state);
    $this->validateLabel($form_state);
    if (!is_numeric($form_state->getValue('team_id'))) {
      $form_state->setErrorByName('team_id', $this->t('Choose a team.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function nonceCollection(): string {
    return 'bb_service_account_nonce';
  }

  /**
   * {@inheritdoc}
   */
  protected function nonceBinding(FormStateInterface $form_state): array {
    return [
      'uid' => (int) $this->currentUser()->id(),
      'workspace' => (int) $this->workspace()->id(),
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function issue(FormStateInterface $form_state): ?array {
    $workspace = $this->workspace();
    $team = $this->entityTypeManager->getStorage('bb_team')->load((int) $form_state->getValue('team_id'));
    if (!$team instanceof BbTeamInterface || (int) $team->get('workspace_id')->target_id !== (int) $workspace->id()) {
      $this->messenger()->addError($this->t('Choose a team in this workspace.'));
      return NULL;
    }
    try {
      $issued = $this->serviceAccountManager->create(
        $workspace,
        $team,
        (string) $form_state->getValue('label'),
        (string) $form_state->getValue('workspace_role'),
        (string) $form_state->getValue('team_role'),
        $this->postedExpiry($form_state),
        $this->currentUser(),
        (string) $form_state->getValue('key_label'),
        (bool) $form_state->getValue('provisioner'),
      );
    }
    catch (\Throwable $error) {
      $this->logger('bb_api_key')->error('Service account creation failed: @class', ['@class' => get_class($error)]);
      $this->messenger()->addError($this->t('The service account could not be created. @reason', ['@reason' => $error instanceof \InvalidArgumentException ? $error->getMessage() : '']));
      return NULL;
    }
    return [
      'name' => $issued['user']->getAccountName(),
      'client_id' => (string) $issued['consumer']->get('client_id')->value,
      'secret' => (string) $issued['secret'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function fallbackUrl(): ?Url {
    $workspace = $this->getRequest()->attributes->get('bb_workspace');
    return $workspace instanceof BbWorkspaceInterface
      ? Url::fromRoute('view.bb_service_accounts.settings', ['bb_workspace' => $workspace->getSlug()])
      : NULL;
  }

  /**
   * The route's workspace, which the acting account must administer.
   */
  private function workspace(): BbWorkspaceInterface {
    $workspace = $this->getRouteMatch()->getParameter('bb_workspace');
    if (!$workspace instanceof BbWorkspaceInterface || !$workspace->access('update', $this->currentUser())) {
      throw new AccessDeniedHttpException();
    }
    return $workspace;
  }

  /**
   * The workspace's teams by label, in name order; empty blocks creation.
   *
   * @return array<int|string, string>
   *   Team labels keyed by id.
   */
  private function teamOptions(BbWorkspaceInterface $workspace): array {
    $storage = $this->entityTypeManager->getStorage('bb_team');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('workspace_id', $workspace->id())
      ->sort('name')
      ->execute();
    $options = [];
    foreach ($storage->loadMultiple($ids) as $team) {
      $options[$team->id()] = (string) $team->label();
    }
    return $options;
  }

}
