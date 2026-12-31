import { ConductorEditFormScreen } from '../Entity/conductor/Screen/conductor-edit-form.js';
import { ConductorLogScreen } from '../Entity/conductor/Screen/conductor-log.js';
import { ConductorOverviewScreen } from '../Entity/conductor/Screen/conductor-overview.js';
import { ConductorRunsScreen } from '../Entity/conductor/Screen/conductor-runs.js';
import {
  ConductorsScreen,
  MachineConductorsScreen,
} from '../Entity/conductor/Screen/conductors.js';
import { MachineOverviewScreen } from '../Entity/conductor/Screen/machine-overview.js';
import { MachinesScreen } from '../Entity/conductor/Screen/machines.js';
import { ProjectConductorsScreen } from '../Entity/conductor/Screen/project-conductors.js';
import { RunnerVariantPickerScreen } from '../Entity/conductor/Screen/runner-variant-picker.js';
import { ProjectOverviewScreen } from '../Entity/project/Screen/project-overview.js';
import { ProjectPickerScreen } from '../Entity/project/Screen/project-picker.js';
import { ProjectsScreen } from '../Entity/project/Screen/projects-screen.js';
import { RunDetailScreen } from '../Entity/run/Screen/run-detail.js';
import { RunsScreen } from '../Entity/run/Screen/runs.js';
import { WorkspaceMemberRunsScreen } from '../Entity/run/Screen/user-runs.js';
import { ThreadCreateScreen } from '../Entity/thread/Screen/thread-create.js';
import { ThreadDetailScreen } from '../Entity/thread/Screen/thread-detail.js';
import { ThreadEditScreen } from '../Entity/thread/Screen/thread-edit.js';
import { ThreadsScreen } from '../Entity/thread/Screen/threads.js';
import { ConductorTicketsScreen } from '../Entity/ticket/Screen/conductor-tickets.js';
import { EditAssignmentFormScreen } from '../Entity/ticket/Screen/edit-assignment-form.js';
import { MyWorkScreen } from '../Entity/ticket/Screen/my-work.js';
import { MyWorkParentFilterScreen } from '../Entity/ticket/Screen/my-work-parent-filter-form.js';
import { ParentFilterScreen } from '../Entity/ticket/Screen/parent-filter-form.js';
import { ProjectFilterScreen } from '../Entity/ticket/Screen/project-filter-form.js';
import {
  AddonActionFormScreen,
  TicketAddonsScreen,
} from '../Entity/ticket/Screen/ticket-addons.js';
import { TicketDetailScreen } from '../Entity/ticket/Screen/ticket-detail.js';
import { TicketRunsScreen } from '../Entity/ticket/Screen/ticket-runs.js';
import { TicketTestingScreen } from '../Entity/ticket/Screen/ticket-testing.js';
import { TicketThreadsScreen } from '../Entity/ticket/Screen/ticket-threads.js';
import { TicketsScreen } from '../Entity/ticket/Screen/tickets.js';
import { WorkspaceMemberTicketsScreen } from '../Entity/ticket/Screen/user-tickets.js';
import { WhoFilterScreen } from '../Entity/ticket/Screen/who-filter-form.js';
import { WorkspaceMemberOverviewScreen } from '../Entity/user/Screen/member-overview.js';
import { UsersScreen } from '../Entity/user/Screen/users.js';
import { WorkspacePickerScreen } from '../Entity/workspace/Screen/workspace-picker.js';
import { ConfirmDialogScreen } from '../Screen/confirm-dialog.js';
import type { ResolvedRoute } from '../types.js';
import { defineRoutes } from './registry.js';
import type { RouteLocation, ScreenClass } from './route.js';

export const bootLocationFor = (route?: ResolvedRoute): RouteLocation => {
  if (!route) return { routeId: 'my.work', params: {} };
  if (route.screen === 'project')
    return {
      routeId: 'project.overview',
      params: {
        projectId: route.projectId,
        projectName: route.projectName,
        projectSlug: route.projectName,
      },
    };
  if (route.screen === 'project-picker')
    return {
      routeId: 'project.picker',
      params: {},
      state: { candidates: route.candidates, repo: route.repo },
    };
  return {
    routeId:
      route.runId || (route.view === 'full' && route.tab === 'runs')
        ? 'ticket.runs'
        : 'ticket.detail',
    params: {
      ticketId: route.ticketId,
      view: route.view,
      ...(route.tab ? { tab: route.tab } : {}),
      ...(route.runId ? { runId: route.runId } : {}),
    },
  };
};

const BUILT_IN: readonly ScreenClass[] = [
  MyWorkScreen,
  MachinesScreen,
  MachineOverviewScreen,
  MachineConductorsScreen,
  ConductorsScreen,
  ConductorOverviewScreen,
  ConductorEditFormScreen,
  ConductorRunsScreen,
  ConductorTicketsScreen,
  ConductorLogScreen,
  RunnerVariantPickerScreen,
  EditAssignmentFormScreen,
  ParentFilterScreen,
  MyWorkParentFilterScreen,
  ProjectFilterScreen,
  ProjectsScreen,
  ProjectOverviewScreen,
  ProjectPickerScreen,
  WorkspacePickerScreen,
  TicketsScreen,
  WhoFilterScreen,
  RunsScreen,
  ProjectConductorsScreen,
  TicketDetailScreen,
  TicketTestingScreen,
  TicketRunsScreen,
  TicketThreadsScreen,
  TicketAddonsScreen,
  AddonActionFormScreen,
  ThreadsScreen,
  ThreadCreateScreen,
  ThreadDetailScreen,
  ThreadEditScreen,
  RunDetailScreen,
  ConfirmDialogScreen,
];

export function buildRoutes(
  contributed: readonly ScreenClass[] = [],
  isWorkspaceAdmin = false,
) {
  const builtIn = isWorkspaceAdmin
    ? [
        ...BUILT_IN,
        UsersScreen,
        WorkspaceMemberOverviewScreen,
        WorkspaceMemberTicketsScreen,
        WorkspaceMemberRunsScreen,
      ]
    : BUILT_IN;
  return defineRoutes([...builtIn, ...contributed], 'my.work');
}

/**
 * BB-472 — the workspace-picker's route id, exported so the kernel's global
 * `W` binding can navigate to it without hardcoding an entity-screen route id
 * literal (`tests/Kernel/ownership.test.ts` forbids that).
 */
export const WORKSPACE_PICKER_ROUTE_ID = WorkspacePickerScreen.route.id;
