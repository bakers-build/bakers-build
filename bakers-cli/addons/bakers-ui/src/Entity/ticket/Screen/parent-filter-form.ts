// BB-284 D4 — the parent-filter picker as a one-field modal screen over the
// BB-236 kernel. The kernel's `autocomplete` kind and the
// `Widget/option-source.ts` driver supply the mechanics: type to filter,
// debounced server re-query, ←/→ to browse, Enter to pick, Esc to cancel.
//
// AC-4: the picker's ONLY ticket read is `loadParentCandidates`, composed as
// `parentOptionSource` (D5) — the same source the edit form's Parent field
// loads through, never a second lookup. The source builds its query with
// `parent: null` criteria (F7), so an active parent filter can never narrow
// the picker to that parent's own children.

import { actionItem } from '../../../Component/footer-actions/index.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import type { ModalChrome } from '../../../Screen/modal-screen.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import type { OptionSources } from '../../../Widget/option-source.js';
import {
  PARENT_FILTER_FORM,
  type ParentFilterOptions,
  type ParentFilterPayload,
  type ParentFilterValues,
} from '../Form/parent-filter.js';
import { parentOptionSource } from '../Form/parent-source.js';
import { FilterFormScreen } from './filter-form.js';

export class ParentFilterScreen extends FilterFormScreen<
  ParentFilterValues,
  ParentFilterOptions,
  ParentFilterPayload
> {
  static readonly route = {
    id: 'project.tickets.parent-filter',
    path: '/projects/:projectId/tickets/parent',
    parent: 'project.tickets',
    presentation: 'modal',
  } satisfies RouteMetadata;
  readonly id: string = ParentFilterScreen.route.id;
  protected readonly spec = PARENT_FILTER_FORM;
  protected readonly bag = 'parents';
  protected readonly bagLabel = 'Parent';

  protected optionSources(context: ScreenContext): OptionSources {
    // The route only exists under a project's ticket list, so both are
    // required — there is no meaningful parent picker without a project.
    if (!context.services || !context.project)
      throw new Error('Parent filter requires services and project context');
    return {
      // 'identifier': this picker filters a list the operator scans by
      // identifier — title matching is deliberately off here (PM steer),
      // while the edit form keeps the default identifier+title search.
      parent: parentOptionSource(
        context.services.client,
        context.project.id,
        'identifier',
      ),
    };
  }

  protected result(parent: ParentFilterPayload): unknown {
    return { type: 'parent-filter-set', parent };
  }

  /** Backspace clears only an empty query (BB-300 D2); ↑/↓ browse suggestions (D3). */
  protected override keyContext(query: string | undefined) {
    return { query, fieldCount: this.spec.fields.length };
  }

  protected renderLoading(): string[] {
    return ['Loading parents…'];
  }

  protected modalChrome(context: ScreenContext): ModalChrome {
    return {
      title: '⚡ Filter by parent',
      meta: context.project?.name ?? context.project?.slug ?? '',
    };
  }

  protected override actions() {
    return [
      actionItem('parent-suggest', '↑↓/←→', 'suggestion'),
      actionItem('parent-pick', 'Enter', 'pick'),
      actionItem('parent-clear', 'Del', 'clear'),
      actionItem('parent-esc', 'Esc', 'cancel'),
    ];
  }
}
