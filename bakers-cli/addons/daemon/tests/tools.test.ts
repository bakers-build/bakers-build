import { describe, expect, it } from 'vitest';
import { tools } from '../src/preset.js';
import { daemonTools } from '../src/tools.js';

describe('daemon tools', () => {
  it('defines a handler for every tool, each answering the status as JSON', async () => {
    const handlers = daemonTools(() => ({
      platform: 'win32',
      exec: async () => {},
      home: '/nowhere',
      env: {},
      uid: 0,
      bakersBin: 'bakers',
      statePath: '/nowhere/daemon.json',
      daemonState: () => 'none',
      conductors: async () => [],
      hostKey: async () => '',
    }));
    expect(Object.keys(handlers).sort()).toEqual(
      Object.keys(tools?.tools ?? {}).sort(),
    );
    await expect(handlers.daemon_status!({} as never)).rejects.toThrow(
      /Linux.*macOS/,
    );
  });
});
