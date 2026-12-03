import type { BbCommandHost, BbCommandPlugin } from '@bakers-build/core';
import type { Command } from 'commander';
import { nodeDaemonDeps } from './deps-node.js';
import {
  type DaemonDeps,
  type DaemonStatus,
  install,
  status,
  uninstall,
} from './install.js';

const describe =
  'install, remove or inspect the background service that starts autostart conductors';

function print(s: DaemonStatus): void {
  console.log(`installed: ${s.installed ? 'yes' : 'no'} (${s.unit})`);
  console.log(`running: ${s.running ? 'yes' : 'no'}`);
  if (s.error) console.log(`conductors: unknown (${s.error})`);
  else if (s.conductors.length === 0)
    console.log('conductors: none with autostart on this machine');
  else
    for (const c of s.conductors)
      console.log(`${c.label}\t${c.project}\t${c.workspace_root}\t${c.id}`);
  if (s.hint) console.log(s.hint);
}

/** `bakers daemon install|uninstall|status`. */
export function registerDaemon(program: Command, deps: () => DaemonDeps): void {
  const daemon = program.command('daemon').description(describe);
  const action =
    (run: (d: DaemonDeps) => Promise<DaemonStatus>) => async () => {
      try {
        print(await run(deps()));
      } catch (err) {
        console.error(err instanceof Error ? err.message : String(err));
        process.exitCode = 1;
      }
    };
  daemon
    .command('install')
    .description('install and start the daemon as a user service')
    .action(action(install));
  daemon
    .command('uninstall')
    .description('stop and remove the daemon; conductors keep running')
    .action(action(uninstall));
  daemon
    .command('status')
    .description(
      'whether the daemon is installed and running, and what it starts',
    )
    .action(action((d) => status(d)));
}

const daemonCommandPlugin: BbCommandPlugin = {
  kind: 'command',
  name: 'daemon',
  describe,
  register(program: Command, host: BbCommandHost): void {
    registerDaemon(program, () => nodeDaemonDeps(host));
  },
};

export default daemonCommandPlugin;
