import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { Command } from 'commander';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { registerDaemon } from '../src/index.js';
import type { DaemonDeps } from '../src/install.js';
import type { RunDeps } from '../src/run.js';

describe('bakers daemon', () => {
  let root: string;
  let calls: string[][];
  const deps = (platform: NodeJS.Platform): DaemonDeps => ({
    platform,
    exec: async (file, args) => {
      calls.push([file, ...args]);
    },
    home: join(root, 'home'),
    env: {},
    uid: 0,
    bakersBin: '/bin/bakers',
    statePath: join(root, 'daemon.json'),
    daemonState: () => 'none',
    conductors: async () => [],
    hostKey: async () => '',
  });
  let exits: number[];
  const runDeps = (): RunDeps =>
    ({
      statePath: join(root, 'daemon.json'),
      remote: async () => {
        throw new Error('not logged in');
      },
      log: () => {},
      exit: (code: number) => {
        exits.push(code);
      },
    }) as unknown as RunDeps;
  const run = async (platform: NodeJS.Platform, sub: string) => {
    const program = new Command();
    registerDaemon(program, () => deps(platform), runDeps);
    await program.parseAsync(['node', 'bakers', 'daemon', sub]);
  };

  beforeEach(() => {
    root = mkdtempSync(join(tmpdir(), 'bakers-daemon-cli-'));
    calls = [];
    exits = [];
  });

  afterEach(() => {
    rmSync(root, { recursive: true, force: true });
    vi.restoreAllMocks();
    process.exitCode = undefined;
  });

  it('install runs the service manager and prints the status and the linger hint', async () => {
    const log = vi.spyOn(console, 'log').mockImplementation(() => {});
    await run('linux', 'install');
    expect(calls.at(-1)).toEqual([
      'systemctl',
      '--user',
      'restart',
      'bakers-daemon.service',
    ]);
    const out = log.mock.calls.join('\n');
    expect(out).toContain('installed: yes');
    expect(out).toContain('loginctl enable-linger $USER');
  });

  it('exits non-zero with the reason on an unsupported platform', async () => {
    const err = vi.spyOn(console, 'error').mockImplementation(() => {});
    await run('win32', 'status');
    expect(process.exitCode).toBe(1);
    expect(err.mock.calls[0]?.[0]).toMatch(/Linux.*macOS/);
  });

  it('run exits 1 without a machine login', async () => {
    await run('linux', 'run');
    expect(exits).toEqual([1]);
  });
});
