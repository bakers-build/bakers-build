import { execFile, spawn } from 'node:child_process';
import { EventEmitter } from 'node:events';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import open from 'open';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { runUp } from '../src/up.js';

vi.mock('node:child_process', async (original) => ({
  ...(await original<typeof import('node:child_process')>()),
  execFile: vi.fn(),
  spawn: vi.fn(),
}));
vi.mock('open', () => ({ default: vi.fn() }));

const LOGIN = 'https://vpn.example.org';
const LINK = `${LOGIN}/register/hskey-authreq-1`;
const ACME = 'aaaaaaaa-0000-4000-8000-000000000001';
const BETA = 'bbbbbbbb-0000-4000-8000-000000000002';

let connection: string;
let shown: string;
let logs: string[];

/** The bakers site: these workspaces, by UUID. */
function workspaces(rows: Record<string, { name: string; vpn?: string }>) {
  vi.stubGlobal('fetch', async (input: string | URL | Request) => {
    const url = new URL(input instanceof Request ? input.url : String(input));
    const resource = (id: string) => ({
      type: 'bb_workspace--bb_workspace',
      id,
      attributes: {
        name: rows[id]?.name,
        vpn_login_server: rows[id]?.vpn ?? null,
      },
    });
    const id = url.pathname.split('/bb_workspace/bb_workspace/')[1];
    return new Response(
      JSON.stringify({
        data: id ? resource(id) : Object.keys(rows).map(resource),
      }),
      { headers: { 'content-type': 'application/vnd.api+json' } },
    );
  });
}

/** The local client; `version`, `debug` and `status` answer, or fail with an Error's message. */
function client(answers: Record<string, string | Error> = {}) {
  const all: Record<string, string | Error> = {
    version: '1.106.6',
    ...answers,
  };
  vi.mocked(execFile).mockImplementation(((
    _file: string,
    args: string[],
    _options: object,
    callback: (error: Error | null, stdout: string, stderr: string) => void,
  ) => {
    const answer = all[args[0] as string] ?? new Error('no such answer');
    if (answer instanceof Error) callback(answer, '', answer.message);
    else callback(null, answer, '');
    return {};
  }) as never);
}
const signedIn = (control: string, state: string, tags: string[] = []) => ({
  debug: JSON.stringify({ ControlURL: control, LoggedOut: false }),
  status: JSON.stringify({ BackendState: state, Self: { Tags: tags } }),
});
const signedOut = {
  debug: JSON.stringify({
    ControlURL: 'https://controlplane.tailscale.com',
    LoggedOut: true,
  }),
  status: JSON.stringify({ BackendState: 'NeedsLogin' }),
};

/** `tailscale up` writes these chunks to stderr, then ends with the code. */
function up(chunks: string[] = [], code = 0) {
  vi.mocked(spawn).mockImplementation((() => {
    const child = Object.assign(new EventEmitter(), {
      stdout: new EventEmitter(),
      stderr: new EventEmitter(),
    });
    setImmediate(() => {
      for (const chunk of chunks) child.stderr.emit('data', Buffer.from(chunk));
      child.emit('close', code);
    });
    return child;
  }) as never);
}
const ups = () =>
  vi.mocked(spawn).mock.calls.map(([file, args]) => [file, args]);

function connect(workspaceId?: string) {
  writeFileSync(
    connection,
    `// @bakers-schema-version 1\nexport default { schema_version: 1, ${workspaceId ? `workspace_id: '${workspaceId}', ` : ''}site: { base_url: 'https://bakers.test', jsonapi_prefix: '/jsonapi' }, plugins: [{ plugin: './auth.mjs' }] };`,
    { mode: 0o600 },
  );
}
const run = (workspace?: string) =>
  runUp({ resolveBases: [] }, (line) => logs.push(line), {
    config: connection,
    ...(workspace !== undefined ? { workspace } : {}),
  });

beforeEach(() => {
  // No machine config here: the command must not need one.
  const home = mkdtempSync(join(tmpdir(), 'tailscale-up-'));
  vi.stubEnv('BAKERS_HOME', home);
  vi.stubEnv('XDG_CONFIG_HOME', home);
  writeFileSync(
    join(home, 'auth.mjs'),
    "export default () => ({ id: 'auth', authProvider: { id: 'auth', default: true, capabilities: { login: false }, createAdapter: () => ({ apply: async (request) => request }) } });",
  );
  connection = join(home, 'connection.config.js');
  connect();
  shown = '';
  logs = [];
  const show = (chunk: string | Uint8Array) => {
    shown += Buffer.from(chunk as Uint8Array).toString();
    return true;
  };
  vi.spyOn(process.stderr, 'write').mockImplementation(show);
  vi.spyOn(process.stdout, 'write').mockImplementation(show);
  vi.mocked(open)
    .mockReset()
    .mockResolvedValue({} as never);
  vi.mocked(spawn).mockReset();
  vi.mocked(execFile).mockReset();
  workspaces({ [ACME]: { name: 'Acme', vpn: LOGIN } });
  client(signedOut);
  up();
});
afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  vi.restoreAllMocks();
});

describe('signed out', () => {
  it('joins the login server of the workspace, without a key or a reset', async () => {
    await run();
    expect(ups()).toEqual([['tailscale', ['up', '--login-server', LOGIN]]]);
    expect(logs).toEqual([`Connected to ${LOGIN}.`]);
  });

  it('shows the sign-in link and opens it once, also when it arrives in pieces', async () => {
    up([
      'See https://tailscale.com/kb first.\nTo authenticate, visit:\n\n\thttps://vpn.exam',
      'ple.org/register/hskey-authreq-1',
      '\n\n',
      'Success.\n',
    ]);
    await run();
    expect(shown).toContain(LINK);
    expect(shown).toContain('Success.');
    expect(vi.mocked(open).mock.calls).toEqual([[LINK]]);
  });

  it('goes on when no browser opens', async () => {
    vi.mocked(open).mockRejectedValue(new Error('no browser'));
    up([`To authenticate, visit:\n\n\t${LINK}\n\n`]);
    await run();
    expect(shown).toContain(LINK);
    expect(logs).toEqual([`Connected to ${LOGIN}.`]);
  });

  it('shows why tailscale failed, and fails', async () => {
    up(['Access denied: checkprefs access denied\n'], 1);
    await expect(run()).rejects.toThrow('tailscale up failed');
    expect(shown).toContain('checkprefs access denied');
    expect(logs).toEqual([]);
  });
});

describe('the workspace', () => {
  const other = 'https://beta.example.org';
  const two = {
    [ACME]: { name: 'Acme', vpn: LOGIN },
    [BETA]: { name: 'Beta', vpn: other },
  };
  const joined = (server: string) =>
    expect(ups()).toEqual([['tailscale', ['up', '--login-server', server]]]);
  const untouched = () => {
    expect(execFile).not.toHaveBeenCalled();
    expect(spawn).not.toHaveBeenCalled();
  };

  it.each(['Beta', BETA])('is the one --workspace names: %s', async (name) => {
    workspaces(two);
    connect(ACME);
    await run(name);
    joined(other);
  });

  it('is else the workspace_id of the connection', async () => {
    workspaces(two);
    connect(BETA);
    await run();
    joined(other);
  });

  it('is else the only one with a login server', async () => {
    workspaces({ ...two, [ACME]: { name: 'Acme' } });
    await run();
    joined(other);
  });

  it('needs no choice when several share one network', async () => {
    workspaces({ ...two, [BETA]: { name: 'Beta', vpn: LOGIN } });
    await run();
    joined(LOGIN);
  });

  it('must be chosen when several have a login server', async () => {
    workspaces(two);
    await expect(run()).rejects.toThrow(
      new RegExp(`Acme \\(${ACME}\\), Beta \\(${BETA}\\).*--workspace`),
    );
    untouched();
  });

  it.each([
    'Gamma',
    'cccccccc-0000-4000-8000-000000000003',
  ])('stops for an unknown one: %s', async (name) => {
    workspaces(two);
    await expect(run(name)).rejects.toThrow(`Unknown workspace "${name}"`);
    untouched();
  });

  // As from an unset shell variable: it must not join whatever else is configured.
  it('stops for an empty one', async () => {
    connect(ACME);
    await expect(run('')).rejects.toThrow('Unknown workspace ""');
    untouched();
  });

  it('stops for an ambiguous name', async () => {
    workspaces({ ...two, [BETA]: { name: 'Acme', vpn: other } });
    await expect(run('Acme')).rejects.toThrow('ambiguous');
    untouched();
  });

  it('stops when the chosen one has no login server, although another has', async () => {
    workspaces({ ...two, [ACME]: { name: 'Acme' } });
    await expect(run('Acme')).rejects.toThrow('Acme has no VPN login server');
    untouched();
  });

  it('stops when none has a login server', async () => {
    workspaces({ [ACME]: { name: 'Acme' } });
    await expect(run()).rejects.toThrow('has a VPN login server');
    untouched();
  });
});

describe('this computer', () => {
  it('needs the tailscale client', async () => {
    client({ version: new Error('ENOENT') });
    await expect(run()).rejects.toThrow('https://tailscale.com/download');
    expect(spawn).not.toHaveBeenCalled();
  });

  it('shows what tailscale says when its service does not run', async () => {
    client({
      debug: new Error('failed to connect to local tailscaled'),
      status: new Error('failed to connect to local tailscaled'),
    });
    await expect(run()).rejects.toThrow(
      'failed to connect to local tailscaled',
    );
    expect(spawn).not.toHaveBeenCalled();
  });

  it.each([
    ['a person', []],
    ["a runner's machine", ['tag:bb-machine']],
  ])('stays as it is when connected as %s', async (_who, tags) => {
    client(signedIn(`${LOGIN}/`, 'Running', tags));
    await run();
    expect(spawn).not.toHaveBeenCalled();
    expect(logs).toEqual([`This computer is already connected to ${LOGIN}.`]);
  });

  it('reconnects with its own settings when stopped', async () => {
    client(signedIn(LOGIN, 'Stopped'));
    await run();
    expect(ups()).toEqual([['tailscale', ['up']]]);
  });

  // Plain `tailscale up` refuses an expired sign-in: it demands --login-server.
  it('signs in again when the sign-in expired', async () => {
    client(signedIn(LOGIN, 'NeedsLogin'));
    await run();
    expect(ups()).toEqual([['tailscale', ['up', '--login-server', LOGIN]]]);
  });

  it.each([
    'Running',
    'Stopped',
  ])('stays in another network (%s)', async (state) => {
    client(signedIn('https://controlplane.tailscale.com', state));
    await expect(run()).rejects.toThrow(
      /https:\/\/controlplane\.tailscale\.com.*`tailscale logout`/,
    );
    expect(spawn).not.toHaveBeenCalled();
  });
});
