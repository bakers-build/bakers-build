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
import { OpencodeAgent } from '../src/index.js';
import { prepareOpencodeRun } from '../src/run.js';

let root: string;
let dataDir: string;
let configDir: string;
let homePath: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-opencode-run-'));
  dataDir = join(root, 'share', 'opencode');
  configDir = join(root, 'config', 'opencode');
  homePath = join(root, 'private');
  mkdirSync(dataDir, { recursive: true });
  mkdirSync(join(configDir, 'agent'), { recursive: true });
  mkdirSync(homePath);
  writeFileSync(join(configDir, 'opencode.json'), '{"model":"x"}');
  writeFileSync(join(dataDir, 'auth.json'), '{"anthropic":{}}', {
    mode: 0o600,
  });
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

const prepare = (
  env: Record<string, string> = {},
  hostEnv: Record<string, string> = {},
) =>
  prepareOpencodeRun(
    { homePath, workspacePath: '/w/tree', env },
    dataDir,
    configDir,
    hostEnv,
  );

it('copies the configuration into the private home and shares its folders read-only', () => {
  const out = prepare();
  const config = join(homePath, '.config', 'opencode');
  expect(readFileSync(join(config, 'opencode.json'), 'utf8')).toBe(
    '{"model":"x"}',
  );
  expect(lstatSync(join(config, 'opencode.json')).isSymbolicLink()).toBe(false);
  expect(realpathSync(join(config, 'agent'))).toBe(join(configDir, 'agent'));
  expect(out.readPaths).toEqual([join(configDir, 'agent')]);
});

it('shares the host login file and the transcript storage, never copies', () => {
  const out = prepare();
  const data = join(homePath, '.local', 'share', 'opencode');
  expect(readFileSync(join(data, 'auth.json'), 'utf8')).toBe('');
  expect(out.bindPaths).toEqual([
    { source: join(dataDir, 'auth.json'), target: join(data, 'auth.json') },
  ]);
  expect(out.writePaths).toEqual([join(dataDir, 'storage')]);
  expect(realpathSync(join(data, 'storage'))).toBe(join(dataDir, 'storage'));
  for (const read of out.readPaths)
    for (const write of out.writePaths)
      expect(write.startsWith(`${read}/`)).toBe(false);
});

it('lets a run or host API key win over the stored login', () => {
  const run = prepare({ ANTHROPIC_API_KEY: 'run' }, {});
  expect(run.bindPaths).toBeUndefined();
  expect(run.env.ANTHROPIC_API_KEY).toBeUndefined();
  rmSync(homePath, { recursive: true });
  mkdirSync(homePath);
  const host = prepare({}, { OPENAI_API_KEY: 'host' });
  expect(host.bindPaths).toBeUndefined();
  expect(host.env.OPENAI_API_KEY).toBe('host');
});

it('starts without a login when neither a key nor a login file exists', () => {
  rmSync(join(dataDir, 'auth.json'));
  expect(prepare().bindPaths).toBeUndefined();
});

it('OpencodeAgent.prepareRun prepares from its storage root and config dir, with the secrets it declares', () => {
  const agent = new OpencodeAgent({}, join(dataDir, 'storage'), configDir);
  expect(agent.secretEnv).toContain('ANTHROPIC_API_KEY');
  const out = agent.prepareRun({
    homePath,
    workspacePath: '/w',
    env: {},
    secrets: { ANTHROPIC_API_KEY: 'from-file' },
  });
  expect(out.env.ANTHROPIC_API_KEY).toBe('from-file');
  expect(out.writePaths).toEqual([join(dataDir, 'storage')]);
});
