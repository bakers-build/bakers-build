import { describe, expect, it, vi } from 'vitest';
import {
  createThread,
  deleteThread,
  endThread,
  listThreads,
  readThread,
  resumeThread,
  updateThread,
} from '../../../../src/Entity/thread/Data/threads.js';
import {
  contextProblem,
  titleProblem,
} from '../../../../src/Entity/thread/Form/create.js';
import type { RendererServices } from '../../../../src/types.js';

const served = {
  uuid: 't1',
  title: 'Why is the build slow?',
  state: 'running',
  project: 'p1',
  ticket: null,
  conductor: 'c1',
  conductor_label: 'cw-framework',
  owner: 'cw',
  created: '2026-12-28T10:00:00+01:00',
};
const thread = {
  id: 't1',
  title: 'Why is the build slow?',
  state: 'running',
  ticket: '',
  runnerId: 'c1',
  runner: 'cw-framework',
  owner: 'cw',
  created: '2026-12-28T10:00:00+01:00',
};

/** Services whose site answers each tool with a value, or refuses with an Error. */
function site(answers: Record<string, unknown>) {
  const callTool = vi.fn(async (name: string) => {
    const answer = answers[name];
    if (answer instanceof Error) throw answer;
    return answer as Record<string, unknown>;
  });
  return {
    callTool,
    services: { client: { callTool } } as unknown as RendererServices,
  };
}

describe('the threads of a project', () => {
  it('are read page by page', async () => {
    const { callTool, services } = site({
      bakers_thread_list: { threads: [served], next_offset: 60 },
    });
    await expect(listThreads(services, 'p1', 2)).resolves.toEqual({
      rows: [thread],
      hasNext: true,
      page: 2,
      total: null,
      window: { offset: 40, limit: 20 },
    });
    expect(callTool).toHaveBeenCalledWith('bakers_thread_list', {
      project: 'p1',
      limit: 20,
      offset: 40,
    });
  });

  it('are only those of a ticket when one is given', async () => {
    const { callTool, services } = site({
      bakers_thread_list: {
        threads: [{ ...served, ticket: 'BB-1' }],
        next_offset: null,
      },
    });
    const ticket = { id: 'k1', identifier: 'BB-1' };
    expect(
      (await listThreads(services, 'p1', 0, ticket, 3)).rows,
    ).toMatchObject([{ id: 't1', ticket: 'BB-1' }]);
    expect(callTool).toHaveBeenCalledWith('bakers_thread_list', {
      project: 'p1',
      ticket: 'k1',
      limit: 3,
      offset: 0,
    });
  });

  it.each([
    'BB-2',
    null,
  ])('are refused when the site did not narrow them to the ticket (%s)', async (ticket) => {
    const { services } = site({
      bakers_thread_list: {
        threads: [
          { ...served, ticket: 'BB-1' },
          { ...served, ticket },
        ],
        next_offset: null,
      },
    });
    await expect(
      listThreads(services, 'p1', 0, { id: 'k1', identifier: 'BB-1' }),
    ).rejects.toThrow(/too old/);
  });

  it('end with the page that names no next one', async () => {
    const { services } = site({
      bakers_thread_list: { threads: [], next_offset: null },
    });
    expect((await listThreads(services, 'p1', 0)).hasNext).toBe(false);
  });

  it('show a dash for a deleted runner', async () => {
    const { services } = site({
      bakers_thread_list: {
        threads: [{ ...served, conductor: null, conductor_label: null }],
        next_offset: null,
      },
    });
    expect((await listThreads(services, 'p1', 0)).rows[0]).toMatchObject({
      runnerId: null,
      runner: '—',
    });
  });

  it("pass on the site's refusal", async () => {
    const { services } = site({
      bakers_thread_list: new Error('no such tool'),
    });
    await expect(listThreads(services, 'p1', 0)).rejects.toThrow(
      'no such tool',
    );
  });
});

/** What the form yields when only a title was entered. */
const titleOnly = { title: 'Why?', context: '', labels: [], worktree: false };

describe('one thread', () => {
  it('is read with the reason it failed', async () => {
    const { callTool, services } = site({
      bakers_thread_read: { ...served, reason: 'its terminal is gone' },
    });
    await expect(readThread(services, 't1')).resolves.toEqual({
      ...thread,
      reason: 'its terminal is gone',
      context: '',
      worktree: '',
      worktreeReason: '',
    });
    expect(callTool).toHaveBeenCalledWith('bakers_thread_read', {
      thread: 't1',
    });
  });

  it('is read with its context and the worktree it left behind', async () => {
    const { services } = site({
      bakers_thread_read: {
        ...served,
        context: 'Goal\nState',
        worktree: '/w/t1',
        worktree_reason: 'it holds unsaved work',
      },
    });
    await expect(readThread(services, 't1')).resolves.toMatchObject({
      context: 'Goal\nState',
      worktree: '/w/t1',
      worktreeReason: 'it holds unsaved work',
    });
  });

  it('is created with the context entered', async () => {
    const { callTool, services } = site({
      bakers_thread_create: { uuid: 't1', state: 'new' },
      bakers_thread_start: { uuid: 't1', state: 'waiting' },
    });
    await createThread(services, 'c1', { ...titleOnly, context: 'Goal' });
    expect(callTool).toHaveBeenCalledWith('bakers_thread_create', {
      conductor: 'c1',
      title: 'Why?',
      context: 'Goal',
    });
  });

  it('is updated with the given values only', async () => {
    const { callTool, services } = site({ bakers_thread_update: {} });
    await updateThread(services, 't1', { context: '' });
    expect(callTool.mock.calls).toEqual([
      ['bakers_thread_update', { thread: 't1', context: '' }],
    ]);
  });

  it('is deleted', async () => {
    const { callTool, services } = site({ bakers_thread_delete: {} });
    await deleteThread(services, 't1');
    expect(callTool.mock.calls).toEqual([
      ['bakers_thread_delete', { thread: 't1' }],
    ]);
  });

  it('is created and then started', async () => {
    const { callTool, services } = site({
      bakers_thread_create: { uuid: 't1', state: 'new' },
      bakers_thread_start: { uuid: 't1', state: 'waiting' },
    });
    await expect(createThread(services, 'c1', titleOnly)).resolves.toEqual({
      id: 't1',
    });
    expect(callTool.mock.calls).toEqual([
      ['bakers_thread_create', { conductor: 'c1', title: 'Why?' }],
      ['bakers_thread_start', { thread: 't1' }],
    ]);
  });

  it('is created about a ticket', async () => {
    const { callTool, services } = site({
      bakers_thread_create: { uuid: 't1', state: 'new' },
      bakers_thread_start: { uuid: 't1', state: 'waiting' },
    });
    await createThread(services, 'c1', titleOnly, 'k1');
    expect(callTool).toHaveBeenCalledWith('bakers_thread_create', {
      conductor: 'c1',
      title: 'Why?',
      ticket: 'k1',
    });
  });

  it('is created with the chosen labels and a worktree', async () => {
    const { callTool, services } = site({
      bakers_thread_create: { uuid: 't1', state: 'new' },
      bakers_thread_start: { uuid: 't1', state: 'waiting' },
    });
    await createThread(services, 'c1', {
      title: 'Why?',
      labels: ['agent:opus-high', 'runtime:box'],
      worktree: true,
    });
    expect(callTool).toHaveBeenCalledWith('bakers_thread_create', {
      conductor: 'c1',
      title: 'Why?',
      labels: ['agent:opus-high', 'runtime:box'],
      worktree: true,
    });
  });

  it('survives a refused start, with the reason', async () => {
    const { services } = site({
      bakers_thread_create: { uuid: 't1', state: 'new' },
      bakers_thread_start: new Error('the runner is retired'),
    });
    await expect(createThread(services, 'c1', titleOnly)).resolves.toEqual({
      id: 't1',
      startError: 'the runner is retired',
    });
  });

  it('is not started when it could not be created', async () => {
    const { callTool, services } = site({
      bakers_thread_create: new Error('not your runner'),
    });
    await expect(createThread(services, 'c1', titleOnly)).rejects.toThrow(
      'not your runner',
    );
    expect(callTool).toHaveBeenCalledTimes(1);
  });

  it('is ended', async () => {
    const { callTool, services } = site({
      bakers_thread_end: { uuid: 't1', state: 'ended' },
    });
    await endThread(services, 't1');
    expect(callTool).toHaveBeenCalledWith('bakers_thread_end', {
      thread: 't1',
    });
  });

  it('is resumed', async () => {
    const { callTool, services } = site({
      bakers_thread_resume: { uuid: 't1', state: 'waiting' },
    });
    await resumeThread(services, 't1');
    expect(callTool).toHaveBeenCalledWith('bakers_thread_resume', {
      thread: 't1',
    });
  });
});

describe('a thread title', () => {
  it.each([
    ['nothing', '', false],
    ['only spaces', '   ', false],
    ['1 character', 'a', true],
    ['255 characters', 'a'.repeat(255), true],
    ['256 characters', 'a'.repeat(256), false],
    ['255 characters of two code units', '🥐'.repeat(255), true],
  ])('of %s', (_name, title, valid) => {
    expect(titleProblem(title) === undefined).toBe(valid);
  });
});

describe('a thread context', () => {
  it.each([
    ['nothing', '', true],
    ['8,000 characters of two code units', '🥐'.repeat(8000), true],
    ['8,001 characters', 'a'.repeat(8001), false],
  ])('of %s', (_name, context, valid) => {
    expect(contextProblem(context) === undefined).toBe(valid);
  });
});
