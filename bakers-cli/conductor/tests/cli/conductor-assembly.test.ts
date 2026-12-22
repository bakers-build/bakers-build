import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  FakeBbRemote,
  FakeExecutor,
  FakeWorkspace,
  fakeExecutor,
  fakeRemote,
  fakeWorkspace,
} from '@bakers-build/addon-fake';
import type { ConductorFileConfig } from '@bakers-build/conductor/contract';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { buildConductorProgram } from '../../src/commands/conductor.js';
import type { ConductorDeps } from '../../src/core/conductor.js';

const built = vi.hoisted(() => [] as unknown[]);
vi.mock('../../src/core/conductor.js', async (orig) => ({
  ...(await orig<typeof import('../../src/core/conductor.js')>()),
  Conductor: class {
    constructor(options: unknown) {
      built.push(options);
    }
    async start() {}
    async tick() {}
    async reap() {}
  },
}));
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
  writeFileSync(join(home, '.bakers', '.bakers.env'), 'PROBE=value\n', {
    mode: 0o600,
  });
});
afterEach(() => {
  vi.unstubAllEnvs();
  rmSync(home, { recursive: true, force: true });
});

it('runner once and runner clean build a conductor with the same dependencies', async () => {
  const remote = new FakeBbRemote();
  const executor = new FakeExecutor({ outcome: 'exited' });
  const workspace = new FakeWorkspace();
  const config = {
    site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
    remote: { ...fakeRemote(), createRemote: async () => remote },
    executor: { ...fakeExecutor(), createExecutor: async () => executor },
    workspace: { ...fakeWorkspace(), createWorkspace: async () => workspace },
    agents: [],
    label: 'assembly test',
    project: 'bakers',
    states: ['working'],
    conductor_id: 'assembly-test',
    config_path: join(home, 'project.config.js'),
  } as unknown as ConductorFileConfig;

  for (const command of ['once', 'clean']) {
    await buildConductorProgram({ config }).parseAsync(['runner', command], {
      from: 'user',
    });
  }

  const [once, clean] = await Promise.all(
    (built as Array<ConductorDeps & { config: unknown }>).map(
      async ({ logger, readMachine, ...deps }) => ({
        ...deps,
        logger: typeof logger.info,
        tunnel: (await readMachine?.())?.tunnel,
      }),
    ),
  );
  expect(clean).toEqual(once);
  expect(once).toMatchObject({
    config,
    remote,
    executor,
    workspace,
    agents: [],
    logger: 'function',
    tunnel: true,
    frozenStateFile: join(home, 'project.config.frozen.json'),
    envFiles: { [join(home, '.bakers', '.bakers.env')]: { PROBE: 'value' } },
  });
});
