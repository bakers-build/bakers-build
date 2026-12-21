import { execFileSync } from 'node:child_process';
import {
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  rmSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { HookListener } from '@bakers-build/conductor/contract';
import { expect, it } from 'vitest';
import { preflight, projectRootOf } from '../src/index.js';
import { hooks, runtimes, scopes } from '../src/preset.js';

it('contributes an isolating runtime only at machine scope', () => {
  expect(scopes).toEqual(['machine']);
  const plugins = runtimes!([], {});
  expect(plugins).toHaveLength(1);
  expect(plugins[0]).toMatchObject({
    kind: 'runtime',
    id: 'sbx',
    isolates: true,
    boundary: 'microvm',
    environment: 'run',
    // Its credentials go in as sbx secrets, never from .bakers-sbx.env.
    runtimeEnvFile: false,
  });
  expect(runtimes!([], { shared: true })[0]?.shared).toBe(true);
  expect(runtimes!([], { prompt: 'Sandbox.' })[0]?.prompt).toBe('Sandbox.');
  expect(runtimes!([], {})[0]?.prompt).toBeUndefined();
});

it('declares allowHosts, memory, cpus, image, kits, kitArgs, maxSandboxes, prompt, secrets, shared, trimPageCache and warm as its only options, with the documented defaults', () => {
  const schema = JSON.parse(
    readFileSync(new URL('../options.schema.json', import.meta.url), 'utf8'),
  );
  expect(Object.keys(schema.properties).sort()).toEqual([
    'allowHosts',
    'cpus',
    'image',
    'kitArgs',
    'kits',
    'maxSandboxes',
    'memory',
    'network',
    'prompt',
    'secrets',
    'shared',
    'trimPageCache',
    'warm',
  ]);
  expect(schema.properties.memory.default).toBe('8g');
  expect(schema.properties.cpus.default).toBe(4);
  expect(schema.properties.trimPageCache.default).toBe(true);
  // maxSandboxes: computed from the host's RAM, so no static default.
  expect(schema.properties.maxSandboxes).not.toHaveProperty('default');
  expect(schema.properties.maxSandboxes.minimum).toBe(1);
  // warm: off when absent; an unknown key or maxAgeDays below 1 is rejected.
  const warm = schema.properties.warm;
  expect(warm).not.toHaveProperty('default');
  expect(warm.additionalProperties).toBe(false);
  expect(Object.keys(warm.properties).sort()).toEqual([
    'maxAgeDays',
    'profile',
  ]);
  expect(warm.properties.maxAgeDays).toMatchObject({
    type: 'integer',
    minimum: 1,
    default: 7,
  });
  expect(warm.properties.profile).toMatchObject({
    type: 'string',
    minLength: 1,
  });
});

it('reports a host without Linux, KVM access, sbx or a usable daemon, with a fix', () => {
  const host = {
    platform: 'linux' as NodeJS.Platform,
    kvmAccess: () => true,
    sbx: () => '',
  };
  const failing = (verb: string) => (args: string[]) => {
    if (args[0] === verb) throw new Error('not logged in');
    return '';
  };
  expect(preflight(host)).toEqual({ ok: true });
  expect(preflight({ ...host, platform: 'darwin' })).toMatchObject({
    ok: false,
    cause: expect.stringMatching(/requires Linux with KVM/),
  });
  expect(preflight({ ...host, kvmAccess: () => false })).toMatchObject({
    ok: false,
    fix: expect.stringMatching(/group kvm/),
  });
  expect(preflight({ ...host, sbx: failing('version') })).toMatchObject({
    ok: false,
    fix: expect.stringMatching(/install sbx/),
  });
  expect(preflight({ ...host, sbx: failing('ls') })).toEqual({
    ok: false,
    cause: 'sbx ls failed: not logged in',
    fix: expect.stringMatching(
      /sbx login.*sbx daemon start --detach.*gnome-keyring-daemon --replace --unlock/,
    ),
  });
});

it('offers that check to `bakers runner check`', () => {
  expect(runtimes!([], {})[0]?.preflight).toBeTypeOf('function');
});

it('fails the check for a listed agent sandbox without node, naming it', () => {
  const probed: string[] = [];
  const ls = JSON.stringify([{ name: 'bb-1-yf-6', status: 'running' }]);
  const host = {
    platform: 'linux' as NodeJS.Platform,
    kvmAccess: () => true,
    sandboxes: () => ['bb-1-yf-6', 'bb-1-gone'],
    sbx: (args: string[]) => {
      if (args[0] === 'ls') return ls;
      if (args[0] === 'exec') {
        probed.push(args[1] as string);
        throw new Error('exit status 1');
      }
      return '';
    },
  };
  expect(preflight(host)).toEqual({
    ok: false,
    cause:
      'sandbox bb-1-yf-6 has no node, which the agent launch needs; add a Node kit to kits and remove it with `sbx rm bb-1-yf-6`',
    fix: expect.stringMatching(/Node kit/),
  });
  // A recorded sandbox sbx no longer lists is not probed.
  expect(probed).toEqual(['bb-1-yf-6']);
  expect(
    preflight({
      ...host,
      sbx: (args) => (args[0] === 'ls' ? ls : ''),
    }),
  ).toEqual({ ok: true });
});

it('leaves a stopped sandbox alone: probing it would start it outside maxSandboxes', () => {
  const calls: string[][] = [];
  expect(
    preflight({
      platform: 'linux',
      kvmAccess: () => true,
      sandboxes: () => ['bb-1-yf-6'],
      sbx: (args) => {
        calls.push(args);
        if (args[0] !== 'ls') return '';
        return args.includes('--json')
          ? JSON.stringify([{ name: 'bb-1-yf-6', status: 'stopped' }])
          : 'bb-1-yf-6   claude   stopped';
      },
    }),
  ).toEqual({ ok: true });
  expect(calls.filter(([verb]) => verb === 'exec')).toEqual([]);
});

it('contributes the port exposure listeners', () => {
  const [listener] = hooks!([], {}) as HookListener[];
  expect(listener?.id).toBe('runtime-sbx');
  expect(listener?.expose_port).toBeTypeOf('function');
  expect(listener?.unexpose_port).toBeTypeOf('function');
});

it('roots a linked worktree at its main clone, so both share one warm template', () => {
  const tmp = mkdtempSync(join(tmpdir(), 'sbx-root-'));
  try {
    const main = join(tmp, 'main');
    const git = (...args: string[]) =>
      execFileSync('git', args, { cwd: main, stdio: 'pipe' });
    mkdirSync(join(main, '.bakers'), { recursive: true });
    git('init', '-q');
    git(
      '-c',
      'user.name=t',
      '-c',
      'user.email=t@t',
      'commit',
      '-q',
      '--allow-empty',
      '-m',
      'i',
    );
    git('worktree', 'add', '-q', join(tmp, 'wt'));
    mkdirSync(join(tmp, 'wt', '.bakers'));
    const root = realpathSync(main);
    expect(projectRootOf(join(main, '.bakers', 'config.js'))).toBe(root);
    expect(projectRootOf(join(tmp, 'wt', '.bakers', 'config.js'))).toBe(root);
    expect(projectRootOf(join(tmp, 'config.js'))).toBeUndefined();
  } finally {
    rmSync(tmp, { recursive: true, force: true });
  }
});
