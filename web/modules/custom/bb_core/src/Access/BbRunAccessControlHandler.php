<?php

declare(strict_types=1);

namespace Drupal\bb_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity\EntityAccessControlHandler;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\ThreadRun;

/**
 * Allows conductor accounts to update their own run lease/observability data.
 */
final class BbRunAccessControlHandler extends EntityAccessControlHandler {

  private const CONDUCTOR_WRITABLE_FIELDS = [
    'state',
    'claim_expires_at',
    'started_at',
    'heartbeat',
    'worktree_path',
    // Why a thread's worktree stays on disk.
    'worktree_kept',
    // Chosen agent id, persisted by the conductor at dispatch.
    'agent',
    // Plugin ids of where the run works, written before its agent starts.
    'executor',
    'runtime',
    // `log` and `error_log` are the raw payload fields the conductor PATCHes;
    // preSave() writes each one through to a private file and clears it, so
    // the row never carries the payload. The six file/checksum/byte-count
    // fields that write-through produces (log_file, log_sha256, log_bytes and
    // the error_log equivalents) are deliberately NOT listed here — they are
    // derived server-side, so a conductor must not be able to PATCH a file
    // reference or a checksum directly.
    'log',
    // Failure detail written by the conductor when it terminalises the run to
    // `failed` on a dispatch/setup error.
    'error_log',
    // Omission-close flag: a recognized oversize upload falls back to a small
    // PATCH that sets this; BbRun::preSave() consumes it and clears it.
    'log_upload_omitted',
    'closed',
    'closed_date',
    // Footprint metrics — written by the run owner at close.
    'tokens',
    'duration_s',
    'active_s',
    'agent_turns',
    'tool_calls',
    'user_prompts',
    'user_prompt_words',
    // Runtime provenance — written by the run owner in the same close write as
    // the footprint metrics above.
    'harness',
    'model',
    'model_version',
  ];

  /**
   * The fields that carry a log's content, file reference or checksum.
   *
   * The `*_bytes` sizes stay readable: rows use them to tell whether a log
   * exists.
   */
  private const LOG_FIELDS = [
    'log',
    'error_log',
    'log_file',
    'error_log_file',
    'log_sha256',
    'error_log_sha256',
  ];

  /**
   * Grants view and update access to the conductor that owns the run entity.
   *
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    if ($entity instanceof ThreadRun && !in_array($operation, ['view', 'view_log'], TRUE)) {
      // No rank and no administrator acts on another person's machine.
      return $this->ownerAccess($entity, $operation, $account)
        ?? AccessResult::forbidden('Only the runner\'s owner changes a thread\'s run.')->cachePerUser()->addCacheableDependency($entity);
    }
    if ($operation === 'view_log') {
      // Logs may carry paths and tool output: reading them follows managing
      // the run (admin, owner, subject editor), not viewing it.
      $admin = AccessResult::allowedIfHasPermission($account, (string) $this->entityType->getAdminPermission());
      if ($admin->isAllowed()) {
        return $admin;
      }
      return $this->ownerAccess($entity, 'view', $account)
        ?? $this->subjectEditorAccess($entity, 'update', $account)
        ?? AccessResult::neutral()->cachePerUser()->addCacheableDependency($admin)->addCacheableDependency($entity);
    }
    $result = parent::checkAccess($entity, $operation, $account);
    if ($result->isAllowed()) {
      return $result;
    }
    return $this->ownerAccess($entity, $operation, $account)
      ?? $this->subjectEditorAccess($entity, $operation, $account)
      ?? $result;
  }

  /**
   * {@inheritdoc}
   *
   * Only the claim creates a thread's run.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    return $entity_bundle === 'thread'
      ? AccessResult::forbidden('Only a claim creates a thread\'s run.')
      : parent::checkCreateAccess($account, $context, $entity_bundle);
  }

  /**
   * Checks whether the conductor owner may access the run.
   */
  private function ownerAccess(EntityInterface $entity, string $operation, AccountInterface $account): ?AccessResultInterface {
    if (!in_array($operation, ['view', 'update'], TRUE)
      || !$account->hasPermission('register bakers conductor')
      || !$entity instanceof BbRunInterface
      || !$this->ownsRun($entity, $account)) {
      return NULL;
    }
    $result = AccessResult::allowed()->cachePerUser()->addCacheableDependency($entity);
    if ($entity instanceof ThreadRun && $operation === 'view') {
      // A thread's run is read with its project, also by the runner's owner.
      $thread_access = $entity->getSubject()?->access('view', $account, TRUE);
      return $thread_access?->isAllowed() ? $result->addCacheableDependency($thread_access) : NULL;
    }
    return $result;
  }

  /**
   * The right to manage a run follows the right to edit its subject.
   */
  private function subjectEditorAccess(EntityInterface $entity, string $operation, AccountInterface $account): ?AccessResultInterface {
    if ($operation !== 'update' || !$entity instanceof BbRunInterface) {
      return NULL;
    }
    $subject = $entity->getSubject();
    if ($subject === NULL) {
      return NULL;
    }
    $subject_access = $subject->access('update', $account, TRUE);
    return $subject_access->isAllowed()
      ? AccessResult::allowed()->addCacheableDependency($subject_access)->addCacheableDependency($entity)
      : NULL;
  }

  /**
   * Restricts conductors to the allowed lease and observability fields only.
   *
   * {@inheritdoc}
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $run = $items?->getEntity();
    if ($operation === 'view') {
      return $this->logFieldViewAccess($run, $field_definition, $account)
        ->orIf(parent::checkFieldAccess($operation, $field_definition, $account, $items));
    }
    if ($operation === 'edit' && $this->isFixed($run, $field_definition)) {
      return AccessResult::forbidden('A thread\'s run only takes lease and observability fields.');
    }
    if ($operation !== 'edit' || $account->hasPermission('administer bakers')) {
      return parent::checkFieldAccess($operation, $field_definition, $account, $items);
    }
    // A subject editor cancels a run they do not own. Only the state field,
    // and only on the strength of subject update access, is delegated. This
    // check runs regardless of `register bakers conductor`: that permission is
    // the cockpit's own shape, not a precondition for the subject-delegated
    // grant below.
    $subject_access = $this->subjectStateAccess(
      $run,
      $field_definition->getName(),
      $account,
    );
    if ($subject_access?->isAllowed()) {
      return AccessResult::allowed()
        ->cachePerUser()
        ->addCacheableDependency($subject_access)
        ->addCacheableDependency($run);
    }
    $is_subject_editor = $run instanceof BbRunInterface
      && $this->subjectEditorAccess($run, 'update', $account)?->isAllowed();
    if ($is_subject_editor && !$account->hasPermission('register bakers conductor')) {
      // Delegated access grants only the state write above; every other
      // field of a run this account does not own is conductor telemetry and
      // stays closed — a hand-corrected telemetry value is worse
      // than a wrong one.
      return AccessResult::forbidden('Ticket editors may only change a run\'s state.')
        ->cachePerUser()
        ->addCacheableDependency($run);
    }
    return $this->conductorFieldAccess($run, $field_definition, $account)
      ?? parent::checkFieldAccess($operation, $field_definition, $account, $items);
  }

  /**
   * Whether nobody may edit the field, not even an administrator.
   *
   * Moved to another thread or runner, a thread's run would act on another
   * person's.
   */
  private function isFixed(?EntityInterface $run, FieldDefinitionInterface $field_definition): bool {
    return $run instanceof ThreadRun && !in_array($field_definition->getName(), self::CONDUCTOR_WRITABLE_FIELDS, TRUE);
  }

  /**
   * A log field's view verdict: forbidden, or neutral, with its cacheability.
   *
   * Neutral for any other field.
   */
  private function logFieldViewAccess(?EntityInterface $run, FieldDefinitionInterface $field_definition, AccountInterface $account): AccessResultInterface {
    if (!$run instanceof BbRunInterface || !in_array($field_definition->getName(), self::LOG_FIELDS, TRUE)) {
      return AccessResult::neutral();
    }
    $log_access = $run->access('view_log', $account, TRUE);
    return ($log_access->isAllowed()
      ? AccessResult::neutral()
      : AccessResult::forbidden('Reading a run log needs the right to manage the run.'))
      ->addCacheableDependency($log_access);
  }

  /**
   * Restricts a conductor account to its own run's lease/observability fields.
   */
  private function conductorFieldAccess(?EntityInterface $run, FieldDefinitionInterface $field_definition, AccountInterface $account): ?AccessResultInterface {
    if (!$account->hasPermission('register bakers conductor')) {
      return NULL;
    }
    if ($run instanceof BbRunInterface && !$this->ownsRun($run, $account)) {
      return AccessResult::forbidden('Runner accounts may only write their own runs.')
        ->cachePerUser()
        ->addCacheableDependency($run);
    }
    if (!in_array($field_definition->getName(), self::CONDUCTOR_WRITABLE_FIELDS, TRUE)) {
      return AccessResult::forbidden('Runner accounts may only write lease and observability fields.')
        ->cachePerPermissions();
    }
    return NULL;
  }

  /**
   * Gets the subject access result that delegates the run's state field.
   */
  private function subjectStateAccess(
    ?EntityInterface $entity,
    string $field_name,
    AccountInterface $account,
  ): ?AccessResultInterface {
    if (!$entity instanceof BbRunInterface || $field_name !== 'state') {
      return NULL;
    }
    return $this->subjectEditorAccess($entity, 'update', $account);
  }

  /**
   * Checks whether the given account owns the conductor linked to this run.
   *
   * @param \Drupal\bb_core\Entity\BbRunInterface $run
   *   The run entity to inspect.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to compare against.
   *
   * @return bool
   *   TRUE if the account's user ID matches the conductor's owner_user_id.
   */
  private function ownsRun(BbRunInterface $run, AccountInterface $account): bool {
    $conductor = $run->get('conductor_id')->entity;
    if (!$conductor instanceof BbConductorInterface) {
      return FALSE;
    }
    return $conductor->isOwnedBy($account);
  }

}
