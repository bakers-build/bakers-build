import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { buildConductorProgram } from '../../src/commands/conductor.js';

/**
 * The addon exists only in the package list, and its import throws: a command
 * that reports the throw has installed it before it loaded the config, and
 * stops there without a server.
 */
const LOADED = 'the listed addon was loaded';

let root: string;
let home: string;
let bakers: string;
let calls: string;
let stderr: string;
beforeEach(() => {
  root = realpathSync(mkdtempSync(join(tmpdir(), 'bakers-addons-start-')));
  home = join(root, 'home');
  bakers = join(root, 'project', '.bakers');
  calls = join(root, 'npm-calls');
  const bin = join(root, 'bin');
  for (const path of [home, bakers, bin]) mkdirSync(path, { recursive: true });
  writeFileSync(
    join(bin, 'npm'),
    `#!/bin/sh
echo "$PWD" >> '${calls}'
if [ -n "$FAKE_NPM_ERROR" ]; then echo "npm error $FAKE_NPM_ERROR" >&2; exit 1; fi
mkdir -p node_modules/listed-addon
echo '{"name":"listed-addon","type":"module","exports":{"./preset":"./preset.js"}}' > node_modules/listed-addon/package.json
echo 'throw new Error("${LOADED}");' > node_modules/listed-addon/preset.js
`,
    { mode: 0o755 },
  );
  vi.stubEnv('PATH', `${bin}${delimiter}${process.env.PATH}`);
  vi.stubEnv('BAKERS_HOME', home);
  vi.stubEnv('BAKERS_WORKTREE_PATH', '');
  vi.stubEnv('BAKERS_CONDUCTOR_LOG', 'silent');
  vi.stubEnv('BAKERS_CONDUCTOR_CONFIG', '');
  vi.spyOn(process, 'cwd').mockReturnValue(join(root, 'project'));
  stderr = '';
  for (const method of ['error', 'warn'] as const)
    vi.spyOn(console, method).mockImplementation((text) => {
      stderr += `${text}\n`;
    });
  writeFileSync(
    join(home, 'machine.config.js'),
    "export default { machine_id: 'm', label: 'm' };\n",
  );
  writeFileSync(
    join(bakers, 'project.config.js'),
    "export default { project: { name: 'p' }, addons: ['listed-addon'] };\n",
  );
  listAddon(bakers);
});
afterEach(() => {
  vi.unstubAllEnvs();
  vi.restoreAllMocks();
  process.exitCode = undefined;
  rmSync(root, { recursive: true, force: true });
});

function listAddon(dir: string): void {
  const list = '{"dependencies":{"listed-addon":"1.0.0"}}';
  writeFileSync(join(dir, 'package.json'), list);
  writeFileSync(join(dir, 'package-lock.json'), `{"packages":{"":${list}}}`);
}

/** The error the command ends with, thrown or printed. */
async function run(...args: string[]): Promise<string> {
  try {
    await buildConductorProgram({}).parseAsync(['runner', ...args], {
      from: 'user',
    });
  } catch (error) {
    return (error as Error).message;
  }
  return stderr;
}

describe.each([
  ['once', ['once']],
  ['start', ['start', '--no-update-check']],
  ['start --foreground', ['start', '--foreground', '--no-update-check']],
])('runner %s', (_name, args) => {
  it('installs a listed addon before it loads the config', async () => {
    expect(await run(...args)).toContain(LOADED);
    expect(readFileSync(calls, 'utf8').trim().split('\n')).toHaveLength(1);
  });

  it('names the failed folder and stops on the missing project addon', async () => {
    vi.stubEnv('FAKE_NPM_ERROR', 'code E404');
    expect(await run(...args)).toContain("cannot resolve addon 'listed-addon'");
    expect(stderr).toContain(bakers);
    expect(stderr).toContain('npm error code E404');
  });
});

it('goes on without a machine addon that could not be installed', async () => {
  writeFileSync(
    join(home, 'machine.config.js'),
    "export default { machine_id: 'm', label: 'm', addons: ['missing-addon'] };\n",
  );
  writeFileSync(
    join(home, 'package.json'),
    '{"dependencies":{"missing-addon":"1.0.0"}}',
  );

  expect(await run('once')).toContain(LOADED);

  expect(stderr).toContain(home);
  expect(stderr).toContain("cannot resolve addon 'missing-addon'");
});

it.each([
  ['start --dry-run', ['start', '--dry-run']],
  ['clean', ['clean']],
])('runner %s never installs and names the missing addon and its folder', async (_name, args) => {
  const error = await run(...args);
  expect(error).toContain("cannot resolve addon 'listed-addon'");
  expect(error).toContain(join(bakers, 'node_modules'));
  expect(existsSync(calls)).toBe(false);
});
