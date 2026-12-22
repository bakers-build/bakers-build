import type { BbPreset } from '@bakers-build/core';

export const commands: BbPreset['commands'] = (acc) => [
  ...acc,
  {
    name: 'vpn-sync',
    plugin: '@bakers-build/addon-tailnet-sync',
    describe: "keep a workspace's own Headscale in step with bakers.build",
  },
];
