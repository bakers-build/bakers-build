import {
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it } from 'vitest';
import { KimiAgent } from '../src/index.js';
import { prepareKimiRun } from '../src/run.js';

let root: string;
let source: string;
let homePath: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-kimi-run-'));
  source = join(root, '.kimi-code');
  homePath = join(root, 'private');
  mkdirSync(join(source, 'skills'), { recursive: true });
  mkdirSync(join(source, 'credentials'), { mode: 0o700 });
  mkdirSync(homePath);
  writeFileSync(join(source, 'config.toml'), 'default_model = "k2"\n');
  writeFileSync(join(source, 'credentials', 'kimi-code.json'), '{}', {
    mode: 0o600,
  });
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

const prepare = (
  env: Record<string, string> = {},
  hostEnv: Record<string, string> = {},
) =>
  prepareKimiRun({ homePath, workspacePath: '/w/tree', env }, source, hostEnv);

it('builds a private KIMI_CODE_HOME with copied config and read-only skills', () => {
  const out = prepare();
  const home = join(homePath, '.kimi-code');
  expect(out.env.KIMI_CODE_HOME).toBe(home);
  expect(readFileSync(join(home, 'config.toml'), 'utf8')).toBe(
    'default_model = "k2"\n',
  );
  expect(lstatSync(join(home, 'config.toml')).isSymbolicLink()).toBe(false);
  expect(realpathSync(join(home, 'skills'))).toBe(join(source, 'skills'));
  expect(out.readPaths).toEqual([join(source, 'skills')]);
  expect(out.writePaths).toEqual([]);
});

it('takes the source home from the run env KIMI_CODE_HOME', () => {
  const other = join(root, 'other');
  mkdirSync(other);
  writeFileSync(join(other, 'config.toml'), 'default_model = "k3"\n');
  const out = prepare({ KIMI_CODE_HOME: other });
  expect(
    readFileSync(join(out.env.KIMI_CODE_HOME as string, 'config.toml'), 'utf8'),
  ).toBe('default_model = "k3"\n');
});

it('shares each host login file, never a copy', () => {
  const out = prepare();
  const login = join(homePath, '.kimi-code', 'credentials', 'kimi-code.json');
  expect(readFileSync(login, 'utf8')).toBe('');
  expect(out.bindPaths).toEqual([
    { source: join(source, 'credentials', 'kimi-code.json'), target: login },
  ]);
});

it('lets a run or host API key win over the stored login', () => {
  const run = prepare({
    KIMI_MODEL_API_KEY: 'run',
    KIMI_MODEL_NAME: 'kimi-k2',
  });
  expect(run.bindPaths).toBeUndefined();
  rmSync(homePath, { recursive: true });
  mkdirSync(homePath);
  const host = prepare(
    {},
    { KIMI_MODEL_API_KEY: 'host', KIMI_MODEL_NAME: 'kimi-k2' },
  );
  expect(host.bindPaths).toBeUndefined();
  expect(host.env).toMatchObject({
    KIMI_MODEL_API_KEY: 'host',
    KIMI_MODEL_NAME: 'kimi-k2',
  });
});

it('keeps the login when a key comes without the model name it needs', () => {
  const out = prepare({}, { KIMI_MODEL_API_KEY: 'host' });
  expect(out.bindPaths).toHaveLength(1);
});

it('KimiAgent.prepareRun prepares from its home, with the secrets it declares', () => {
  const agent = new KimiAgent({}, root);
  expect(agent.secretEnv).toContain('KIMI_MODEL_API_KEY');
  const out = agent.prepareRun({ homePath, workspacePath: '/w', env: {} });
  expect(out.env.KIMI_CODE_HOME).toBe(join(homePath, '.kimi-code'));
});
