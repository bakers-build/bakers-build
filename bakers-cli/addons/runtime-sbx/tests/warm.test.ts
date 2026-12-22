import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  rmSync,
  utimesSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  lockWarm,
  profileCommand,
  readWarm,
  unlockWarm,
  warmDir,
  warmName,
  warmState,
  writeWarm,
} from '@bakers-build/addon-runtime-vm';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { SbxDeps } from '../src/backend.js';
import { archiveOf, templateOf, warmUp } from '../src/warm.js';

/** A path whose removal fails, as files the guest wrote as another user do; root included. */
const fault = vi.hoisted(() => ({ path: undefined as string | undefined }));
vi.mock('node:fs', async (importOriginal) => {
  const fs = await importOriginal<typeof import('node:fs')>();
  return {
    ...fs,
    rmSync: (
      path: Parameters<typeof fs.rmSync>[0],
      options?: Parameters<typeof fs.rmSync>[1],
    ) => {
      if (fault.path && String(path) === fault.path)
        throw Object.assign(
          new Error(`EACCES: permission denied, rmdir '${path}'`),
          { code: 'EACCES' },
        );
      fs.rmSync(path, options);
    },
  };
});

let root: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-warm-'));
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

const DAY = 86_400_000;

it('names a different template per project', () => {
  const a = warmName('Bakers Build', undefined, [], '/srv/p');
  const b = warmName('Kontor', undefined, [], '/srv/p');
  expect(a).toMatch(/^bakers-build-[0-9a-f]{8}$/);
  expect(b).toMatch(/^kontor-[0-9a-f]{8}$/);
  expect(templateOf(a)).toBe(`bakers-warm/${a}`);
  // A slug alone could collide: the hash covers the full name.
  expect(warmName('bakers build', undefined, [], '/srv/p')).not.toBe(a);
});

it('names another template when image or kits differ', () => {
  const base = warmName('bakers', undefined, [], '/srv/p');
  expect(warmName('bakers', 'my/image:1', [], '/srv/p')).not.toBe(base);
  expect(
    warmName('bakers', undefined, ['docker.io/sbx/node'], '/srv/p'),
  ).not.toBe(base);
});

it('names a different template for two projects with the same name', () => {
  // Project names are unique per workspace only; the host's cache and template store are shared.
  const a = warmName('Website', undefined, [], '/srv/a/website');
  expect(warmName('Website', undefined, [], '/srv/b/website')).not.toBe(a);
});

it('names another template when the warm profile differs', () => {
  const base = warmName('bakers', undefined, [], '/srv/bakers', 'recipe-test');
  expect(warmName('bakers', undefined, [], '/srv/bakers', 'deps')).not.toBe(
    base,
  );
});

it('tells a fresh, stale and absent template apart', () => {
  const now = 100 * DAY;
  const record = { template: 'bakers-warm/x', created: now - 2 * DAY };
  expect(warmState(undefined, true, undefined, now)).toBe('absent');
  expect(warmState(record, false, undefined, now)).toBe('absent');
  expect(warmState(record, true, undefined, now)).toBe('fresh');
  expect(warmState(record, true, 1, now)).toBe('stale');
  expect(
    warmState({ ...record, created: now - 8 * DAY }, true, undefined, now),
  ).toBe('stale');
});

it('keeps the record on the host per template name', () => {
  expect(readWarm(root, 'x-1')).toBeUndefined();
  writeWarm(root, 'x-1', { template: 'bakers-warm/x-1', created: 5 });
  expect(readWarm(root, 'x-1')).toEqual({
    template: 'bakers-warm/x-1',
    created: 5,
  });
  expect(readWarm(root, 'y-2')).toBeUndefined();
});

it('takes over the lock of a process that no longer runs', () => {
  const dir = join(root, 'warm-x');
  writeFileSync(`${dir}.lock`, '2147483646');
  expect(lockWarm(dir)).toBe(true);
});

it("gives a dead process's lock to one of two claims that both saw it dead", () => {
  const dir = join(root, 'warm-x');
  const DEAD_PID = 2147483646;
  const kill = process.kill.bind(process);
  // The other claim runs in full at the outer one's nth check of the dead holder.
  for (const nth of [1, 2]) {
    writeFileSync(`${dir}.lock`, String(DEAD_PID));
    let checks = 0;
    let other: boolean | undefined;
    const spy = vi.spyOn(process, 'kill').mockImplementation((pid, signal) => {
      if (pid === DEAD_PID && ++checks === nth) other = lockWarm(dir);
      return kill(pid, signal);
    });
    try {
      const outer = lockWarm(dir);
      // Undefined: the outer claim checked fewer than nth times.
      expect([outer, other]).toEqual(nth === 1 ? [false, true] : [true, false]);
    } finally {
      spy.mockRestore();
    }
    unlockWarm(dir);
  }
});

it('takes the lock although a claim died while taking it over', () => {
  const dir = join(root, 'warm-x');
  writeFileSync(`${dir}.lock`, '2147483646');
  writeFileSync(`${dir}.lock.takeover`, '');
  expect(lockWarm(dir)).toBe(false);
  const old = (Date.now() - 2 * 60_000) / 1000;
  utimesSync(`${dir}.lock.takeover`, old, old);
  // The first try clears the leftover, the next takes the lock.
  expect([lockWarm(dir), lockWarm(dir)]).toEqual([false, true]);
  expect(existsSync(`${dir}.lock.takeover`)).toBe(false);
});

it('skips a warm-up another process holds the lock for, and takes over a lock older than 3 h', () => {
  const dir = join(root, 'warm-x');
  expect(lockWarm(dir)).toBe(true);
  expect(lockWarm(dir)).toBe(false);
  const old = (Date.now() - 4 * 3_600_000) / 1000;
  utimesSync(`${dir}.lock`, old, old);
  expect(lockWarm(dir)).toBe(true);
  unlockWarm(dir);
  expect(existsSync(`${dir}.lock`)).toBe(false);
  writeFileSync(`${dir}.lock`, '');
  expect(lockWarm(dir)).toBe(false);
});

it('resolves the warm-up command from provision_up and the profile', () => {
  expect(profileCommand('make up', undefined)).toBe('make up');
  expect(profileCommand({ a: 'make a', b: { command: 'make b' } }, 'b')).toBe(
    'make b',
  );
  expect(profileCommand({ a: 'make a' }, 'a')).toBe('make a');
  // Several profiles and none named: nothing to warm.
  expect(
    profileCommand({ a: 'make a', b: 'make b' }, undefined),
  ).toBeUndefined();
  expect(profileCommand({ a: 'make a' }, 'missing')).toBeUndefined();
  expect(profileCommand(undefined, 'a')).toBeUndefined();
});

type Call = { file: string; args: string[]; env?: Record<string, string> };

/** A warm-up as the runtime starts it, with a fake exec; `fail` throws on the matching call. */
async function warmUpWith(
  fail?: (call: Call) => boolean,
  afterClone?: (src: string) => void,
  room = true,
) {
  const calls: Call[] = [];
  /** Slot steps, each with whether the template's lock was held and the calls made before. */
  const slot: Array<{ step: string; locked: boolean; after: number }> = [];
  const warnings: unknown[][] = [];
  const cachePath = join(root, 'cache');
  const exec: SbxDeps['exec'] = async (file, args, opts) => {
    const call = { file, args, ...(opts?.env ? { env: opts.env } : {}) };
    calls.push(call);
    if (fail?.(call)) throw new Error(`${file} ${args[0]} failed: boom`);
    // The clone and the archive exist on the host after their commands.
    if (file === 'git') {
      mkdirSync(args.at(-1) as string, { recursive: true });
      afterClone?.(args.at(-1) as string);
    }
    if (args.includes('sh') && String(args.at(-1)).endsWith('images.tar'))
      writeFileSync(args.at(-1) as string, 'images');
    return { stdout: '' };
  };
  const mark = (step: string) =>
    slot.push({
      step,
      locked: existsSync(`${warmDir(cachePath, 'bakers-1234abcd')}.lock`),
      after: calls.length,
    });
  const result = await warmUp({
    exec,
    claim: async () => {
      mark('claim');
      return room;
    },
    release: async () => {
      mark('release');
    },
    logger: {
      debug() {},
      info() {},
      warn: (...args: unknown[]) => {
        warnings.push(args);
      },
      error() {},
    },
    cachePath,
    name: 'bakers-1234abcd',
    sandbox: 'bb-x-warm-bakers-1234abcd',
    projectRoot: '/srv/project',
    command: 'bash .bakers/provision.sh recipe-test',
    createFlags: ['-m', '16g', '--cpus', '8', '-t', 'my/image', '--kit', 'k1'],
    allowHosts: ['ftp.drupal.org', 'api.example.com'],
    secretNames: ['API_TOKEN'],
  });
  return { result, calls, warnings, cachePath, slot };
}

it('warms up in a fresh sandbox that mounts only the warm directory', async () => {
  const { calls, cachePath } = await warmUpWith();
  const dir = warmDir(cachePath, 'bakers-1234abcd');
  const create = calls.find((c) => c.args[0] === 'create');
  expect(create?.args).toEqual([
    'create',
    '--static-mcp',
    'none',
    '--name',
    'bb-x-warm-bakers-1234abcd',
    '-m',
    '16g',
    '--cpus',
    '8',
    '-t',
    'my/image',
    '--kit',
    'k1',
    'claude',
    dir,
  ]);
  expect(
    calls.filter((c) => c.args[0] === 'policy').map((c) => c.args.at(-1)),
  ).toEqual(['ftp.drupal.org', 'api.example.com']);
});

it('runs only the configured provision_up profile, then saves images and template and removes the sandbox', async () => {
  const { result, calls, cachePath } = await warmUpWith();
  const name = 'bakers-1234abcd';
  const sandbox = 'bb-x-warm-bakers-1234abcd';
  const dir = warmDir(cachePath, name);
  const src = join(dir, 'src');
  expect(result).toBe('saved');
  const steps = calls.map((c) =>
    c.file === 'git' ? 'clone' : `${c.args[0]} ${c.args[1]}`,
  );
  // A leftover warm sandbox from a dead runner goes first.
  expect(steps).toEqual([
    'rm -f',
    'clone',
    'create --static-mcp',
    'policy allow',
    'policy allow',
    'exec -w',
    `exec ${sandbox}`,
    `exec ${sandbox}`,
    `stop ${sandbox}`,
    'template save',
    'rm -f',
  ]);
  expect(calls[1]?.args).toEqual([
    'clone',
    '-q',
    '--depth',
    '1',
    'file:///srv/project',
    src,
  ]);
  const provision = calls[5];
  expect(provision?.args).toEqual([
    'exec',
    '-w',
    src,
    '-e',
    'API_TOKEN',
    sandbox,
    'sh',
    '-c',
    'bash .bakers/provision.sh recipe-test',
  ]);
  // Secret placeholders only: no agent env, no real value.
  expect(provision?.env).toEqual({ API_TOKEN: 'bakers-sbx-API_TOKEN' });
  expect(calls[6]?.args.at(-1)).toBe(archiveOf(cachePath, name));
  expect(calls[6]?.args.join(' ')).toMatch(/docker save -o "\$1.tmp".*mv/);
  expect(calls[7]?.args.join(' ')).toMatch(/docker stop/);
  // sbx 0.51 refuses to save a running sandbox and prompts for the stop.
  expect(calls[8]?.args).toEqual(['stop', sandbox]);
  expect(calls[9]?.args).toEqual([
    'template',
    'save',
    sandbox,
    `bakers-warm/${name}`,
  ]);
  expect(existsSync(src)).toBe(false);
  expect(existsSync(`${dir}.lock`)).toBe(false);
  expect(readWarm(cachePath, name)?.template).toBe(`bakers-warm/${name}`);
});

it('warns on a failed warm-up, removes its sandbox and keeps the previous template record', async () => {
  const cachePath = join(root, 'cache');
  mkdirSync(cachePath, { recursive: true });
  writeWarm(cachePath, 'bakers-1234abcd', {
    template: 'bakers-warm/bakers-1234abcd',
    created: 5,
  });
  const { result, calls, warnings } = await warmUpWith(
    (c) => c.args[0] === 'exec' && c.args[1] === '-w',
  );
  expect(result).toBe('failed');
  expect(warnings[0]?.[1]).toMatch(/warm-up .* failed/);
  expect(JSON.stringify(warnings[0]?.[0])).toMatch(/boom/);
  expect(calls.at(-1)?.args).toEqual(['rm', '-f', 'bb-x-warm-bakers-1234abcd']);
  expect(calls.some((c) => c.args[0] === 'template')).toBe(false);
  expect(readWarm(cachePath, 'bakers-1234abcd')?.created).toBe(5);
  expect(existsSync(join(warmDir(cachePath, 'bakers-1234abcd'), 'src'))).toBe(
    false,
  );
  expect(existsSync(`${warmDir(cachePath, 'bakers-1234abcd')}.lock`)).toBe(
    false,
  );
});

it('does nothing while another process holds the warm-up lock', async () => {
  const cachePath = join(root, 'cache');
  mkdirSync(cachePath, { recursive: true });
  lockWarm(warmDir(cachePath, 'bakers-1234abcd'));
  const { result, calls, slot } = await warmUpWith();
  expect(result).toBe('locked');
  expect(calls).toEqual([]);
  // The slot is the holder's too: both warm-ups use the same sandbox name.
  expect(slot).toEqual([]);
});

it('holds its sandbox slot only while it holds the lock, from before the create until after the removal', async () => {
  const { calls, slot } = await warmUpWith();
  const created = calls.findIndex((c) => c.args[0] === 'create');
  expect(slot.map(({ step, locked }) => [step, locked])).toEqual([
    ['claim', true],
    ['release', true],
  ]);
  expect(slot[0]?.after).toBeLessThanOrEqual(created);
  expect(slot[1]?.after).toBe(calls.length);
});

it('creates no sandbox without a free slot and leaves the lock free', async () => {
  const { result, calls, cachePath } = await warmUpWith(
    undefined,
    undefined,
    false,
  );
  expect(result).toBe('full');
  expect(calls).toEqual([]);
  expect(existsSync(`${warmDir(cachePath, 'bakers-1234abcd')}.lock`)).toBe(
    false,
  );
});

it('reports a failed warm-up, never rejects, when its clone cannot be removed', async () => {
  try {
    const { result, cachePath } = await warmUpWith(undefined, (src) => {
      fault.path = src;
    });
    expect(result).toBe('failed');
    expect(existsSync(`${warmDir(cachePath, 'bakers-1234abcd')}.lock`)).toBe(
      false,
    );
  } finally {
    fault.path = undefined;
  }
});
