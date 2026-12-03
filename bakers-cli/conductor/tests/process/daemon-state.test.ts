import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
  daemonStatePath,
  readDaemonState,
} from '../../src/process/daemon-state.js';

describe('readDaemonState', () => {
  let home: string;
  const originalHome = process.env.BAKERS_HOME;

  beforeEach(() => {
    home = mkdtempSync(join(tmpdir(), 'bakers-daemon-state-'));
    process.env.BAKERS_HOME = join(home, '.bakers');
    mkdirSync(process.env.BAKERS_HOME);
  });

  afterEach(() => {
    rmSync(home, { recursive: true, force: true });
    if (originalHome === undefined) delete process.env.BAKERS_HOME;
    else process.env.BAKERS_HOME = originalHome;
  });

  const write = (state: unknown) =>
    writeFileSync(daemonStatePath(), JSON.stringify(state));

  it('is none without a state file', () => {
    expect(daemonStatePath()).toBe(join(home, '.bakers', 'daemon.json'));
    expect(readDaemonState()).toBe('none');
  });

  it('is none for an unreadable or not-installed file', () => {
    writeFileSync(daemonStatePath(), '{not json');
    expect(readDaemonState()).toBe('none');
    write({ installed: false, pid: process.pid, last_exit: null });
    expect(readDaemonState(() => true)).toBe('none');
  });

  it('is installed with a dead or absent pid', () => {
    write({ installed: true, pid: 4242, last_exit: 'shutdown' });
    expect(readDaemonState(() => false)).toBe('installed');
    write({ installed: true, pid: null, last_exit: null });
    expect(readDaemonState(() => true)).toBe('installed');
  });

  it('is running with a live pid', () => {
    write({ installed: true, pid: process.pid, last_exit: null });
    expect(readDaemonState()).toBe('running');
  });
});
