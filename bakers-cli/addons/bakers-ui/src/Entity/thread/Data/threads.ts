// The threads of a project, read and moved through the site's own tools: the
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
  /** `null` once its runner was deleted. */
  runnerId: string | null;
  runner: string;
  owner: string;
  created: string;
}

export interface ThreadDetail extends ThreadRow {
  /** Why its run failed; '' when it did not. */
  reason: string;
}

const text = (value: unknown, absent = '—'): string =>
  typeof value === 'string' && value !== '' ? value : absent;

const toRow = (thread: Record<string, unknown>): ThreadRow => ({
  id: text(thread.uuid, ''),
  title: text(thread.title),
  state: text(thread.state),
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

/** One page, newest first; the site reports no total. */
export async function listThreads(
  services: Services,
  projectId: string,
  page: number,
): Promise<Page<ThreadRow>> {
  const window = { offset: page * LIST_PAGE_SIZE, limit: LIST_PAGE_SIZE };
  const result = await siteTools(services)('bakers_thread_list', {
    project: projectId,
    ...window,
  });
  return {
    rows: ((result.threads ?? []) as Record<string, unknown>[]).map(toRow),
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
  return { ...toRow(thread), reason: text(thread.reason, '') };
}

/** Creates and starts a thread; `startError` is why the created one did not start. */
export async function createThread(
  services: Services,
  runnerId: string,
  title: string,
): Promise<{ id: string; startError?: string }> {
  const call = siteTools(services);
  const { uuid } = await call('bakers_thread_create', {
    conductor: runnerId,
    title,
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
