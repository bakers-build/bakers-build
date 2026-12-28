import { isRecord } from './pane-layout.js';

/**
 * The rows of a terminal client's list, each with these text fields. Throws on
 * anything else, so an answer nobody can read never means "no terminal".
 */
export function requireRows(
  list: unknown,
  ...fields: string[]
): Record<string, unknown>[] {
  if (
    !Array.isArray(list) ||
    !list.every(
      (row) => isRecord(row) && fields.every((f) => typeof row[f] === 'string'),
    )
  )
    throw new Error('the terminal client returned an unreadable list');
  return list;
}
