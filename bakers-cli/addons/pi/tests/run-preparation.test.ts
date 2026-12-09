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
import { PiAgent } from '../src/index.js';
import { preparePiRun } from '../src/run.js';

let root: string;
let source: string;
let homePath: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-pi-run-'));
  source = join(root, '.pi', 'agent');
  homePath = join(root, 'private');
  mkdirSync(join(source, 'extensions'), { recursive: true });
  mkdirSync(join(source, 'sessions'));
  mkdirSync(homePath);
  writeFileSync(join(source, 'settings.json'), '{"theme":"dark"}');
  writeFileSync(join(source, 'models.json'), '{}');
  writeFileSync(join(source, 'auth.json'), '{"anthropic":{}}', { mode: 0o600 });
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

const prepare = (
  env: Record<string, string> = {},
  hostEnv: Record<string, string> = {},
) => preparePiRun({ homePath, workspacePath: '/w/tree', env }, source, hostEnv);

it('builds a private agent dir with copied settings and read-only extensions', () => {
  const out = prepare();
  const home = join(homePath, '.pi', 'agent');
  expect(out.env.PI_CODING_AGENT_DIR).toBe(home);
  for (const name of ['settings.json', 'models.json']) {
    expect(readFileSync(join(home, name), 'utf8')).toBe(
      readFileSync(join(source, name), 'utf8'),
    );
    expect(lstatSync(join(home, name)).isSymbolicLink()).toBe(false);
  }
  expect(realpathSync(join(home, 'extensions'))).toBe(
    join(source, 'extensions'),
  );
  expect(out.readPaths).toEqual([join(source, 'extensions')]);
  // Transcripts are pinned into the worktree with --session-dir.
  expect(out.writePaths).toEqual([]);
});

it('takes the source dir from the run env PI_CODING_AGENT_DIR', () => {
  const other = join(root, 'other');
  mkdirSync(other);
  writeFileSync(join(other, 'settings.json'), '{"theme":"light"}');
  const out = prepare({ PI_CODING_AGENT_DIR: other });
  expect(
    readFileSync(
      join(out.env.PI_CODING_AGENT_DIR as string, 'settings.json'),
      'utf8',
    ),
  ).toBe('{"theme":"light"}');
});

it('shares the single host login file, never a copy', () => {
  const out = prepare();
  const login = join(homePath, '.pi', 'agent', 'auth.json');
  expect(readFileSync(login, 'utf8')).toBe('');
  expect(out.bindPaths).toEqual([
    { source: join(source, 'auth.json'), target: login },
  ]);
});

it('lets a run or host API key win over the stored login', () => {
  const run = prepare({ OPENAI_API_KEY: 'run' });
  expect(run.bindPaths).toBeUndefined();
  rmSync(homePath, { recursive: true });
  mkdirSync(homePath);
  const host = prepare({}, { ANTHROPIC_API_KEY: 'host' });
  expect(host.bindPaths).toBeUndefined();
  expect(host.env.ANTHROPIC_API_KEY).toBe('host');
});

it('PiAgent.prepareRun prepares from its home, with the secrets it declares', () => {
  const agent = new PiAgent({}, root);
  expect(agent.secretEnv).toContain('ANTHROPIC_API_KEY');
  const out = agent.prepareRun({ homePath, workspacePath: '/w', env: {} });
  expect(out.env.PI_CODING_AGENT_DIR).toBe(join(homePath, '.pi', 'agent'));
  expect(out.readPaths).toEqual([join(source, 'extensions')]);
});
