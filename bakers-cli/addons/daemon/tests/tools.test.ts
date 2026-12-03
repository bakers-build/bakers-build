import { describe, expect, it } from 'vitest';
import type { DaemonDeps } from '../src/install.js';
import { tools } from '../src/preset.js';
import { daemonTools } from '../src/tools.js';

const deps = (platform: NodeJS.Platform): DaemonDeps => ({
  platform,
  exec: async () => {},
  home: '/nowhere',
  env: {},
  uid: 0,
  bakersBin: 'bakers',
  statePath: '/nowhere/daemon.json',
  daemonState: () => 'running',
  conductors: async () => [],
  hostKey: async () => 'host-a',
});

describe('daemon tools', () => {
  it('defines a handler for every tool', () => {
    expect(Object.keys(daemonTools(() => deps('linux'))).sort()).toEqual(
      Object.keys(tools?.tools ?? {}).sort(),
    );
  });

  it('daemon_status answers the status as JSON', async () => {
    const out = await daemonTools(() => deps('linux')).daemon_status!(
      {} as never,
    );
    expect(JSON.parse((out as { text: string }).text)).toEqual({
      installed: false,
      running: true,
      unit: '/nowhere/.config/systemd/user/bakers-daemon.service',
      conductors: [],
    });
  });

  it('the handlers error on an unsupported platform', async () => {
    await expect(
      daemonTools(() => deps('win32')).daemon_status!({} as never),
    ).rejects.toThrow(/Linux.*macOS/);
  });
});
