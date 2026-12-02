import { execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createRunClone } from '@bakers-build/core';
import { afterEach, expect, it } from 'vitest';
import { dockerRuntime } from '../src/backend.js';

const roots: string[] = [];
afterEach(() => {
  for (const root of roots.splice(0))
    rmSync(root, { recursive: true, force: true });
});
function fixture(options = {}) {
  const root = mkdtempSync(join(tmpdir(), 'bb-docker-neutral-'));
  roots.push(root);
  const ws = join(root, 'tree'),
    common = join(root, 'main/.git');
  const calls: string[][] = [];
  for (const path of [
    join(root, 'main'),
    join(root, 'plugins'),
    join(root, 'transcripts'),
  ])
    mkdirSync(path, { recursive: true });
  const git = (...args: string[]) =>
    execFileSync('git', args, {
      cwd: join(root, 'main'),
      env: {
        ...process.env,
        GIT_CONFIG_GLOBAL: '/dev/null',
        GIT_CONFIG_NOSYSTEM: '1',
        GIT_AUTHOR_NAME: 'test',
        GIT_AUTHOR_EMAIL: 'test@example.com',
        GIT_COMMITTER_NAME: 'test',
        GIT_COMMITTER_EMAIL: 'test@example.com',
      },
      stdio: 'pipe',
    });
  git('init', '-q', '-b', 'main');
  git('commit', '-q', '--allow-empty', '-m', 'base');
  git('branch', 'ticket');
  const { gitDir } = createRunClone({
    parent: join(root, 'main'),
    workspace: ws,
    gitDir: join(root, 'storage/run.git'),
    branch: 'ticket',
  });
  const runtime = dockerRuntime(options, {
    exec: async (file, args) => {
      calls.push([file, ...args]);
      if (file === 'git')
        return { stdout: execFileSync(file, args, { encoding: 'utf8' }) };
      if (args[0] === 'image') throw new Error('missing image');
      if (args[0] === 'network' && args.includes('--format'))
        return { stdout: '172.20.0.1' };
      if (args.includes('{{range .IPAM.Config}}{{.Gateway}}{{end}}'))
        return { stdout: '172.20.0.1' };
      return { stdout: '' };
    },
    env: {
      XDG_CACHE_HOME: join(root, 'cache'),
      HOME: join(root, 'home'),
    },
    logger: { info() {}, warn() {}, error() {}, debug() {} },
    cliRoot: '/opt/cli',
    packageDir: '/pkg',
    version: 'v1',
  });
  const metadata = {
    installCommand: 'install-generic-agent',
    secrets: { MODEL_TOKEN: 'secret' },
    modelApi: {
      target: 'https://api.example',
      baseUrlEnv: 'MODEL_URL',
      keyEnv: 'MODEL_KEY',
      auth: { MODEL_TOKEN: { set: { authorization: 'Bearer {value}' } } },
      credentialHint: 'set MODEL_TOKEN',
    },
  };
  const run = { uuid: 'neutral-run', id: 1 };
  return { root, ws, common, gitDir, calls, runtime, metadata, run };
}

it('uses neutral installation and prepared paths without an agent-specific adapter', async () => {
  const f = fixture();
  expect(f.runtime.prepareRun).toBeTypeOf('function');
  const context = await f.runtime.prepareRun!(f.run, f.metadata);
  const out = await f.runtime.wrap({
    command: 'generic-agent',
    env: { ...context.env, AGENT_DIR: join(context.homePath, '.agent') },
    workspacePath: f.ws,
    run: f.run,
    harness: 'generic',
    ...f.metadata,
    ...context,
    readPaths: [join(f.root, 'plugins')],
    writePaths: [join(f.root, 'transcripts')],
  });
  expect(out.command).toContain(`${context.homePath}:${context.homePath}`);
  expect(out.command).toContain(
    `${join(f.root, 'plugins')}:${join(f.root, 'plugins')}:ro`,
  );
  expect(out.command).toContain(
    `${join(f.root, 'transcripts')}:${join(f.root, 'transcripts')}`,
  );
  expect(out.env.MODEL_TOKEN).toBe('secret');
  expect(out.command).not.toContain('secret');
  expect(
    f.calls.some((args) =>
      args.includes('AGENT_INSTALL=install-generic-agent'),
    ),
  ).toBe(true);
});

it('prepares only a placeholder credential in allowlist mode', async () => {
  const f = fixture({ network: 'allowlist' });
  expect(f.runtime.prepareRun).toBeTypeOf('function');
  const context = await f.runtime.prepareRun!(f.run, f.metadata);
  expect(context.env).toEqual({ MODEL_KEY: 'bb-runtime-placeholder' });
  expect(JSON.stringify(context)).not.toContain('secret');
});

it('checks an operator image without requiring installation or model API metadata', async () => {
  const f = fixture({ image: 'operator-image' });
  expect(f.runtime.prepareRun).toBeTypeOf('function');
  const context = await f.runtime.prepareRun!(f.run, {});
  // Missing operator images must fail without an automatic build.
  const depsExec = f.calls;
  await expect(
    f.runtime.wrap({
      command: 'true',
      env: {},
      workspacePath: f.ws,
      run: f.run,
      harness: 'generic',
      ...context,
    }),
  ).rejects.toThrow(/image operator-image is not available/);
  expect(depsExec.some((args) => args[1] === 'build')).toBe(false);
});

it('refuses prepared grants that reopen the run Git directory or the host home', async () => {
  const f = fixture();
  const context = await f.runtime.prepareRun!(f.run, f.metadata);
  const input = {
    command: 'true',
    env: {},
    workspacePath: f.ws,
    gitDir: f.gitDir,
    run: f.run,
    harness: 'generic',
    ...f.metadata,
    ...context,
  };
  await expect(
    f.runtime.wrap({ ...input, writePaths: [f.gitDir] }),
  ).rejects.toThrow(/protected/);
  await expect(
    f.runtime.wrap({ ...input, writePaths: [join(context.homePath, '..')] }),
  ).rejects.toThrow(/protected/);
  await expect(
    f.runtime.wrap({
      ...input,
      readPaths: [join(f.root, 'plugins')],
      writePaths: [join(f.root, 'plugins')],
    }),
  ).rejects.toThrow(/protected/);
  await expect(
    f.runtime.wrap({ ...input, readPaths: [f.root] }),
  ).rejects.toThrow(/broad/);
});

it('mounts a shared host file read-write over its target, after the run home', async () => {
  const f = fixture();
  const context = await f.runtime.prepareRun!(f.run, f.metadata);
  const source = join(f.root, 'login.json');
  const target = join(context.homePath, '.claude/.credentials.json');
  writeFileSync(source, '{}');
  const out = await f.runtime.wrap({
    command: 'true',
    env: {},
    workspacePath: f.ws,
    run: f.run,
    harness: 'generic',
    ...f.metadata,
    ...context,
    bindPaths: [{ source, target }],
  });
  const home = out.command.indexOf(`${context.homePath}:${context.homePath}`);
  const shared = out.command.indexOf(`${source}:${target}`);
  expect(home).toBeGreaterThan(-1);
  expect(shared).toBeGreaterThan(home);
  expect(out.command).not.toContain(`${source}:${target}:ro`);
});

it('refuses a shared file targeted outside the run home or sourced from a protected path', async () => {
  const f = fixture();
  const context = await f.runtime.prepareRun!(f.run, f.metadata);
  const source = join(f.root, 'login.json');
  writeFileSync(source, '{}');
  const input = {
    command: 'true',
    env: {},
    workspacePath: f.ws,
    gitDir: f.gitDir,
    run: f.run,
    harness: 'generic',
    ...f.metadata,
    ...context,
  };
  await expect(
    f.runtime.wrap({
      ...input,
      bindPaths: [{ source, target: join(f.ws, 'login.json') }],
    }),
  ).rejects.toThrow(/outside the run home/);
  await expect(
    f.runtime.wrap({
      ...input,
      bindPaths: [{ source: f.gitDir, target: join(context.homePath, 'g') }],
    }),
  ).rejects.toThrow(/protected/);
});
