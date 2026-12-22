import { execFile } from 'node:child_process';
import { homedir } from 'node:os';
import { promisify } from 'node:util';
import {
  classify,
  daemonStatePath,
  machineRemote,
  readDaemonState,
  spawnDetachedConductor,
} from '@bakers-build/conductor';
import {
  type BbCommandHost,
  readCliVersion,
  readMachineContext,
} from '@bakers-build/core';
import { startAddons } from './addons.js';
import type { DaemonDeps } from './install.js';
import type { RunDeps } from './run.js';

/** The real machine: service managers, this process's env and the machine connection. */
export function nodeDaemonDeps(host?: BbCommandHost): DaemonDeps {
  return {
    platform: process.platform,
    exec: async (file, args) => {
      await promisify(execFile)(file, args);
    },
    home: homedir(),
    env: process.env,
    uid: process.getuid?.() ?? 0,
    // The running bakers entry script; it carries its own shebang.
    bakersBin: process.argv[1] ?? 'bakers',
    statePath: daemonStatePath(),
    daemonState: () => readDaemonState(),
    conductors: async () => (await machineRemote(host)).listConductors('me'),
    hostKey: async () => {
      const id = (await readMachineContext()).machine_id;
      if (!id)
        throw new Error(
          'this machine has no machine id, so its runners cannot be told apart; run: bakers config init --scope machine',
        );
      return id;
    },
  };
}

/** The real loop: this process, its timers and signals, and detached conductors. */
export function nodeRunDeps(host?: BbCommandHost): RunDeps {
  const d = nodeDaemonDeps(host);
  return {
    statePath: d.statePath,
    remote: () => machineRemote(host),
    hostKey: d.hostKey,
    startAddons: () =>
      startAddons(host?.resolveBases ?? [import.meta.url], (line) =>
        console.log(line),
      ),
    spawn: spawnDetachedConductor,
    running: (row, hostKey) => classify(row, hostKey) !== 'offline',
    readVersion: () => readCliVersion(),
    now: Date.now,
    setTimer: (fn, ms) => {
      const t = setTimeout(fn, ms);
      return () => clearTimeout(t);
    },
    onSignal: (signal, fn) => {
      process.on(signal, fn);
    },
    exit: (code) => process.exit(code),
    log: (msg) => console.log(msg),
    pid: process.pid,
    execPath: process.execPath,
    env: process.env,
  };
}
