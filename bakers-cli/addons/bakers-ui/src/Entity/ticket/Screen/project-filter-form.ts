// BB-540 — the project-filter picker as a one-field modal screen over the
// BB-236 kernel, mirroring the BB-299 `WhoFilterScreen`. The kernel's
// `autocomplete` kind and the `Widget/option-source.ts` driver supply the
// mechanics: type to filter, debounced server re-query, ←/→ to browse, Enter
// to pick, Esc to cancel.
//
// The picker's ONLY project read is `loadProjectCandidates`, composed as
// `projectOptionSource`. The two-character gate lives inside that source's
// `load()` (AC-3), so the prime at open issues NO query — the picker opens
// empty rather than pre-browsable.
//
// Unlike the parent picker, this screen requires NO project context: the
// candidate read is not project-scoped, so services are the only requirement.
// That is what makes this single screen serve both `project.tickets` (no
// route entry here — that one already has no My work analogue, and the
// project list is route-scoped anyway) and `my.work` (the entry the My work
// screen's bar dispatches to via `r`).

import { actionItem } from '../../../Component/footer-actions/index.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import type { ModalChrome } from '../../../Screen/modal-screen.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import type { OptionSources } from '../../../Widget/option-source.js';
import {
  PROJECT_FILTER_FORM,
  type ProjectFilterOptions,
  type ProjectFilterPayload,
  type ProjectFilterValues,
} from '../Form/project-filter.js';
import { projectOptionSource } from '../Form/project-source.js';
import { FilterFormScreen } from './filter-form.js';

export class ProjectFilterScreen extends FilterFormScreen<
  ProjectFilterValues,
  ProjectFilterOptions,
  ProjectFilterPayload
> {
  static readonly route = {
    id: 'my.work.project-filter',
    path: '/work/project',
    parent: 'my.work',
    presentation: 'modal',
  } satisfies RouteMetadata;
  readonly id = ProjectFilterScreen.route.id;
  protected readonly spec = PROJECT_FILTER_FORM;
  protected readonly bag = 'projects';
  protected readonly bagLabel = 'Project';

  protected optionSources(context: ScreenContext): OptionSources {
    if (!context.services)
      throw new Error('Project filter requires services context');
    return { project: projectOptionSource(context.services.client) };
  }

  protected result(project: ProjectFilterPayload): unknown {
    return { type: 'project-filter-set', project };
  }

  protected renderLoading(): string[] {
    return ['Loading projects…'];
  }

  protected modalChrome(_context: ScreenContext): ModalChrome {
    return {
      title: '⚡ Filter by project',
    };
  }

  protected override actions() {
    return [
      actionItem('project-field', '↑↓', 'field'),
      actionItem('project-suggest', '←→', 'suggestion'),
      actionItem('project-pick', 'Enter', 'pick'),
      actionItem('project-clear', 'Del', 'clear'),
      actionItem('project-esc', 'Esc', 'cancel'),
    ];
  }
}
