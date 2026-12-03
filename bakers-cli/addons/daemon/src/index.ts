import type { BbCommandHost, BbCommandPlugin } from '@bakers-build/core';
import type { Command } from 'commander';

const describe =
  'install, remove or inspect the background service that starts autostart conductors';

const daemonCommandPlugin: BbCommandPlugin = {
  kind: 'command',
  name: 'daemon',
  describe,
  register(program: Command, _host: BbCommandHost): void {
    program.command('daemon').description(describe);
  },
};

export default daemonCommandPlugin;
