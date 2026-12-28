<?php

declare(strict_types=1);

namespace Drupal\bb_track\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbGroupInterface;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_track\Entity\Submission;
use Drupal\bb_track\Entity\Worklog;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Leads a submission's address to the week that shows its entries.
 */
final class SubmissionController implements ContainerInjectionInterface {

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly AccountInterface $currentUser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('entity_type.manager'), $container->get('current_user'));
  }

  /**
   * My time if one workspace holds every entry, else the personal calendar.
   */
  public function week(Submission $bb_track_submission): RedirectResponse {
    $storage = $this->entityTypeManager->getStorage('bb_track_worklog');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition('submission_id', $bb_track_submission->id())
      ->condition('owner_user_id', $bb_track_submission->getOwnerId())
      ->condition('voided', 0)->sort('work_date')->sort('id')->execute();
    $query = ['mode' => 'week'];
    $workspaces = [];
    foreach ($storage->loadMultiple($ids) as $entry) {
      if ($entry instanceof Worklog) {
        $query['date'] ??= $entry->get('work_date')->value;
        $project = $entry->get('project_id')->entity;
        $group = $project instanceof BbProjectInterface ? $project->get('group_id')->entity : NULL;
        $workspace = $group instanceof BbGroupInterface ? $group->get('workspace_id')->entity : NULL;
        $workspaces[(int) $workspace?->id()] = $workspace;
      }
    }
    $workspace = count($workspaces) === 1 ? reset($workspaces) : NULL;
    $url = $workspace instanceof BbWorkspaceInterface
      ? Url::fromRoute('view.worklog.page', ['bb_workspace' => $workspace->getSlug()])
      : Url::fromRoute('view.worklog.personal', ['user' => $this->currentUser->id()]);
    // The address before rendering: a cacheable redirect would need metadata.
    return new RedirectResponse($url->setOption('query', $query)->toString(TRUE)->getGeneratedUrl());
  }

}
