import { mkdirSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { parseClaudeTranscript } from '@bakers-build/addon-claude';
import {
  FakeBbRemote,
  FakeExecutor,
  FakeWorkspace,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type {
  BbAgent,
  ConductorFileConfig,
  RuntimePlugin,
  SandboxPreflight,
} from '@bakers-build/conductor/contract';
import type { ConductorLogger } from '@bakers-build/core';
import { afterEach, describe, expect, it } from 'vitest';
import { DEFAULT_AGENT_PROMPT } from '../../src/config.js';
import { Conductor } from '../../src/core/conductor.js';

const roots: string[] = [];
afterEach(() => {
  for (const root of roots.splice(0))
    rmSync(root, { recursive: true, force: true });
});

const MISSING: SandboxPreflight = {
  ok: false,
  cause: 'socat not found',
  fix: 'install it with sudo apt-get install -y socat',
};

/** An agent whose preflight answers from `results`, one per call, the last repeating. */
function agentWith(results: SandboxPreflight[]) {
  let calls = 0;
  const agent: BbAgent = {
    id: 'claude',
    launchCommand: () => 'claude',
    prepareRun: () => ({ env: {}, readPaths: [], writePaths: [] }),
    getRunLog: async () => '',
    parseFootprint: parseClaudeTranscript,
    sandboxPreflight: async () =>
      results[Math.min(calls++, results.length - 1)] as SandboxPreflight,
  };
  return agent;
}

function setup(
  agent: BbAgent,
  runtime?: RuntimePlugin,
  executorPreflight?: () => Promise<SandboxPreflight>,
) {
  const root = mkdtempSync(join(tmpdir(), 'bakers-preflight-test-'));
  roots.push(root);
  const worktree = join(root, 'worktree');
  mkdirSync(join(worktree, '.bakers'), { recursive: true });
  const logs: { level: string; msg?: string }[] = [];
  const mk = (level: string) => (_obj: object, msg?: string) => {
    logs.push({ level, msg });
  };
  const log: ConductorLogger = {
    debug: mk('debug'),
    info: mk('info'),
    warn: mk('warn'),
    error: mk('error'),
  };
  const remote = new FakeBbRemote({
    tickets: { 't-1': { identifier: 'BB-1', title: 'One', state: 'todo' } },
  });
  remote.queue.push({
    runUuid: 'r-1',
    runId: 1,
    ticketUuid: 't-1',
    stateAtStart: 'todo',
    handler: 'code',
  });
  const workspace = new FakeWorkspace();
  let ensured = 0;
  const ensure = workspace.ensure.bind(workspace);
  workspace.ensure = async (...args) => {
    ensured += 1;
    return {
      ...(await ensure(...args)),
      path: worktree,
      // An isolating runtime dispatches only into a run clone.
      ...(runtime?.isolates
        ? {
            clone: {
              gitDir: join(root, 'run.git'),
              workspace: worktree,
              parentGitDir: join(root, 'parent.git'),
              branch: 'bb-1',
              expected: '',
              shared: false,
            },
          }
        : {}),
    };
  };
  const executor = new FakeExecutor({ outcome: 'exited' });
  const config: ConductorFileConfig = {
    site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
    remote: fakeRemote(),
    executor: executorPreflight
      ? { ...fakeExecutor(), preflight: executorPreflight }
      : fakeExecutor(),
    agent: [],
    runtime,
    workspace: fakeWorkspace(),
    label: 'test',
    conductor_id: 'bakers-test-conductor',
    project: 'bakers',
    states: ['todo'],
    prompt: DEFAULT_AGENT_PROMPT,
    host_key: 'test-box',
    poll_interval_ms: 5000,
    lease_seconds: 300,
    config_path: join(root, 'project.config.js'),
  };
  const conductor = new Conductor({
    config,
    remote,
    executor,
    workspace,
    agents: [{ id: 'claude', agent }],
    logger: log,
    checkoutRoot: root,
  });
  return { conductor, remote, logs, ensured: () => ensured };
}

const SANDBOX_LINE =
  'sandbox unavailable: claude: socat not found — install it with sudo apt-get install -y socat (see https://bakers.build/docs/advanced/run-security#sandbox-prerequisites)';

describe('sandbox preflight gate', () => {
  it('warns that runtime prerequisites are unchecked without withholding claims', async () => {
    const { conductor, remote, logs } = setup(agentWith([{ ok: true }]), {
      kind: 'runtime',
      id: 'bwrap',
      isolates: true,
      requiredModules: [],
      createRuntime: async () => ({
        id: 'bwrap',
        wrap: async ({ command, env }) => ({ command, env }),
        cleanup: async () => {},
      }),
    });
    await conductor.start();
    expect(logs).toContainEqual({
      level: 'warn',
      msg: expect.stringMatching(/host only.*bwrap.*not checked/),
    });
    await conductor.tick();
    expect(remote.calls.markRunning[0]).toMatchObject({ runUuid: 'r-1' });
  });

  it('start logs the unavailable sandbox at error', async () => {
    const { conductor, logs } = setup(agentWith([MISSING]));
    await conductor.start();
    expect(logs).toContainEqual({ level: 'error', msg: SANDBOX_LINE });
  });

  it('a tick withholds claims while the sandbox cannot start, then claims after the fix', async () => {
    const { conductor, remote, logs } = setup(
      agentWith([MISSING, MISSING, { ok: true }]),
    );
    await conductor.start();
    await remote.setConductorStatus(conductor.id, 'offline');
    await conductor.tick();
    expect(await remote.getConductorStatus(conductor.id)).toBe('online'); // heartbeat still sent
    expect(remote.queue).toHaveLength(1);
    expect(remote.calls.markRunning).toEqual([]);
    expect(remote.calls.markFailed).toEqual([]);
    expect(logs).toContainEqual({
      level: 'warn',
      msg: `claims withheld: ${SANDBOX_LINE}`,
    });

    await conductor.tick();
    expect(remote.queue).toHaveLength(0);
    expect(remote.calls.markRunning[0]).toMatchObject({ runUuid: 'r-1' });
  });

  it('a tick on a full machine probes the sandbox: a taken ticket may get its next run', async () => {
    let probes = 0;
    const agent = agentWith([MISSING]);
    const probe = agent.sandboxPreflight!;
    agent.sandboxPreflight = () => {
      probes += 1;
      return probe();
    };
    const { conductor, remote, logs } = setup(agent);
    await conductor.start();
    // Another ticket holds the machine's one place.
    remote.seedMachinePlaces('test-box', { ticketsTaken: 1, maxParallel: 1 });
    probes = 0;
    await conductor.tick();
    expect(probes).toBe(1);
    expect(logs.some((l) => l.msg?.startsWith('claims withheld'))).toBe(true);
  });

  it('dispatch re-checks the resolved agent and fails the run without a worktree or launch', async () => {
    // ok at start and at the tick's gate, unavailable by dispatch.
    const { conductor, remote, ensured } = setup(
      agentWith([{ ok: true }, { ok: true }, MISSING]),
    );
    await conductor.start();
    await conductor.tick();
    expect(remote.calls.markFailed).toEqual([
      { runUuid: 'r-1', errorLog: `Error: ${SANDBOX_LINE}` },
    ]);
    expect(remote.calls.markRunning).toEqual([]);
    expect(ensured()).toBe(0);
  });

  it('agents without a preflight claim and launch as before', async () => {
    const { sandboxPreflight: _, ...plain } = agentWith([MISSING]);
    const { conductor, remote } = setup(plain as BbAgent);
    await conductor.start();
    await conductor.tick();
    expect(remote.calls.markRunning[0]).toMatchObject({ runUuid: 'r-1' });
  });
});

const HERDR_DOWN: SandboxPreflight = {
  ok: false,
  cause: 'herdr server is not running',
  fix: 'start it with `herdr`',
};
const EXECUTOR_LINE =
  'executor unavailable: fake: herdr server is not running — start it with `herdr`';

/** Answers from `results`, one per call, the last repeating; counts calls. */
function probeOf(results: SandboxPreflight[]) {
  const probe = async () =>
    results[Math.min(probe.calls++, results.length - 1)] as SandboxPreflight;
  probe.calls = 0;
  return probe;
}

describe('executor preflight gate', () => {
  it('start logs the unavailable executor at error', async () => {
    const { conductor, logs } = setup(
      agentWith([{ ok: true }]),
      undefined,
      probeOf([HERDR_DOWN]),
    );
    await conductor.start();
    expect(logs).toContainEqual({ level: 'error', msg: EXECUTOR_LINE });
  });

  it('a tick withholds claims while the executor is unavailable, then claims on the next tick', async () => {
    const { conductor, remote, logs } = setup(
      agentWith([{ ok: true }]),
      undefined,
      probeOf([HERDR_DOWN, HERDR_DOWN, { ok: true }]),
    );
    await conductor.start();
    await conductor.tick();
    expect(remote.queue).toHaveLength(1);
    expect(remote.calls.markRunning).toEqual([]);
    expect(remote.calls.markFailed).toEqual([]);
    expect(logs).toContainEqual({
      level: 'warn',
      msg: `claims withheld: ${EXECUTOR_LINE}`,
    });

    await conductor.tick();
    expect(remote.queue).toHaveLength(0);
    expect(remote.calls.markRunning[0]).toMatchObject({ runUuid: 'r-1' });
  });

  it('a preflight that throws withholds claims with its message', async () => {
    const { conductor, remote, logs } = setup(
      agentWith([{ ok: true }]),
      undefined,
      async () => {
        throw new Error('probe crashed');
      },
    );
    await conductor.start();
    await conductor.tick();
    expect(remote.queue).toHaveLength(1);
    expect(logs).toContainEqual({
      level: 'warn',
      msg: expect.stringMatching(
        /^claims withheld: executor unavailable: fake: .*probe crashed/,
      ),
    });
  });

  it('a passing executor preflight claims as before', async () => {
    const { conductor, remote } = setup(
      agentWith([{ ok: true }]),
      undefined,
      probeOf([{ ok: true }]),
    );
    await conductor.start();
    await conductor.tick();
    expect(remote.calls.markRunning[0]).toMatchObject({ runUuid: 'r-1' });
  });

  it('a tick on a full machine probes the executor', async () => {
    const probe = probeOf([HERDR_DOWN]);
    const { conductor, remote, logs } = setup(
      agentWith([{ ok: true }]),
      undefined,
      probe,
    );
    await conductor.start();
    remote.seedMachinePlaces('test-box', { ticketsTaken: 1, maxParallel: 1 });
    probe.calls = 0;
    await conductor.tick();
    expect(probe.calls).toBe(1);
    expect(logs.some((l) => l.msg?.startsWith('claims withheld'))).toBe(true);
  });
});
