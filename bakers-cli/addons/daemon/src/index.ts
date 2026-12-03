import type { BbCommandHost, BbCommandPlugin } from '@bakers-build/core';
import type { Command } from 'commander';

const daemonCommandPlugin: BbCommandPlugin = {
  kind: 'command',
  name: 'daemon',
  describe:
    'install, remove or inspect the background service that starts autostart conductors',
  register(program: Command, _host: BbCommandHost): void {
    program.command('daemon').description(this.describe);
  },
};

export default daemonCommandPlugin;
