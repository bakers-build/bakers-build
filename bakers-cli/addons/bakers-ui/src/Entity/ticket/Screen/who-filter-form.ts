// BB-299 D5 — the who-filter picker as a one-field modal screen over the
// BB-236 kernel, mirroring the BB-284 `ParentFilterScreen`. The kernel's
// `autocomplete` kind and the `Widget/option-source.ts` driver supply the
// mechanics: type to filter, debounced server re-query, ←/→ to browse, Enter
// to pick, Esc to cancel.
//
// The picker's ONLY user read is the site's assignee handler for the listed
// project, composed as `whoOptionSource` (D5, BAKERS-623). The two-character gate lives inside that source's
// `load()` (D6), so the prime at open issues NO query — the picker opens
// with no users rather than pre-browsable (AC-5); the assignee picker shows
// only its Unassigned row.

import { actionItem } from '../../../Component/footer-actions/index.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import type { ModalChrome } from '../../../Screen/modal-screen.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import type { OptionSources } from '../../../Widget/option-source.js';
import {
  WHO_FILTER_FORM,
  type WhoFilterOptions,
  type WhoFilterPayload,
  type WhoFilterTarget,
  type WhoFilterValues,
} from '../Form/who-filter.js';
import { whoOptionSource } from '../Form/who-source.js';
import { FilterFormScreen } from './filter-form.js';

export class WhoFilterScreen extends FilterFormScreen<
  WhoFilterValues,
  WhoFilterOptions,
  WhoFilterPayload
> {
  static readonly route = {
    id: 'project.tickets.who-filter',
    path: '/projects/:projectId/tickets/who',
    parent: 'project.tickets',
    presentation: 'modal',
  } satisfies RouteMetadata;
  readonly id = WhoFilterScreen.route.id;
  protected readonly spec = WHO_FILTER_FORM;
  protected readonly bag = 'who';
  protected readonly bagLabel = 'Who';

  /**
   * BB-416 — which criterion this open sets, read from the route params so
   * the SAME screen serves both. Anything but `'owner'` means `'assignee'`.
   */
  private target(): WhoFilterTarget {
    return this.context?.params?.filterTarget === 'owner'
      ? 'owner'
      : 'assignee';
  }

  protected optionSources(context: ScreenContext): OptionSources {
    if (!context.services)
      throw new Error('Who filter requires services context');
    return {
      // Every ticket has an owner, so only the assignee picker offers Unassigned.
      who: whoOptionSource(
        context.services.writeClient ?? context.services.client,
        context.project?.id,
        { unassigned: this.target() === 'assignee' },
      ),
    };
  }

  protected result(who: WhoFilterPayload): unknown {
    return this.target() === 'owner'
      ? { type: 'owner-filter-set', who }
      : { type: 'who-filter-set', who };
  }

  protected renderLoading(): string[] {
    return ['Loading users…'];
  }

  protected modalChrome(context: ScreenContext): ModalChrome {
    return {
      title:
        this.target() === 'owner' ? '⚡ Filter by owner' : '⚡ Filter by who',
      meta: context.project?.name ?? context.project?.slug ?? '',
    };
  }

  protected override actions() {
    return [
      actionItem('who-field', '↑↓', 'field'),
      actionItem('who-suggest', '←→', 'suggestion'),
      actionItem('who-pick', 'Enter', 'pick'),
      actionItem('who-esc', 'Esc', 'cancel'),
    ];
  }
}
