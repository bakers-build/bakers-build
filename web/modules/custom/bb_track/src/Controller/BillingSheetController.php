<?php

declare(strict_types=1);

namespace Drupal\bb_track\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Render\EntityFormSurface;
use Drupal\bb_track\Entity\BillingSheet;
use Drupal\bb_track\Statistics\BillingSheetDetailPage;
use Drupal\bb_track\Statistics\BillingSheetListPage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The billing sheet lists of a workspace and a project, and the detail page.
 */
final class BillingSheetController implements ContainerInjectionInterface {

  /**
   * Constructs the controller.
   */
  public function __construct(
    private readonly BillingSheetListPage $listPage,
    private readonly BillingSheetDetailPage $detailPage,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('bb_track.billing_sheet_list_page'),
      $container->get('bb_track.billing_sheet_detail_page'),
    );
  }

  /**
   * The sheets of the whole workspace.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  public function workspaceList(RouteMatchInterface $route_match, Request $request): array {
    $workspace = $this->workspace($route_match);
    $url = Url::fromRoute('bb_track.workspace.billing_sheets', ['bb_workspace' => $workspace->get('slug')->value]);
    return EntityFormSurface::wrap($this->listPage->build($workspace, NULL, $url, $request));
  }

  /**
   * The sheets of the accounts of one project.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  public function projectList(RouteMatchInterface $route_match, Request $request): array {
    $workspace = $this->workspace($route_match);
    $project = $route_match->getParameter('bb_project');
    $group = $project instanceof ContentEntityInterface ? $project->get('group_id')->entity : NULL;
    if (!$group instanceof ContentEntityInterface || (int) $group->get('workspace_id')->target_id !== (int) $workspace->id()) {
      throw new NotFoundHttpException('No such project in this workspace.');
    }
    $url = Url::fromRoute('bb_track.project.billing_sheets', [
      'bb_workspace' => $workspace->get('slug')->value,
      'bb_project' => $project->uuid(),
    ]);
    return EntityFormSurface::wrap($this->listPage->build($workspace, (int) $project->id(), $url, $request));
  }

  /**
   * One sheet.
   *
   * @return array<string, mixed>
   *   The page render array.
   */
  public function detail(RouteMatchInterface $route_match, Request $request): array {
    $workspace = $this->workspace($route_match);
    $sheet = $route_match->getParameter('bb_track_billing_sheet');
    if (!$sheet instanceof BillingSheet || (int) $sheet->get('workspace_id')->target_id !== (int) $workspace->id()) {
      throw new NotFoundHttpException('No such billing sheet in this workspace.');
    }
    return $this->detailPage->build($sheet, $workspace, $request);
  }

  /**
   * The detail page's title: the sheet's number.
   */
  public static function title(BillingSheet $bb_track_billing_sheet): string {
    return (string) $bb_track_billing_sheet->get('number')->value;
  }

  /**
   * The route's workspace.
   */
  private function workspace(RouteMatchInterface $route_match): BbWorkspaceInterface {
    $workspace = $route_match->getParameter('bb_workspace');
    if (!$workspace instanceof BbWorkspaceInterface) {
      throw new NotFoundHttpException('No workspace in the current route.');
    }
    return $workspace;
  }

}
