/**
 * `max_parallel` is the number of tickets a machine has taken on. The server
 * decides on it with every claim; the runner asks until nothing is left or the
 * server refuses, and never compares runs with it.
 */

import { claudeAgent, parseClaudeTranscript } from '@bakers-build/addon-claude';
import {
  FakeBbRemote,
  type FakeRemoteSeed,
  FakeWorkspace,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type {
  BbAgent,
  BbExecutor,
  ConductorFileConfig,
  ResolvedAgent,
  SpawnRunInput,
} from '@bakers-build/conductor/contract';
import type { ConductorLogger } from '@bakers-build/core';
import { describe, expect, it } from 'vitest';
import { DEFAULT_AGENT_PROMPT } from '../../src/config.js';
import { Conductor } from '../../src/core/conductor.js';

const CHECKOUT = '/tmp/bakers-conductor-budget-checkout';
const HOST = 'dev-box';

const fakeAgent: BbAgent = {
  id: 'claude',
  launchCommand: (p: string) =>
    p === '' ? 'claude' : `claude '${p}' --dangerously-skip-permissions`,
  getRunLog: async () => '',
  parseFootprint: (log: string) => parseClaudeTranscript(log),
};

const resolved = (a: BbAgent): ResolvedAgent[] => [{ id: a.id, agent: a }];

function silentLogger(): ConductorLogger {
  const noop = () => {};
  return { debug: noop, info: noop, warn: noop, error: noop };
}

function makeConfig(
  overrides: Partial<ConductorFileConfig> = {},
): ConductorFileConfig {
  return {
    site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
    remote: fakeRemote(),
    executor: fakeExecutor(),
    agent: [{ agent: claudeAgent() }],
    workspace: fakeWorkspace(),
    label: 'test label',
    conductor_id: 'bakers-test-conductor',
    project: 'bakers',
    states: ['todo', 'working'],
    prompt: DEFAULT_AGENT_PROMPT,
    poll_interval_ms: 5000,
    lease_seconds: 300,
    config_path: `${CHECKOUT}/project.config.js`,
    ...overrides,
  };
}

/** Records every run this executor was asked to start. */
class RecordingExecutor implements BbExecutor {
  readonly id = 'recording';
  readonly started: SpawnRunInput[] = [];

  capabilities() {
    return { persistent: false };
  }

  async startRun(input: SpawnRunInput) {
    this.started.push(input);
    return { sessionId: `s-${this.started.length}` };
  }

  async stopRun() {}
  async cleanupRun() {}
  async listRuns() {
    return [];
  }
}

async function startedConductor(
  config: ConductorFileConfig,
  remote: FakeBbRemote,
  executor: BbExecutor,
  logger: ConductorLogger = silentLogger(),
): Promise<Conductor> {
  const conductor = new Conductor({
    config,
    remote,
    executor,
    workspace: new FakeWorkspace(),
    agents: resolved(fakeAgent),
    logger,
    checkoutRoot: CHECKOUT,
  });
  await conductor.start();
  return conductor;
}

interface LogCall {
  level: 'debug' | 'info' | 'warn' | 'error';
  obj: object;
  msg?: string;
}

function spyLogger(): { log: ConductorLogger; calls: LogCall[] } {
  const calls: LogCall[] = [];
  const mk = (level: LogCall['level']) => (obj: object, msg?: string) => {
    calls.push({ level, obj, msg });
  };
  return {
    calls,
    log: {
      debug: mk('debug'),
      info: mk('info'),
      warn: mk('warn'),
      error: mk('error'),
    },
  };
}

/** Seeds `count` claimable tickets and queues one claimable run for each. */
function seedQueue(remote: FakeBbRemote, count: number): void {
  for (let i = 1; i <= count; i++) {
    remote.queue.push({
      runUuid: `r-${i}`,
      runId: i,
      ticketUuid: `t-${i}`,
      stateAtStart: 'todo',
      handler: 'code',
    });
  }
}

/** Sets the machine row's budget, as the machine form does. */
function setBudget(remote: FakeBbRemote, maxParallel: number): void {
  remote.seedMachinePlaces(HOST, { ticketsTaken: 0, maxParallel });
}

function seedTickets(count: number): FakeRemoteSeed {
  const tickets: FakeRemoteSeed['tickets'] = {};
  for (let i = 1; i <= count; i++) {
    tickets[`t-${i}`] = {
      identifier: `bakers.build-${i}`,
      title: `Ticket ${i}`,
      state: 'todo',
    };
  }
  return { tickets };
}

describe('the places of a machine', () => {
  it('two conductors on one machine never dispatch more than the host budget', async () => {
    // One machine row, one shared claim queue, budget 2 — the reported
    // scenario scaled down (there: budget 7, observed 10).
    const remote = new FakeBbRemote(seedTickets(4));
    seedQueue(remote, 4);
    setBudget(remote, 2);

    const execA = new RecordingExecutor();
    const execB = new RecordingExecutor();
    const a = await startedConductor(
      makeConfig({
        host_key: HOST,
        conductor_id: 'cw-dev-box-shop',
        project: 'shop',
      }),
      remote,
      execA,
    );
    const b = await startedConductor(
      makeConfig({
        host_key: HOST,
        conductor_id: 'cw-dev-box-bibb',
        project: 'bibb',
      }),
      remote,
      execB,
    );

    // Both restarted: each starts its tick with 0 active runs of its own.
    await a.tick();
    await b.tick();

    const dispatched = execA.started.length + execB.started.length;
    expect(dispatched).toBeLessThanOrEqual(2);
  });

  it('gives a taken ticket its next run on a full machine, and no new ticket a place', async () => {
    const seed = seedTickets(3);
    const remote = new FakeBbRemote(seed);
    seedQueue(remote, 2);
    setBudget(remote, 2);
    const executor = new RecordingExecutor();
    const a = await startedConductor(
      makeConfig({ host_key: HOST, conductor_id: 'cw-dev-box-shop' }),
      remote,
      executor,
    );
    await a.tick();
    expect(executor.started.map((r) => r.run.uuid)).toEqual(['r-1', 'r-2']);

    // Both sit in review without a run; a third ticket waits before the taken one's next run.
    for (const [runUuid, ticketUuid] of [
      ['r-3', 't-3'],
      ['r-4', 't-2'],
    ] as const)
      remote.queue.push({
        runUuid,
        runId: 9,
        ticketUuid,
        stateAtStart: 'working',
        handler: 'code',
      });
    await a.tick();
    expect(executor.started.map((r) => r.run.uuid)).toEqual([
      'r-1',
      'r-2',
      'r-4',
    ]);

    // Freezing a ticket frees its place.
    (seed.tickets?.['t-1'] as { frozen?: boolean }).frozen = true;
    await a.tick();
    expect(executor.started.at(-1)?.run.uuid).toBe('r-3');
  });

  it('claims up to the free budget in one tick when nothing is contended (AC 7)', async () => {
    // One conductor, an empty machine, budget 3, 3 queued runs: the new
    // server-side ceiling must not turn into per-claim latency or a
    // one-run-per-tick drip on an idle host.
    const remote = new FakeBbRemote(seedTickets(3));
    seedQueue(remote, 3);
    setBudget(remote, 3);
    const executor = new RecordingExecutor();

    const a = await startedConductor(
      makeConfig({
        host_key: HOST,
        conductor_id: 'cw-dev-box-solo',
        project: 'solo',
      }),
      remote,
      executor,
    );

    await a.tick();

    expect(executor.started.length).toBe(3);
  });

  it('warns with the number that fits when the tickets need more memory than the host has, once per max_parallel', async () => {
    const remote = new FakeBbRemote(seedTickets(1));
    setBudget(remote, 1000);
    const { log, calls } = spyLogger();
    const a = await startedConductor(
      makeConfig({
        host_key: HOST,
        conductor_id: 'cw-dev-box-memory',
        runtime: {
          kind: 'runtime',
          id: 'vm',
          isolates: true,
          requiredModules: [],
          ticketMemory: { bytes: 64 * 1024 ** 3, warm: false },
          createRuntime: async () => ({
            id: 'vm',
            wrap: async ({ command, env }) => ({ command, env }),
            cleanup: async () => {},
          }),
        },
      }),
      remote,
      new RecordingExecutor(),
      log,
    );
    const warnings = () =>
      calls.filter(
        (c) => c.level === 'warn' && c.msg?.startsWith('max_parallel '),
      );
    await a.tick();
    await a.tick();
    expect(warnings()).toHaveLength(1);
    expect(warnings()[0]?.msg).toMatch(/^max_parallel 1000 .* fits? this host/);
    setBudget(remote, 1001);
    await a.tick();
    expect(warnings()).toHaveLength(2);
  });

  it('follows a budget changed on the machine between two ticks', async () => {
    const remote = new FakeBbRemote(seedTickets(6));
    seedQueue(remote, 6);
    setBudget(remote, 1);
    const executor = new RecordingExecutor();
    const a = await startedConductor(
      makeConfig({
        host_key: HOST,
        conductor_id: 'cw-dev-box-live',
        project: 'live',
      }),
      remote,
      executor,
    );

    await a.tick();
    expect(executor.started.length).toBe(1);

    // A team lead raises the budget in the machine form; no restart.
    setBudget(remote, 3);
    await a.tick();
    expect(executor.started.length).toBe(3);
  });

  it('claims nothing and warns when the machine budget is unreadable', async () => {
    const remote = new FakeBbRemote(seedTickets(2));
    seedQueue(remote, 2);
    remote.machineCapacity = async () => null;
    const { log, calls } = spyLogger();
    const executor = new RecordingExecutor();
    const a = await startedConductor(
      makeConfig({
        host_key: HOST,
        conductor_id: 'cw-dev-box-blind',
        project: 'blind',
      }),
      remote,
      executor,
      log,
    );

    await a.tick();

    expect(executor.started.length).toBe(0);
    expect(
      calls.some(
        (c) =>
          c.level === 'warn' &&
          c.msg === 'machine budget unreadable; claiming nothing this tick',
      ),
    ).toBe(true);
  });
});
