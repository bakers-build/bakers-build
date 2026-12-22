import {
  existsSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  rmSync,
  statSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { CodexAgent } from '../src/index.js';
import { prepareCodexRun } from '../src/run.js';

const HOST_LOGIN = JSON.stringify({
  auth_mode: 'chatgpt',
  tokens: {
    id_token: 'i',
    access_token: 'a',
    refresh_token: 'host-refresh',
    account_id: 'x',
  },
  last_refresh: '2026-12-12T00:00:00Z',
});

let root: string;
let source: string;
let homePath: string;
let hostLogin: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-codex-run-'));
  source = join(root, 'agent');
  homePath = join(root, 'private');
  mkdirSync(join(source, 'plugins'), { recursive: true });
  mkdirSync(join(source, 'rules'));
  mkdirSync(homePath);
  writeFileSync(join(source, 'config.toml'), 'model = "gpt-5"\n');
  writeFileSync(join(source, 'rules', 'default.rules'), 'prefix_rule()\n');
  hostLogin = join(root, 'host-auth.json');
  writeFileSync(hostLogin, HOST_LOGIN, { mode: 0o600 });
  // An agent home links the operator's login, as installPlugins does.
  symlinkSync(hostLogin, join(source, 'auth.json'));
});
afterEach(() => {
  vi.unstubAllEnvs();
  rmSync(root, { recursive: true, force: true });
});

const prepare = (
  env: Record<string, string> = {},
  secrets: Record<string, string> = {},
) =>
  prepareCodexRun({ homePath, workspacePath: '/w/tree', env, secrets }, source);

it('builds a private CODEX_HOME with the configuration and read-only plugins', () => {
  const out = prepare();
  const home = join(homePath, '.codex');
  expect(out.env.CODEX_HOME).toBe(home);
  expect(readFileSync(join(home, 'config.toml'), 'utf8')).toBe(
    'model = "gpt-5"\n',
  );
  expect(readFileSync(join(home, 'rules', 'default.rules'), 'utf8')).toBe(
    'prefix_rule()\n',
  );
  expect(realpathSync(join(home, 'plugins'))).toBe(join(source, 'plugins'));
  expect(out.readPaths).toEqual([join(source, 'plugins')]);
});

it('takes the source home from the run env CODEX_HOME', () => {
  const other = join(root, 'other');
  mkdirSync(other);
  writeFileSync(join(other, 'config.toml'), 'model = "o3"\n');
  const out = prepare({ CODEX_HOME: other });
  expect(
    readFileSync(join(out.env.CODEX_HOME as string, 'config.toml'), 'utf8'),
  ).toBe('model = "o3"\n');
  expect(out.writePaths).toEqual([join(other, 'sessions')]);
});

it('gives the run a private login copy whose refresh token is a placeholder', () => {
  const out = prepare();
  const home = join(homePath, '.codex');
  const login = join(home, 'auth.json');
  expect(lstatSync(login).isFile()).toBe(true);
  expect(statSync(login).mode & 0o777).toBe(0o600);
  expect(JSON.parse(readFileSync(login, 'utf8'))).toEqual({
    auth_mode: 'chatgpt',
    tokens: {
      id_token: 'i',
      access_token: 'a',
      refresh_token: 'bakers-no-refresh',
      account_id: 'x',
    },
    last_refresh: '2026-12-12T00:00:00Z',
  });
  expect(readFileSync(hostLogin, 'utf8')).toBe(HOST_LOGIN);
  expect(out.bindPaths).toBeUndefined();
  expect(out.writePaths).toEqual([join(source, 'sessions')]);
  expect(realpathSync(join(home, 'sessions'))).toBe(join(source, 'sessions'));
  // A write path inside a read path is refused by the runtimes.
  for (const read of out.readPaths)
    for (const write of out.writePaths)
      expect(write.startsWith(`${read}/`)).toBe(false);
});

it('copies a login without tokens unchanged', () => {
  writeFileSync(hostLogin, '{"OPENAI_API_KEY":"k"}');
  prepare();
  const login = join(homePath, '.codex', 'auth.json');
  expect(readFileSync(login, 'utf8')).toBe('{"OPENAI_API_KEY":"k"}');
  expect(statSync(login).mode & 0o777).toBe(0o600);
});

it('refuses a malformed login file and names it', () => {
  writeFileSync(hostLogin, '{not json');
  expect(() => prepare()).toThrow(/auth\.json/);
});

it('lets a run or host API key win over the stored login', () => {
  for (const key of ['CODEX_API_KEY', 'OPENAI_API_KEY']) {
    rmSync(homePath, { recursive: true });
    mkdirSync(homePath);
    const run = prepare({ [key]: 'run-key' }, { [key]: 'host-key' });
    expect(run.bindPaths).toBeUndefined();
    expect(run.env[key]).toBeUndefined();
    expect(existsSync(join(homePath, '.codex', 'auth.json'))).toBe(false);
    rmSync(homePath, { recursive: true });
    mkdirSync(homePath);
    const host = prepare({}, { [key]: 'host-key' });
    expect(host.bindPaths).toBeUndefined();
    expect(host.env[key]).toBe('host-key');
    expect(existsSync(join(homePath, '.codex', 'auth.json'))).toBe(false);
  }
});

it('forwards one key when the secrets hold both', () => {
  const out = prepare({}, { OPENAI_API_KEY: 'second', CODEX_API_KEY: 'first' });
  expect(out.env.CODEX_API_KEY).toBe('first');
  expect(out.env.OPENAI_API_KEY).toBeUndefined();
});

it('ignores a key in the runner shell and keeps the login', () => {
  vi.stubEnv('CODEX_API_KEY', 'shell');
  vi.stubEnv('OPENAI_API_KEY', 'shell');
  const out = prepare();
  expect(out.env).toEqual({ CODEX_HOME: join(homePath, '.codex') });
  expect(existsSync(join(homePath, '.codex', 'auth.json'))).toBe(true);
});

it('leaves out a shared directory that is a symlink', () => {
  mkdirSync(join(root, 'dotfiles'));
  symlinkSync(join(root, 'dotfiles'), join(source, 'skills'));
  expect(prepare().readPaths).toEqual([join(source, 'plugins')]);
});

it('leaves out the marketplaces when .tmp is a regular file', () => {
  writeFileSync(join(source, '.tmp'), '');
  expect(prepare().readPaths).toEqual([join(source, 'plugins')]);
});

it('starts without a login when neither a key nor a login file exists', () => {
  rmSync(join(source, 'auth.json'));
  const out = prepare();
  expect(out.bindPaths).toBeUndefined();
});

it('CodexAgent.prepareRun prepares from its configured home', () => {
  const agent = new CodexAgent({}, root);
  expect(agent.secretEnv).toEqual(['CODEX_API_KEY', 'OPENAI_API_KEY']);
  agent.configDir = source;
  const out = agent.prepareRun({ homePath, workspacePath: '/w', env: {} });
  expect(out.env.CODEX_HOME).toBe(join(homePath, '.codex'));
  expect(out.readPaths).toEqual([join(source, 'plugins')]);
});

it('shares only the allow-listed directories of a previously used agent home', () => {
  const shared = ['plugins', 'skills', 'packages', '.tmp/marketplaces'];
  const stale = [
    'thread-writer-locks',
    '.tmp/plugins',
    'cache',
    'tui-thread-reference-capabilities',
  ];
  for (const dir of [...shared, ...stale])
    mkdirSync(join(source, dir), { recursive: true });
  writeFileSync(join(source, 'history.jsonl'), '');
  const out = prepare();
  const home = join(homePath, '.codex');
  expect(out.readPaths).toEqual(shared.map((dir) => join(source, dir)));
  for (const dir of shared)
    expect(realpathSync(join(home, dir))).toBe(join(source, dir));
  for (const dir of [
    'thread-writer-locks',
    'cache',
    'tui-thread-reference-capabilities',
  ])
    expect(existsSync(join(home, dir))).toBe(false);
  expect(lstatSync(join(home, '.tmp')).isDirectory()).toBe(true);
  expect(out.writePaths).toEqual([join(source, 'sessions')]);
  expect(out.bindPaths).toBeUndefined();
});
