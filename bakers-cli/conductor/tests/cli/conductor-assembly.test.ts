import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  FakeBbRemote,
  FakeExecutor,
  type FakeRemoteSeed,
  FakeWorkspace,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type {
  ConductorFileConfig,
  HookListenerContext,
  SpawnRunInput,
} from '@bakers-build/conductor/contract';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { buildConductorProgram } from '../../src/commands/conductor.js';

vi.mock('dropsh', async (orig) => {
  const actual = await orig<typeof import('dropsh')>();
  return { ...actual, authStatus: vi.fn(async () => ({ loggedIn: true })) };
});

let home: string;
beforeEach(() => {
  home = mkdtempSync(join(tmpdir(), 'bakers-assembly-'));
  vi.stubEnv('BAKERS_HOME', join(home, '.bakers'));
  vi.stubEnv('BAKERS_CONDUCTOR_LOG', 'silent');
  mkdirSync(join(home, '.bakers'));
  writeFileSync(
    join(home, '.bakers', 'machine.config.js'),
    "export default { machine_id: 'assembly', label: 'assembly', tunnel: true };\n",
  );
  mkdirSync(join(home, '.bakers', 'envs', 'project'), { recursive: true });
  writeFileSync(
    join(home, '.bakers', 'envs', 'project', '.bakers-bakers.env'),
    'PROBE=value\n',
    { mode: 0o600 },
  );
});
afterEach(() => {
  vi.unstubAllEnvs();
  rmSync(home, { recursive: true, force: true });
});

/** Runs one `runner` command on the fakes that only the config names. */
async function runner(command: 'once' | 'clean', seed: FakeRemoteSeed) {
  const remote = new FakeBbRemote(seed);
  const started: SpawnRunInput[] = [];
  const closed: string[] = [];
  const removed: string[] = [];
  const ended: HookListenerContext[] = [];
  const executor = Object.assign(new FakeExecutor({ outcome: 'exited' }), {
    capabilities: () => ({ persistent: true }),
    startRun: async (input: SpawnRunInput) => {
      started.push(input);
      return { sessionRef: input.ticket.branchName };
    },
    closeWorkspace: async (branch: string) => {
      closed.push(branch);
      return true;
    },
  });
  const workspace = Object.assign(new FakeWorkspace(), {
    remove: async (branch: string) => {
      removed.push(branch);
      return 'removed' as const;
    },
  });
  const agent = {
    id: 'claude',
    launchCommand: (prompt: string) => `claude '${prompt}'`,
    getRunLog: async () => '',
    parseFootprint: () => ({}),
  };
  const config = {
    site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
    remote: { ...fakeRemote(), createRemote: async () => remote },
    executor: { ...fakeExecutor(), createExecutor: async () => executor },
    workspace: { ...fakeWorkspace(), createWorkspace: async () => workspace },
    agents: [
      {
        agent: { kind: 'agent', id: 'claude', createAgent: async () => agent },
      },
    ],
    label: 'assembly test',
    project: 'bakers',
    states: ['working'],
    prompt: 'work on {identifier}',
    lease_seconds: 300,
    conductor_id: 'assembly-test',
    hookListeners: [
      {
        id: 'recorder',
        after_done: (ctx: HookListenerContext) => {
          ended.push(ctx);
        },
      },
    ],
    host_key: 'assembly',
    config_path: join(home, 'project.config.js'),
  } as unknown as ConductorFileConfig;
  await buildConductorProgram({ config }).parseAsync(['runner', command], {
    from: 'user',
  });
  return { remote, started, closed, removed, ended };
}

const ticket = { title: 'A ticket', state: 'working' };

it("runner once starts the claimed run with this machine's settings and records frozen tickets", async () => {
  const { remote, started } = await runner('once', {
    runs: [{ runUuid: 'r-1', ticketUuid: 't-1', stateAtStart: 'working' }],
    tickets: {
      't-1': { ...ticket, identifier: 'BB-1' },
      't-2': { ...ticket, identifier: 'BB-2', frozen: true },
    },
  });
  expect(remote.calls.markFailed).toEqual([]);
  expect(remote.calls.markRunning.map((c) => c.runUuid)).toEqual(['r-1']);
  expect(started).toHaveLength(1);
  expect(started[0]).toMatchObject({
    ticket: { identifier: 'BB-1' },
    workspacePath: '/fake/BB-1',
    command: expect.stringContaining('work on BB-1'),
    env: { BAKERS_TUNNEL: '1', PROBE: 'value' },
  });
  expect(
    JSON.parse(readFileSync(join(home, 'project.config.frozen.json'), 'utf8')),
  ).toEqual({
    't-2': {
      identifier: 'BB-2',
      worktreePath: '',
      stopped: true,
      unfrozen: false,
    },
  });
});

it("runner clean tears a closed ticket down with this machine's settings and starts nothing", async () => {
  const worktreePath = join(home, 'worktree');
  mkdirSync(worktreePath);
  const holds = join(home, 'project.config.holds.json');
  writeFileSync(holds, JSON.stringify({ 't-1': 'held', 't-2': 'held' }));
  const { remote, started, closed, removed, ended } = await runner('clean', {
    runs: [
      {
        runUuid: 'r-1',
        ticketUuid: 't-1',
        stateAtStart: 'working',
        worktreePath,
      },
    ],
    tickets: {
      't-1': {
        ...ticket,
        identifier: 'BB-1',
        state: 'done',
        closed: true,
      },
    },
  });
  expect(ended).toHaveLength(1);
  expect(ended[0]).toMatchObject({
    worktreePath,
    ticket: { identifier: 'BB-1' },
    env: { BAKERS_TUNNEL: '1' },
  });
  expect(removed).toEqual(['bakers/bb-1']);
  expect(closed).toEqual(['bakers/bb-1']);
  expect(remote.calls.markCleanedUp).toEqual(['t-1']);
  expect(JSON.parse(readFileSync(holds, 'utf8'))).toEqual({ 't-2': 'held' });
  expect(started).toEqual([]);
  expect(existsSync(join(home, 'project.config.frozen.json'))).toBe(false);
});
