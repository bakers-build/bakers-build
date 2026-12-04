import type { Preset } from '@bakers-build/conductor/contract';
import type { BbPreset } from '@bakers-build/core';
import { DAEMON_TOOL_DEFINITIONS } from './tool-definitions.js';

export const commands: BbPreset['commands'] = (acc) => [
  ...acc,
  {
    name: 'daemon',
    plugin: '@bakers-build/addon-daemon',
    describe:
      'install, remove or inspect the background service that starts autostart conductors',
  },
];

export const scopes: BbPreset['scopes'] = ['machine'];

// Served by this machine's conductors to every run.
export const tools: Preset['tools'] = {
  contract: 1,
  tools: DAEMON_TOOL_DEFINITIONS,
  handlers: (options) => import('./tools.js').then((m) => m.toolsFor(options)),
};
