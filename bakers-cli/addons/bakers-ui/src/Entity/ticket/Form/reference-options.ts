// Form-layer adapter: user option bags come from the site's
// `bakers_reference_options`, the field's own selection handler, so the TUI
// offers exactly whom the server accepts (BAKERS-623). Never falls back to the
// instance-wide user list.

import type { Option } from '../../../Form/index.js';
import type { DropshClient } from '../../../types.js';
import { messageOf } from '../../transport.js';

export interface ReferenceOptionOutcome {
  options: Option[];
  error?: string | undefined;
}

/** The tool's input: one host (a ticket, or a project for an unsaved ticket) and a field. */
export interface ReferenceOptionArgs {
  ticket?: string | undefined;
  project?: string | undefined;
  field: string;
  query?: string | undefined;
  limit?: number | undefined;
}

/** Selected ids that are not in the bag stay visible and selected. */
export function withSelectedOptions(
  bag: Option[],
  selected: Iterable<string>,
  labels: ReadonlyMap<string, string> = new Map(),
): Option[] {
  const known = new Set(bag.map((option) => option.id));
  const extra: Option[] = [];
  for (const id of selected) {
    if (known.has(id)) continue;
    extra.push({ id, label: labels.get(id) ?? id });
  }
  return extra.length === 0 ? bag : [...bag, ...extra];
}

export async function loadReferenceOptions(
  client: DropshClient | undefined,
  args: ReferenceOptionArgs,
): Promise<ReferenceOptionOutcome> {
  try {
    if (!client?.callTool) throw new Error('No connection to the site tools.');
    const result = await client.callTool('bakers_reference_options', {
      ...args,
    });
    const rows = (result.options ?? []) as Array<{
      uuid: string;
      label: string;
    }>;
    return { options: rows.map((row) => ({ id: row.uuid, label: row.label })) };
  } catch (caught) {
    return { options: [], error: messageOf(caught) };
  }
}
