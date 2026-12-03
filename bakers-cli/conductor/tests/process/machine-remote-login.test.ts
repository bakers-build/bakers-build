import { describe, expect, it, vi } from 'vitest';
import { machineRemote } from '../../src/process/machine-remote.js';

vi.mock('@bakers-build/core', async (orig) => ({
  ...(await orig<typeof import('@bakers-build/core')>()),
  loadBbConnectionBootstrap: async () => ({
    site: { base_url: 'https://bakers.example' },
    plugins: [],
  }),
}));
vi.mock('dropsh', async (orig) => ({
  ...(await orig<typeof import('dropsh')>()),
  authStatus: async () => ({ loggedIn: false }),
}));

describe('machineRemote login', () => {
  it('refuses with the login hint when the connection is not logged in', async () => {
    await expect(machineRemote()).rejects.toThrow(
      /not logged in against https:\/\/bakers\.example.*bakers auth login/,
    );
  });
});
