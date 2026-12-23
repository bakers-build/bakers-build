import type { Preset } from '@bakers-build/conductor/contract';
import { type TailscaleOptions, tailscaleHook } from './index.js';

export const scopes: Preset['scopes'] = ['machine'];
export const commands: Preset['commands'] = (acc) => [
  ...acc,
  {
    name: 'tailscale',
    plugin: '@bakers-build/addon-tailscale/command',
    describe: "the workspace's private network",
  },
];
export const hooks: Preset['hooks'] = (acc, options) => [
  ...acc,
  tailscaleHook(options as TailscaleOptions),
];
