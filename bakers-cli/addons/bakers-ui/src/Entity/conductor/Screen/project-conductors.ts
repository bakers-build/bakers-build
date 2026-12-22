import type { RouteMetadata } from '../../../Routing/route.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import {
  type ConductorQuery,
  PROJECT_CONDUCTOR_TABLE,
} from '../Data/conductors.js';
import { ConductorsScreen } from './conductors.js';

/**
 * The project-scoped Conductors tab: the runner list, narrowed to one project
 * (BB-450 D13), without the project column.
 */
export class ProjectConductorsScreen extends ConductorsScreen {
  static override readonly route = {
    id: 'project.conductors',
    path: '/projects/:projectId/conductors',
    parent: 'project.overview',
    tab: {
      id: 'conductors',
      label: 'Runners',
      scope: 'project',
      weight: 50,
    },
  } satisfies RouteMetadata;
  override readonly id: string = ProjectConductorsScreen.route.id;
  override readonly frameId = 'project-conductors';
  protected override readonly table = PROJECT_CONDUCTOR_TABLE;

  protected override scope(context: ScreenContext): ConductorQuery {
    if (!context.services || !context.project)
      throw new Error('Project runners requires project context');
    return { projectId: context.project.id };
  }

  protected override async loadProjectNames(): Promise<
    ReadonlyMap<string, string>
  > {
    return new Map();
  }

  protected override title(context: ScreenContext): string {
    return `${context.project?.name ?? context.project?.slug ?? ''} · runners`;
  }
}
