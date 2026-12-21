// BB-299 D5/D6 — the WHO OPTION SOURCE: the user candidate read plus the
// two-character threshold, in the one place every load funnels through. The
// threshold is THIS field's policy, exactly as `debounceMs` is (answered
// question 4) — not an `OptionSource.minQueryLength` the kernel would have to
// learn, and never a caller skipping the call.

import type { DropshClient } from '../../../types.js';
import type { OptionSource } from '../../../Widget/index.js';
import { UNASSIGNED_WHO_ID } from '../Data/query.js';
import { loadReferenceOptions } from './reference-options.js';

/**
 * The minimum fragment the Who picker queries with (D6). Below this, `load`
 * returns no users WITHOUT touching the client — and that includes the
 * `prime('')` at open, so opening the picker issues no query at all. The
 * accepted consequence: the owner picker opens empty rather than
 * pre-browsable — that IS AC-5 — and the assignee picker opens with only the
 * Unassigned row.
 */
export const WHO_MIN_QUERY_LENGTH = 2;

/** How long the Who picker waits before re-querying (the parent picker's 150). */
const WHO_QUERY_DEBOUNCE_MS = 150;

/** The row for tickets without an assignee; the kernel filters it by label. */
const UNASSIGNED_OPTION = { id: UNASSIGNED_WHO_ID, label: 'Unassigned' };

/**
 * The `who` option source: the read, the label and the error, together.
 *
 * Candidates are the assignee handler's on an unsaved ticket of `projectId`
 * (BAKERS-623): users who may be assigned in that project's workspace, for
 * both the assignee and the owner picker. The read never sees the filter it
 * feeds (the parent filter's F7, applied).
 *
 * With `unassigned` the Unassigned row leads every load.
 */
export function whoOptionSource(
  client: DropshClient | undefined,
  projectId: string | undefined,
  { unassigned = false }: { unassigned?: boolean } = {},
): OptionSource {
  const lead = unassigned ? [UNASSIGNED_OPTION] : [];
  return {
    bag: 'who',
    debounceMs: WHO_QUERY_DEBOUNCE_MS,
    async load(query: string) {
      if (query.length < WHO_MIN_QUERY_LENGTH) return { options: lead };
      if (!projectId) return { options: lead, error: 'No project in scope.' };
      const outcome = await loadReferenceOptions(client, {
        project: projectId,
        field: 'assignee_user_id',
        query,
      });
      return { options: [...lead, ...outcome.options], error: outcome.error };
    },
  };
}
