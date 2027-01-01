import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { rotatingTokenServer } from '../../../core/tests/fixtures/rotating-token-server.js';
import { dispatchBbDropsh } from '../src/index.js';

const oauth = createRequire(import.meta.url).resolve('@dropsh/plugin-oauth2');

type Server = Awaited<ReturnType<typeof rotatingTokenServer>>;
type Pair = ReturnType<Server['issue']>;
let server: Server;
let root: string;
let store: string;
let sessions: Record<string, Pair>;
let previousExitCode: typeof process.exitCode;

beforeEach(async () => {
  previousExitCode = process.exitCode;
  server = await rotatingTokenServer();
  root = mkdtempSync(join(tmpdir(), 'bakers-auth-logout-'));
  vi.stubEnv('XDG_CONFIG_HOME', join(root, 'xdg'));
  const profile = (id: string) =>
    `{plugin:${JSON.stringify(oauth)},export:'oauth2Plugin',with:{id:'${id}',type:'oauth2_authcode',client_id:'fixture-client',token_url:'${server.baseUrl}/oauth/token'}}`;
  // 'retired' has a stored session but is no longer configured.
  writeFileSync(
    join(root, 'connection.js'),
    `export default {site:{base_url:'${server.baseUrl}'},plugins:[${profile('bakers')},${profile('pm')}]};`,
  );
  sessions = {
    bakers: server.issue(),
    pm: server.issue(),
    retired: server.issue(),
  };
  mkdirSync(join(root, 'xdg/dropsh'), { recursive: true });
  store = join(root, 'xdg/dropsh/127.0.0.1.json');
  writeFileSync(
    store,
    JSON.stringify({
      version: 2,
      active: 'bakers',
      profiles: Object.fromEntries(
        Object.entries(sessions).map(([id, pair]) => [
          id,
          {
            provider: id,
            session: {
              access_token: pair.access,
              refresh_token: pair.refresh,
              expires_at: Date.now() + 3_600_000,
            },
          },
        ]),
      ),
    }),
  );
});

afterEach(async () => {
  process.exitCode = previousExitCode;
  vi.unstubAllEnvs();
  await server.close();
  rmSync(root, { recursive: true, force: true });
});

async function logout(...argv: string[]) {
  let stdout = '';
  let stderr = '';
  process.exitCode = undefined;
  await dispatchBbDropsh(
    { resolveBases: [] },
    ['auth', 'logout', ...argv, '--config', join(root, 'connection.js')],
    {
      stdout: (s) => {
        stdout += s;
      },
      stderr: (s) => {
        stderr += s;
      },
    },
  );
  for (const { access, refresh } of Object.values(sessions)) {
    expect(stdout + stderr).not.toContain(access);
    expect(stdout + stderr).not.toContain(refresh);
  }
  return { stdout, stderr, exitCode: process.exitCode };
}

/** The profiles whose tokens the server still accepts, both or either. */
const live = () =>
  Object.keys(sessions).filter((id) => {
    const pair = sessions[id] as Pair;
    return server.accepts(pair.access) || server.accepts(pair.refresh);
  });
const stored = () =>
  existsSync(store)
    ? Object.keys(JSON.parse(readFileSync(store, 'utf8')).profiles)
    : [];

describe('auth logout', () => {
  it('revokes and clears only the active session', async () => {
    expect(await logout()).toEqual({
      stdout: 'logged out bakers\n',
      stderr: '',
      exitCode: undefined,
    });
    expect(live()).toEqual(['pm', 'retired']);
    expect(stored()).toEqual(['pm', 'retired']);
  });

  it('revokes and clears the named profile', async () => {
    expect((await logout('--profile', 'pm')).stderr).toBe('');
    expect(live()).toEqual(['bakers', 'retired']);
    expect(stored()).toEqual(['bakers', 'retired']);
  });

  it('revokes and clears every session, an unconfigured one included', async () => {
    expect((await logout('--all')).stderr).toBe('');
    expect(live()).toEqual([]);
    expect(stored()).toEqual([]);
  });

  it.each([
    401, 500,
  ])('clears and warns when the server answers %i', async (status) => {
    server.setRevokeStatus(status);
    const result = await logout();
    expect(stored()).toEqual(['pm', 'retired']);
    expect(result.exitCode).toBeUndefined();
    expect(result.stderr).toContain("'bakers' may still be signed in");
    expect(result.stderr).toContain(`HTTP ${status}`);
    expect(result.stderr).toContain(
      `${server.baseUrl}/user/fixture-user/devices`,
    );
  });

  it('clears and warns when the server cannot be reached', async () => {
    await server.close();
    const result = await logout();
    expect(stored()).toEqual(['pm', 'retired']);
    expect(result.exitCode).toBeUndefined();
    expect(result.stderr).toContain("'bakers' may still be signed in");
    expect(result.stderr).toContain(
      `${server.baseUrl}/user/fixture-user/devices`,
    );
  });

  it('names no device page for a session that cannot renew', async () => {
    const file = JSON.parse(readFileSync(store, 'utf8'));
    delete file.profiles.bakers.session.refresh_token;
    writeFileSync(store, JSON.stringify(file));
    server.setRevokeStatus(401);
    const { stderr } = await logout();
    expect(stderr).toContain("'bakers' may still be signed in");
    expect(stderr).not.toContain('/devices');
  });

  it('revokes nothing when the command line is refused', async () => {
    await expect(logout('--al')).rejects.toThrow();
    expect(live()).toEqual(['bakers', 'pm', 'retired']);
  });
});
