import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { parseClaudeTranscript } from '@bakers-build/addon-claude';
import {
  FakeBbRemote,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type {
  BbAgent,
  ConductorFileConfig,
  ResolvedAgent,
  RuntimePlugin,
  SandboxPreflight,
} from '@bakers-build/conductor/contract';
import { configExport } from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  type BbCliDeps,
  buildConductorProgram,
} from '../../src/commands/conductor.js';
import { DEFAULT_AGENT_PROMPT } from '../../src/config.js';

vi.mock('dropsh', async (orig) => {
  const actual = await orig<typeof import('dropsh')>();
  return { ...actual, authStatus: vi.fn(async () => ({ loggedIn: true })) };
});

const agent = (id: string, result: SandboxPreflight): ResolvedAgent => ({
  id,
  agent: {
    id,
    launchCommand: () => id,
    getRunLog: async () => '',
    parseFootprint: parseClaudeTranscript,
    sandboxPreflight: async () => result,
  } satisfies BbAgent,
});

const MISSING: SandboxPreflight = {
  ok: false,
  cause: 'socat not found',
  fix: 'install it with sudo apt-get install -y socat',
};
const LINE =
  'sandbox unavailable: claude: socat not found — install it with sudo apt-get install -y socat (see https://bakers.build/docs/advanced/run-security#sandbox-prerequisites)';

// Fake plugins all carry id 'fake'; makeConfig sets where each came from and
// the server's package, which check prints in place of the id.
const SLOTS = [
  'server: @bakers-build/addon-remote-drupal (default)',
  'executor: fake (addons)',
  'worktree: fake (slot)',
];

describe('bakers conductor check / start sandbox report', () => {
  let home: string;
  let out: string[];
  const originalLog = process.env.BAKERS_CONDUCTOR_LOG;

  beforeEach(() => {
    home = mkdtempSync(join(tmpdir(), 'bakers-oven-check-'));
    process.env.BAKERS_CONDUCTOR_LOG = 'silent';
    process.exitCode = undefined;
    out = [];
    const record = (...args: unknown[]) => {
      out.push(args.map(String).join(' '));
    };
    vi.spyOn(console, 'log').mockImplementation(record);
    vi.spyOn(console, 'warn').mockImplementation(record);
  });

  afterEach(() => {
    vi.restoreAllMocks();
    rmSync(home, { recursive: true, force: true });
    process.exitCode = undefined;
    if (originalLog === undefined) delete process.env.BAKERS_CONDUCTOR_LOG;
    else process.env.BAKERS_CONDUCTOR_LOG = originalLog;
  });

  it('check prints one line per agent and exits 1 on a failure', async () => {
    await run(
      ['check'],
      [agent('claude', MISSING), agent('codex', { ok: true })],
    );
    expect(out).toEqual([...SLOTS, LINE, 'codex: sandbox ok']);
    expect(process.exitCode).toBe(1);
  });

  it('check exits 0 when every agent can start its sandbox', async () => {
    await run(['check'], [agent('claude', { ok: true })]);
    expect(out).toEqual([...SLOTS, 'claude: sandbox ok']);
    expect(process.exitCode).toBeUndefined();
  });

  it('check reports an executor that can start runs', async () => {
    await run(
      ['check'],
      [agent('claude', { ok: true })],
      fakeSpawn(),
      undefined,
      {
        executor: { ...fakeExecutor(), preflight: async () => ({ ok: true }) },
      },
    );
    expect(out).toEqual([...SLOTS, 'executor fake: ok', 'claude: sandbox ok']);
    expect(process.exitCode).toBeUndefined();
  });

  it('check names an unavailable executor and exits 1', async () => {
    await run(
      ['check'],
      [agent('claude', { ok: true })],
      fakeSpawn(),
      undefined,
      {
        executor: {
          ...fakeExecutor(),
          preflight: async () => ({
            ok: false,
            cause: 'herdr server is not running',
            fix: 'start it with `herdr`',
          }),
        },
      },
    );
    expect(out).toEqual([
      ...SLOTS,
      'executor unavailable: fake: herdr server is not running — start it with `herdr`',
      'claude: sandbox ok',
    ]);
    expect(process.exitCode).toBe(1);
  });

  it('check prints addon runner_check rows and exits 1 on a failing one', async () => {
    const seen: string[] = [];
    await run(['check'], [], fakeSpawn(), undefined, {
      hookListeners: [
        {
          runner_check: async (ctx) => {
            seen.push(ctx.conductorId);
            return [
              {
                text: 'tunnel: cannot log in: unknown or revoked token',
                ok: false,
              },
            ];
          },
        },
      ],
    });
    expect(seen).toEqual(['mid-check']);
    expect(out).toEqual([
      ...SLOTS,
      'tunnel: cannot log in: unknown or revoked token',
    ]);
    expect(process.exitCode).toBe(1);
  });

  it('check reports a runner_check listener that throws', async () => {
    await run(['check'], [], fakeSpawn(), undefined, {
      hookListeners: [
        {
          id: 'ports',
          runner_check: async () => {
            throw new Error('server unreachable');
          },
        },
      ],
    });
    expect(out).toEqual([...SLOTS, 'ports: check failed: server unreachable']);
    expect(process.exitCode).toBe(1);
  });

  const runtime = (over: Partial<RuntimePlugin> = {}): RuntimePlugin => ({
    kind: 'runtime',
    id: 'docker',
    isolates: true,
    probesAgent: true,
    requiredModules: [],
    createRuntime: async () => {
      throw new Error('check must not create the runtime');
    },
    ...over,
  });
  const prepared = (resolved: ResolvedAgent): ResolvedAgent => ({
    ...resolved,
    agent: {
      ...resolved.agent,
      prepareRun: () => ({ env: {}, readPaths: [], writePaths: [] }),
    },
  });

  it('check names an agent the runtime cannot start and exits 1', async () => {
    await run(
      ['check'],
      [prepared(agent('codex', { ok: true }))],
      fakeSpawn(),
      runtime({
        agentFailure: (a) =>
          `runtime-docker: agent ${a.id} has no installCommand; configure an image`,
      }),
    );
    expect(out).toEqual([
      ...SLOTS,
      'codex: runtime-docker: agent codex has no installCommand; configure an image',
    ]);
    expect(process.exitCode).toBe(1);
  });

  it('check names an agent without prepareRun under an isolating runtime', async () => {
    await run(
      ['check'],
      [{ ...agent('codex', { ok: true }), alias: 'codex-opus' }],
      fakeSpawn(),
      runtime(),
    );
    expect(out).toEqual([
      ...SLOTS,
      'codex-opus: the runtime isolates runs, but the agent has no prepareRun to prepare its login and configuration',
    ]);
    expect(process.exitCode).toBe(1);
  });

  it('check passes an agent the isolating runtime can start', async () => {
    await run(
      ['check'],
      [prepared(agent('codex', { ok: true }))],
      fakeSpawn(),
      runtime({ agentFailure: () => undefined }),
    );
    expect(out).toEqual([...SLOTS, 'codex: sandbox ok']);
    expect(process.exitCode).toBeUndefined();
  });

  it.each([
    'check',
    'start',
  ])('%s warns about unchecked runtime prerequisites without failing', async (command) => {
    const spawner = fakeSpawn();
    await run(
      command === 'check' ? ['check'] : ['start', '--no-update-check'],
      [prepared(agent('claude', { ok: true }))],
      spawner,
      {
        kind: 'runtime',
        id: 'bwrap',
        isolates: true,
        requiredModules: [],
        createRuntime: async () => {
          throw new Error('not needed');
        },
      },
    );
    expect(out).toContainEqual(
      expect.stringMatching(/warning:.*host only.*bwrap.*not checked/),
    );
    if (command === 'check') expect(process.exitCode).toBeUndefined();
    else expect(spawner.spawned).toHaveLength(1);
  });

  it('check names each agent by its alias', async () => {
    await run(
      ['check'],
      [
        { ...agent('claude', MISSING), alias: 'claude-fast' },
        { ...agent('claude', { ok: true }), alias: 'claude-deep' },
      ],
    );
    expect(out).toEqual([
      ...SLOTS,
      LINE.replace('claude:', 'claude-fast:'),
      'claude-deep: sandbox ok',
    ]);
  });

  it.each([
    [{ ok: true } as SandboxPreflight, 'runtime sbx: ok', undefined],
    [
      {
        ok: false,
        cause: 'sbx ls failed: not logged in',
        fix: 'run `sbx login`',
      } as SandboxPreflight,
      'runtime unavailable: sbx: sbx ls failed: not logged in — run `sbx login`',
      1,
    ],
  ])('check runs the runtime preflight (%o)', async (result, line, exitCode) => {
    await run(
      ['check'],
      [prepared(agent('claude', { ok: true }))],
      fakeSpawn(),
      {
        kind: 'runtime',
        id: 'sbx',
        isolates: true,
        requiredModules: [],
        preflight: async () => result,
        createRuntime: async () => {
          throw new Error('not needed');
        },
      },
    );
    expect(out).toEqual([...SLOTS, line, 'claude: sandbox ok']);
    expect(process.exitCode).toBe(exitCode);
  });

  it('check warns when the machine takes on more tickets than its memory carries', async () => {
    const remote = new FakeBbRemote();
    remote.seedMachinePlaces('box', { ticketsTaken: 0, maxParallel: 1000 });
    await run(
      ['check'],
      [prepared(agent('claude', { ok: true }))],
      fakeSpawn(),
      {
        kind: 'runtime',
        id: 'sbx',
        isolates: true,
        requiredModules: [],
        ticketMemory: { bytes: 64 * 1024 ** 3, warm: false },
        preflight: async () => ({ ok: true }),
        createRuntime: async () => {
          throw new Error('not needed');
        },
      },
      { host_key: 'box' },
      remote,
    );
    expect(out[SLOTS.length + 1]).toMatch(
      /^warning: max_parallel 1000 .* fits? this host/,
    );
    expect(process.exitCode).toBeUndefined();
  });

  it('check prints a slot value and a sandbox cause env() returned as env(NAME)', async () => {
    await configExport(
      ({ env }: { env: (name: string) => string }) => env('CHECK_IMAGE'),
      { project: '', home, shell: { CHECK_IMAGE: 'registry.secret/img' } },
    );
    await run(
      ['check'],
      [
        agent('claude', {
          ok: false,
          cause: 'cannot pull registry.secret/img',
          fix: 'log in',
        }),
      ],
      undefined,
      undefined,
      {
        slot_options: [
          {
            slot: 'runtime',
            key: 'image',
            value: 'registry.secret/img',
            source: 'project',
            readers: [],
          },
        ],
        slot_options_rejected: [
          { slot: 'runtime', key: 'image', value: 'registry.secret/img' },
        ],
      },
    );
    expect(out).toContain(
      `runtime.image = "env('CHECK_IMAGE')" (project) — read by none`,
    );
    expect(out.join('\n')).not.toContain('registry.secret/img');
  });

  it('check prints each slot key with its source and readers, and rejected project values', async () => {
    await run(
      ['check'],
      [agent('claude', { ok: true })],
      undefined,
      undefined,
      {
        slot_options: [
          {
            slot: 'runtime',
            key: 'image',
            value: 'ghcr.io/acme/php:8.3',
            source: 'project',
            readers: ['@bakers-build/addon-runtime-docker'],
          },
          {
            slot: 'runtime',
            key: 'shared',
            value: false,
            source: 'default',
            readers: [],
          },
        ],
        slot_options_rejected: [{ slot: 'agent', key: 'model', value: 'x' }],
      },
    );
    expect(out).toEqual([
      ...SLOTS,
      'runtime.image = "ghcr.io/acme/php:8.3" (project) — read by @bakers-build/addon-runtime-docker',
      'runtime.shared = false (default) — read by none',
      'rejected: project agents.model = "x" (not in agents.allow)',
      'claude: sandbox ok',
    ]);
  });

  it('start warns about the sandbox and still launches the conductor', async () => {
    const spawner = fakeSpawn();
    await run(
      ['start', '--no-update-check'],
      [agent('claude', MISSING)],
      spawner,
    );
    expect(out).toContain(`warning: ${LINE}`);
    expect(spawner.spawned).toHaveLength(1);
  });

  async function run(
    argv: string[],
    agents: ResolvedAgent[],
    spawner = fakeSpawn(),
    runtime?: RuntimePlugin,
    extra: Partial<ConductorFileConfig> = {},
    remote = new FakeBbRemote(),
  ): Promise<void> {
    await buildConductorProgram({
      remote,
      config: { ...makeConfig(), ...(runtime ? { runtime } : {}), ...extra },
      agents,
      spawnConductor: spawner,
      sleep: async () => {},
      startPollIntervalMs: 0,
      startPollAttempts: 1,
    }).parseAsync(['runner', ...argv], { from: 'user' });
  }

  function makeConfig(): ConductorFileConfig {
    return {
      site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
      remote: fakeRemote(),
      executor: fakeExecutor(),
      agent: [],
      workspace: fakeWorkspace(),
      slot_sources: { server: 'default', executor: 'addons', worktree: 'slot' },
      slot_packages: { server: '@bakers-build/addon-remote-drupal' },
      label: 'check test',
      project: 'bakers',
      states: ['working'],
      prompt: DEFAULT_AGENT_PROMPT,
      max_parallel: 1,
      poll_interval_ms: 5000,
      lease_seconds: 300,
      conductor_id: 'mid-check',
      config_path: join(home, '.bakers', 'project.config.js'),
    };
  }
});

function fakeSpawn(): NonNullable<BbCliDeps['spawnConductor']> & {
  spawned: string[][];
} {
  const spawned: string[][] = [];
  const spawn = async (req: { argv: string[] }) => {
    spawned.push(req.argv);
    return { pid: 9999, exited: new Promise<number | null>(() => {}) };
  };
  return Object.assign(spawn, { spawned });
}
