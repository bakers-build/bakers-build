import {
  chmodSync,
  existsSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { type RunHomeLayout, stageHome } from '../../src/contract.js';

let root: string;
let source: string;
let homePath: string;
let home: string;
beforeEach(() => {
  root = realpathSync(mkdtempSync(join(tmpdir(), 'bb-run-home-')));
  source = join(root, 'host');
  homePath = join(root, 'private');
  home = join(homePath, '.agent');
  mkdirSync(source);
  mkdirSync(homePath);
});
afterEach(() => {
  vi.unstubAllEnvs();
  rmSync(root, { recursive: true, force: true });
});

const stage = (
  layout: Partial<RunHomeLayout> = {},
  given: {
    env?: Record<string, string>;
    secrets?: Record<string, string>;
  } = {},
) =>
  stageHome(
    { homePath, workspacePath: '/w/tree', env: {}, ...given },
    { source, home: '.agent', ...layout },
  );

it('creates the home and names it in the env', () => {
  expect(stage({ homeEnv: 'AGENT_HOME' })).toEqual({
    env: { AGENT_HOME: home },
    readPaths: [],
    writePaths: [],
  });
  expect(lstatSync(home).isDirectory()).toBe(true);
});

it('copies files and folders, a symlinked source as a real copy', () => {
  mkdirSync(join(root, 'dotfiles'));
  writeFileSync(join(root, 'dotfiles', 'a.toml'), 'host');
  symlinkSync(join(root, 'dotfiles', 'a.toml'), join(source, 'a.toml'));
  symlinkSync(join(root, 'dotfiles'), join(source, 'rules'));
  const out = stage({ copy: ['a.toml', 'rules', 'missing'] });
  for (const name of ['a.toml', 'rules/a.toml']) {
    expect(lstatSync(join(home, name)).isFile()).toBe(true);
    writeFileSync(join(home, name), 'run');
  }
  expect(lstatSync(join(home, 'rules')).isDirectory()).toBe(true);
  expect(readFileSync(join(root, 'dotfiles', 'a.toml'), 'utf8')).toBe('host');
  expect(existsSync(join(home, 'missing'))).toBe(false);
  expect(out.readPaths).toEqual([]);
});

it('links shared folders and lists them as read paths', () => {
  mkdirSync(join(source, '.tmp', 'plugins'), { recursive: true });
  const out = stage({ share: ['.tmp/plugins', 'missing'] });
  expect(realpathSync(join(home, '.tmp', 'plugins'))).toBe(
    join(source, '.tmp', 'plugins'),
  );
  expect(lstatSync(join(home, '.tmp')).isDirectory()).toBe(true);
  expect(existsSync(join(home, 'missing'))).toBe(false);
  expect(out.readPaths).toEqual([join(source, '.tmp', 'plugins')]);
  expect(out.writePaths).toEqual([]);
});

it('keeps transcripts on the host, in a folder it creates there', () => {
  const out = stage({ persist: ['projects/-w-tree'] });
  const transcripts = join(source, 'projects', '-w-tree');
  writeFileSync(join(home, 'projects', '-w-tree', 'run.jsonl'), '{}');
  expect(readFileSync(join(transcripts, 'run.jsonl'), 'utf8')).toBe('{}');
  expect(out.writePaths).toEqual([transcripts]);
  expect(out.readPaths).toEqual([]);
});

it('forwards the named secrets, never over a name the run env sets', () => {
  vi.stubEnv('SHELL_KEY', 'shell');
  const out = stage(
    { secrets: ['FREE_KEY', 'SET_KEY', 'EMPTY_KEY', 'SHELL_KEY'] },
    {
      env: { SET_KEY: 'run', EMPTY_KEY: '' },
      secrets: {
        FREE_KEY: 'host-free',
        SET_KEY: 'host-set',
        EMPTY_KEY: 'host-empty',
        UNNAMED_KEY: 'host-unnamed',
      },
    },
  );
  // An empty value in the run env counts as not set.
  expect(out.env).toEqual({ FREE_KEY: 'host-free', EMPTY_KEY: 'host-empty' });
});

it('binds a shared login to the real host file and never copies it', () => {
  const host = join(root, 'host-login.json');
  writeFileSync(host, '{"token":"login"}', { mode: 0o644 });
  mkdirSync(join(source, 'credentials'));
  symlinkSync(host, join(source, 'credentials', 'auth.json'));
  const out = stage({ sharedLogins: ['credentials/auth.json'] });
  const login = join(home, 'credentials', 'auth.json');
  expect(out.bindPaths).toEqual([{ source: host, target: login }]);
  expect(lstatSync(login).isFile()).toBe(true);
  expect(lstatSync(login).mode & 0o777).toBe(0o600);
  expect(readFileSync(login, 'utf8')).toBe('');
  expect(readFileSync(host, 'utf8')).toBe('{"token":"login"}');
});

it('binds nothing when the host has no login file', () => {
  const out = stage({ sharedLogins: ['auth.json'] });
  expect(out).not.toHaveProperty('bindPaths');
  expect(existsSync(join(home, 'auth.json'))).toBe(false);
});

it('creates a folder with its stated mode before anything is put in it', () => {
  mkdirSync(join(source, 'credentials'));
  writeFileSync(join(source, 'credentials', 'auth.json'), '{}');
  mkdirSync(join(source, 'rules'));
  writeFileSync(join(source, 'rules', 'a.md'), 'rule');
  stage({
    dirs: { credentials: 0o700, rules: 0o700, 'empty/inner': 0o700 },
    copy: ['rules/a.md'],
    sharedLogins: ['credentials/auth.json'],
  });
  for (const name of ['credentials', 'rules', 'empty/inner'])
    expect(lstatSync(join(home, name)).mode & 0o777).toBe(0o700);
  expect(existsSync(join(home, 'credentials', 'auth.json'))).toBe(true);
  expect(readFileSync(join(home, 'rules', 'a.md'), 'utf8')).toBe('rule');
});

it('gives an existing folder its stated mode, whatever the umask', () => {
  mkdirSync(join(home, 'credentials'), { recursive: true });
  chmodSync(join(home, 'credentials'), 0o755);
  const umask = process.umask(0o027);
  try {
    stage({ dirs: { credentials: 0o700, shared: 0o770 } });
  } finally {
    process.umask(umask);
  }
  expect(lstatSync(join(home, 'credentials')).mode & 0o777).toBe(0o700);
  expect(lstatSync(join(home, 'shared')).mode & 0o777).toBe(0o770);
});
