import type { BbPreset } from '@bakers-build/core';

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
