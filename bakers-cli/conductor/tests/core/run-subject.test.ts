import { mkdirSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  FakeBbRemote,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type {
  BbAgent,
  BbExecutor,
  BbRemote,
  ClaimedRunBase,
  ConductorFileConfig,
  EnsuredWorkspace,
  ResolvedAgent,
  SpawnRunInputBase,
} from '@bakers-build/conductor/contract';
import { emptyAgentFootprint } from '@bakers-build/conductor/contract';
import type { ConductorLogger } from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { Conductor } from '../../src/core/conductor.js';
import { RunSubject } from '../../src/core/run-subject.js';

let root: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bakers-run-subject-'));
});
afterEach(() => {
  rmSync(root, { recursive: true, force: true });
});

const agent: ResolvedAgent = {
  id: 'claude',
  permissions: 'sandbox',
  agent: {
    id: 'claude',
    launchCommand: (prompt: string) => `claude '${prompt}'`,
    parseFootprint: () => emptyAgentFootprint(),
  } as unknown as BbAgent,
};

/** Something to work on that has no ticket, branch or lifecycle hook. */
class Question extends RunSubject {
  constructor(
    run: ClaimedRunBase,
    readonly executor: BbExecutor,
    readonly runs: BbRemote,
  ) {
    super(run);
  }
  readonly kind = 'question';
  readonly key = 'q-1';
  readonly label = 'Q1';
  readonly sessionKey = 'question-1';
  async load(): Promise<void> {}
  chooseAgent() {
    return { agent, reason: 'project' as const };
  }
  chooseRuntime() {
    return { alias: 'system', reason: 'fallback' as const };
  }
  async env() {
    return { QUESTION: 'why' };
  }
  async ensureWorkspace(): Promise<EnsuredWorkspace> {
    const path = join(root, 'workspace');
    mkdirSync(path);
    return { path, instructions: null, created: true };
  }
  prompt() {
    return 'Answer it.';
  }
}

function setup(startRun: (input: SpawnRunInputBase) => Promise<void>) {
  const remote = new FakeBbRemote();
  const getTicket = vi.spyOn(remote, 'getTicket');
  const stopped: string[] = [];
  const executor: BbExecutor = {
    id: 'recording',
    capabilities: () => ({ persistent: false }),
    async startRun(input: SpawnRunInputBase) {
      await startRun(input);
      return { sessionRef: 'session' };
    },
    async stopRun() {},
    async cleanupRun(key) {
      stopped.push(key);
    },
  };
  const hooks: string[] = [];
  const quiet = () => {};
  const logger: ConductorLogger = {
    debug: quiet,
    info: quiet,
    warn: quiet,
    error: quiet,
  };
  const conductor = new Conductor({
    config: {
      site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
      remote: fakeRemote(),
      executor: fakeExecutor(),
      workspace: fakeWorkspace(),
      label: 'test',
      conductor_id: 'test-conductor',
      project: 'bakers',
      states: [],
      prompt: 'Ticket prompt.',
      host_key: 'test-host',
      poll_interval_ms: 5000,
      lease_seconds: 300,
      config_path: join(root, 'conductor.config.js'),
      marketplaces: [],
    } as unknown as ConductorFileConfig,
    remote,
    executor,
    workspace: {
      ensure: () => Promise.reject(new Error('the ticket workspace')),
      remove: async () => 'removed',
    },
    agents: [agent],
    logger,
    checkoutRoot: root,
    envRoot: root,
    runHook: async (hook) => {
      hooks.push(hook);
      return { hook, ran: true, ok: true };
    },
  });
  const subject = new Question(
    { runUuid: 'r-uuid', runId: 7, stateAtStart: 'open', handler: 'code' },
    executor,
    remote,
  );
  return { conductor, remote, getTicket, stopped, hooks, subject };
}

describe('dispatch of a subject that is not a ticket', () => {
  it('starts the agent without any ticket call', async () => {
    const started: SpawnRunInputBase[] = [];
    const s = setup(async (input) => {
      started.push(input);
    });

    await s.conductor.dispatchOrFail(s.subject);

    expect(s.remote.calls.markFailed).toEqual([]);
    expect(started).toHaveLength(1);
    expect(started[0]).toMatchObject({
      run: { uuid: 'r-uuid', id: 7, handler: 'code' },
      workspacePath: join(root, 'workspace'),
      env: { QUESTION: 'why' },
    });
    expect(started[0]?.command).toContain('Answer it.');
    expect(started[0]).not.toHaveProperty('ticket');
    expect(s.remote.calls.markRunning).toMatchObject([
      {
        runUuid: 'r-uuid',
        attrs: { worktree_path: join(root, 'workspace'), agent: 'claude' },
      },
    ]);
    expect(s.stopped).toEqual(['question-1']);
    expect(s.getTicket).not.toHaveBeenCalled();
    expect(s.hooks).toEqual([]);
  });

  it('records executor and runtime in one write before the agent starts', async () => {
    const order: string[] = [];
    const s = setup(async () => {
      order.push('start');
    });
    const save = vi
      .spyOn(s.remote, 'savePlugins')
      .mockImplementation(async () => {
        order.push('save');
      });

    await s.conductor.dispatchOrFail(s.subject);

    expect(save.mock.calls).toEqual([
      ['r-uuid', { executor: 'fake', runtime: 'host' }],
    ]);
    expect(order).toEqual(['save', 'start']);
  });

  it('starts the agent although the server refuses executor and runtime', async () => {
    const started: SpawnRunInputBase[] = [];
    const s = setup(async (input) => {
      started.push(input);
    });
    vi.spyOn(s.remote, 'savePlugins').mockRejectedValue(new Error('422'));

    await s.conductor.dispatchOrFail(s.subject);

    expect(started).toHaveLength(1);
    expect(s.remote.calls.markFailed).toEqual([]);
  });

  it('records neither when no runtime could be chosen', async () => {
    const s = setup(async () => {});
    const save = vi.spyOn(s.remote, 'savePlugins');
    s.subject.chooseRuntime = () => {
      throw new Error('no such runtime');
    };

    await s.conductor.dispatchOrFail(s.subject);

    expect(save).not.toHaveBeenCalled();
    expect(s.remote.calls.markFailed).toHaveLength(1);
  });

  it('marks the run failed when the start fails', async () => {
    const s = setup(async () => {
      throw new Error('no terminal');
    });

    await s.conductor.dispatchOrFail(s.subject);

    expect(s.remote.calls.markRunning).toEqual([]);
    expect(s.remote.calls.markFailed).toEqual([
      { runUuid: 'r-uuid', errorLog: 'Error: no terminal' },
    ]);
    expect(s.getTicket).not.toHaveBeenCalled();
    expect(s.hooks).toEqual([]);
  });
});
