import { execFile } from 'node:child_process';
import { homedir } from 'node:os';
import { promisify } from 'node:util';
import {
  daemonStatePath,
  machineRemote,
  readDaemonState,
} from '@bakers-build/conductor';
import { type BbCommandHost, readMachineContext } from '@bakers-build/core';
import type { DaemonDeps } from './install.js';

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
          'this machine has no machine id, so its conductors cannot be told apart; run: bakers config init --scope machine',
        );
      return id;
    },
  };
}
