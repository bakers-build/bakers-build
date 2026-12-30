// The threads of a project or ticket, read and moved through the site's own tools: the
// server decides who may do what, and a refusal carries its reason.
import { serverMessage } from '../../../lib/jsonapi-error.js';
import { siteTools } from '../../../lib/site-tools.js';
import type { RendererServices } from '../../../types.js';
import type { ListColumn, ListTable, Page } from '../../collection.js';
import { LIST_PAGE_SIZE } from '../../cycle.js';

type Services = RendererServices | undefined;

export interface ThreadRow {
  id: string;
  title: string;
  /** `new`, `waiting`, `running` or `ended`. */
  state: string;
  /** The identifier of the ticket it is about; '' without one. */
  ticket: string;
  /** `null` once its runner was deleted. */
  runnerId: string | null;
  runner: string;
  owner: string;
  created: string;
}

export interface ThreadDetail extends ThreadRow {
  /** Why its run failed; '' when it did not. */
  reason: string;
  /** What its agent starts with; '' without one. */
  context: string;
  /** The path of the worktree it left behind, and why; '' without one. */
  worktree: string;
  worktreeReason: string;
}

const text = (value: unknown, absent = '—'): string =>
  typeof value === 'string' && value !== '' ? value : absent;

const toRow = (thread: Record<string, unknown>): ThreadRow => ({
  id: text(thread.uuid, ''),
  title: text(thread.title),
  state: text(thread.state),
  ticket: text(thread.ticket, ''),
  runnerId: typeof thread.conductor === 'string' ? thread.conductor : null,
  runner: text(thread.conductor_label),
  owner: text(thread.owner),
  created: text(thread.created),
});

const THREAD_COLUMNS = [
  {
    key: 'title',
    label: 'TITLE',
    width: 0,
    grow: 1,
    min: 24,
    fields: ['title'],
    get: (r: ThreadRow) => r.title,
  },
  {
    key: 'runner',
    label: 'RUNNER',
    width: 28,
    fields: ['conductor_label'],
    get: (r: ThreadRow) => r.runner,
  },
  {
    key: 'state',
    label: 'STATE',
    width: 8,
    fields: ['state'],
    get: (r: ThreadRow) => r.state,
  },
] as const satisfies readonly ListColumn<ThreadRow>[];

export const THREAD_TABLE = {
  noun: 'thread',
  columns: THREAD_COLUMNS,
  emptyMessage: 'No threads in this project.',
} as const satisfies ListTable<ThreadRow>;

/** The ticket a list of threads is narrowed to. */
export interface ThreadTicket {
  readonly id: string;
  readonly identifier: string;
}

/** One page, newest first, of the project or of one ticket in it; the site reports no total. */
export async function listThreads(
  services: Services,
  projectId: string,
  page: number,
  ticket?: ThreadTicket,
  limit = LIST_PAGE_SIZE,
): Promise<Page<ThreadRow>> {
  const window = { offset: page * limit, limit };
  const result = await siteTools(services)('bakers_thread_list', {
    project: projectId,
    ...(ticket ? { ticket: ticket.id } : {}),
    ...window,
  });
  const rows = ((result.threads ?? []) as Record<string, unknown>[]).map(toRow);
  // An older site may ignore the ticket and answer with the whole project.
  if (ticket && rows.some((row) => row.ticket !== ticket.identifier))
    throw new Error('this site is too old to list the threads of one ticket.');
  return {
    rows,
    hasNext: typeof result.next_offset === 'number',
    page,
    total: null,
    window,
  };
}

export async function readThread(
  services: Services,
  id: string,
): Promise<ThreadDetail> {
  const thread = await siteTools(services)('bakers_thread_read', {
    thread: id,
  });
  return {
    ...toRow(thread),
    reason: text(thread.reason, ''),
    context: text(thread.context, ''),
    worktree: text(thread.worktree, ''),
    worktreeReason: text(thread.worktree_reason, ''),
  };
}

/** What a new thread is created with; labels by name, as the site takes them. */
export interface ThreadCreateValues {
  title: string;
  context: string;
  labels: readonly string[];
  worktree: boolean;
}

/** Creates and starts a thread; `startError` is why the created one did not start. */
export async function createThread(
  services: Services,
  runnerId: string,
  { title, context, labels, worktree }: ThreadCreateValues,
  ticketId?: string,
): Promise<{ id: string; startError?: string }> {
  const call = siteTools(services);
  const { uuid } = await call('bakers_thread_create', {
    conductor: runnerId,
    title,
    ...(context ? { context } : {}),
    ...(ticketId ? { ticket: ticketId } : {}),
    ...(labels.length > 0 ? { labels } : {}),
    ...(worktree ? { worktree } : {}),
  });
  const id = String(uuid);
  try {
    await call('bakers_thread_start', { thread: id });
    return { id };
  } catch (caught) {
    return { id, startError: serverMessage(caught) };
  }
}

export async function endThread(services: Services, id: string): Promise<void> {
  await siteTools(services)('bakers_thread_end', { thread: id });
}

/** The thread waits for its runner again, which then opens its conversation. */
export async function resumeThread(
  services: Services,
  id: string,
): Promise<void> {
  await siteTools(services)('bakers_thread_resume', { thread: id });
}

/** What an edit changes; a value left out stays, an empty context is removed. */
export interface ThreadChanges {
  title?: string;
  context?: string;
}

export async function updateThread(
  services: Services,
  id: string,
  changes: ThreadChanges,
): Promise<void> {
  await siteTools(services)('bakers_thread_update', { thread: id, ...changes });
}

/** Removes the thread and its runs for good. */
export async function deleteThread(
  services: Services,
  id: string,
): Promise<void> {
  await siteTools(services)('bakers_thread_delete', { thread: id });
}
