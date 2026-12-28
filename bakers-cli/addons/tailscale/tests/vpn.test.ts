import { execFile } from 'node:child_process';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type {
  RunnerContext,
  VpnSession,
} from '../../../conductor/src/plugins/executor.js';
import { tailscaleHook } from '../src/index.js';

vi.mock('node:child_process', () => ({ execFile: vi.fn() }));
vi.mock('node:os', async (original) => ({
  ...(await original<typeof import('node:os')>()),
  userInfo: () => ({ username: 'runner' }),
}));

const LOGIN = 'https://vpn.example.org';
const SECRET = 'hskey-client-80e2ff517e73-0123456789abcdef';
const KEY = 'hskey-auth-a6dec6fca1f5-fedcba9876543210';
const logs: string[] = [];

function context(login_server: string | null | undefined): RunnerContext {
  const log = (_o: unknown, msg?: string) => {
    logs.push(JSON.stringify([_o, msg]));
  };
  return {
    conductorId: 'c',
    home: '/tmp',
    machineId: 'Box-1',
    logger: { info: log, warn: log, error: log } as RunnerContext['logger'],
    ...(login_server === undefined
      ? {}
      : { vpn: { session: async () => ({ login_server }) } }),
  };
}

/** `tailscale <args…>` answers by its first argument(s); absent: ENOENT. */
function tailscale(answers: Record<string, string | Error>) {
  vi.mocked(execFile).mockImplementation(
    (file: any, args: any, _options: any, callback: any) => {
      const key = file === 'tailscale' ? args.slice(0, 2).join(' ') : file;
      const answer =
        answers[key] ??
        answers[file === 'tailscale' ? args[0] : file] ??
        Object.assign(new Error(`Command failed: ${file} ${args.join(' ')}`), {
          code: 'ENOENT',
        });
      if (answer instanceof Error) callback(answer, '', 'stderr text');
      else callback(null, answer, '');
      return {} as any;
    },
  );
}

const status = (state: string, host = 'other', tags: string[] = []) =>
  JSON.stringify({ BackendState: state, Self: { HostName: host, Tags: tags } });
const prefs = (controlURL: string, operator = 'runner', loggedOut = true) =>
  JSON.stringify({
    ControlURL: controlURL,
    OperatorUser: operator,
    LoggedOut: loggedOut,
  });

/** A healthy machine, not joined yet. */
const ready = {
  version: '1.106.6',
  'debug prefs': prefs('https://controlplane.tailscale.com'),
  'status --json': status('NeedsLogin'),
  up: '',
  id: '1001',
};

const fetchMock = vi.fn();
beforeEach(() => {
  logs.length = 0;
  vi.mocked(execFile).mockReset();
  fetchMock.mockReset();
  vi.stubGlobal('fetch', fetchMock);
  clientSecret = SECRET;
  vi.stubEnv('USER', undefined);
  vi.spyOn(process, 'getuid').mockReturnValue(1000);
});
afterEach(() => {
  vi.unstubAllGlobals();
  vi.unstubAllEnvs();
  vi.restoreAllMocks();
});

let clientSecret: string | undefined;
const hook = () =>
  tailscaleHook(clientSecret ? { client_secret: clientSecret } : undefined);
const check = async (login: string | null | undefined) =>
  (await hook().runner_check?.(context(login))) ?? [];

const ups = () =>
  vi.mocked(execFile).mock.calls.filter(([, args]) => args?.[0] === 'up');

describe('VPN off', () => {
  it.each([
    undefined,
    null,
  ])('without a login server (%s) makes no call and reports vpn: off', async (login) => {
    expect(await check(login)).toEqual([{ text: 'vpn: off', ok: true }]);
    await hook().runner_started?.(context(login));
    expect(ups()).toEqual([]);
    expect(fetchMock).not.toHaveBeenCalled();
  });
});

function serverAnswers() {
  fetchMock.mockImplementation(async (url: string) =>
    String(url).endsWith('/api/v2/oauth/token')
      ? new Response(JSON.stringify({ access_token: 'hskey-oauthtok-1-x' }))
      : new Response(JSON.stringify({ key: KEY })),
  );
}

describe('VPN join', () => {
  it('mints a single-use 300 s key for tag:bb-machine and joins as bb-<machine_id>', async () => {
    tailscale(ready);
    serverAnswers();
    await hook().runner_started?.(context(LOGIN));

    const [tokenUrl, tokenInit] = fetchMock.mock.calls[0] as [string, any];
    expect(tokenUrl).toBe(`${LOGIN}/api/v2/oauth/token`);
    expect(Object.fromEntries(new URLSearchParams(tokenInit.body))).toEqual({
      grant_type: 'client_credentials',
      client_id: '80e2ff517e73',
      client_secret: SECRET,
    });
    const [keyUrl, keyInit] = fetchMock.mock.calls[1] as [string, any];
    expect(keyUrl).toBe(`${LOGIN}/api/v2/tailnet/-/keys`);
    expect(keyInit.headers.Authorization).toBe('Bearer hskey-oauthtok-1-x');
    expect(JSON.parse(keyInit.body)).toEqual({
      capabilities: {
        devices: {
          create: {
            reusable: false,
            ephemeral: false,
            preauthorized: true,
            tags: ['tag:bb-machine'],
          },
        },
      },
      expirySeconds: 300,
    });
    expect(execFile).toHaveBeenCalledWith(
      'tailscale',
      [
        'up',
        '--reset',
        '--login-server',
        LOGIN,
        '--auth-key',
        KEY,
        '--advertise-tags',
        'tag:bb-machine',
        '--ssh',
        '--hostname',
        'bb-box-1',
      ],
      expect.objectContaining({ timeout: 60000 }),
      expect.any(Function),
    );
  });

  it('already joined there as bb-<machine_id>: mints nothing, runs no up', async () => {
    tailscale({
      ...ready,
      'debug prefs': prefs(`${LOGIN}/`),
      'status --json': status('Running', 'bb-box-1', ['tag:bb-machine']),
    });
    await hook().runner_started?.(context(LOGIN));
    expect(fetchMock).not.toHaveBeenCalled();
    expect(vi.mocked(execFile).mock.calls.map((c) => c[1]?.[0])).not.toContain(
      'up',
    );
    expect(await check(LOGIN)).toEqual([
      { text: 'vpn: ok — joined as bb-box-1', ok: true },
    ]);
  });

  it.each([
    'Running',
    'Stopped',
    'Starting',
  ])('signed in to another control server (%s): reports it, changes nothing', async (state) => {
    tailscale({
      ...ready,
      'debug prefs': prefs(
        'https://controlplane.tailscale.com',
        'runner',
        false,
      ),
      'status --json': status(state),
    });
    await hook().runner_started?.(context(LOGIN));
    expect(fetchMock).not.toHaveBeenCalled();
    expect(vi.mocked(execFile).mock.calls.map((c) => c[1]?.[0])).not.toContain(
      'up',
    );
    const [row] = await check(LOGIN);
    expect(row?.ok).toBe(false);
    expect(row?.text).toContain('https://controlplane.tailscale.com');
    expect(row?.text).toContain('rerun `bakers runner check`');
  });
});

describe('VPN join without a client secret', () => {
  const LOGIN_ID = 'hskey-authreq-9cfd90ecde1b1965d2174e7e';
  const waiting = JSON.stringify({
    BackendState: 'NeedsLogin',
    AuthURL: `${LOGIN}/register/${LOGIN_ID}`,
  });
  const asking = (join: (id: string) => Promise<void>): RunnerContext => ({
    ...context(LOGIN),
    vpn: { session: async () => ({ login_server: LOGIN }), join },
  });
  beforeEach(() => {
    clientSecret = undefined;
    vi.useFakeTimers();
  });
  afterEach(() => void vi.useRealTimers());

  it('sends its waiting login to bakers and is joined once it carries the tag', async () => {
    const answers: Record<string, string | Error> = { ...ready };
    tailscale(answers);
    const join = vi.fn(async () => {
      answers['status --json'] = status('Running', 'bb-box-1');
      setTimeout(() => {
        answers['status --json'] = status('Running', 'bb-box-1', [
          'tag:bb-machine',
        ]);
      }, 10_000);
    });
    const started = hook().runner_started?.(asking(join));
    await vi.advanceTimersByTimeAsync(3_000);
    answers['status --json'] = waiting;
    await vi.advanceTimersByTimeAsync(8_000);
    expect(logs).toEqual([]);
    await vi.advanceTimersByTimeAsync(10_000);
    await started;

    expect(join.mock.calls).toEqual([[LOGIN_ID]]);
    expect(fetchMock).not.toHaveBeenCalled();
    expect(execFile).toHaveBeenCalledWith(
      'tailscale',
      [
        'up',
        '--reset',
        '--login-server',
        LOGIN,
        '--ssh',
        '--hostname',
        'bb-box-1',
      ],
      expect.anything(),
      expect.any(Function),
    );
    expect(logs).toHaveLength(1);
    expect(logs[0]).toContain(`joined ${LOGIN} as bb-box-1`);
  });

  it('repeats the request, gives up after 3 minutes, and never logs the login ID', async () => {
    const answers: Record<string, string | Error> = { ...ready };
    tailscale(answers);
    const join = vi.fn(async (id: string) => {
      throw new Error(`refused ${id}`);
    });
    const started = hook().runner_started?.(asking(join));
    await vi.advanceTimersByTimeAsync(1_000);
    answers['status --json'] = waiting;
    await vi.advanceTimersByTimeAsync(185_000);
    await started;
    expect(join.mock.calls.length).toBeGreaterThan(2);
    expect(logs).toHaveLength(1);
    expect(logs[0]).toContain('refused [redacted]');
    expect(logs[0]).toContain('bakers tailscale sync');
    expect(logs.join()).not.toContain(LOGIN_ID);
  });

  it('waits in the background and ends when the runner stops', async () => {
    tailscale({ ...ready, 'status --json': waiting });
    const join = vi.fn(async () => {});
    const started = await hook().runner_started?.(asking(join));
    await vi.advanceTimersByTimeAsync(3_000);
    expect(join).toHaveBeenCalledTimes(1);
    const up = vi
      .mocked(execFile)
      .mock.calls.find((c) => c[1]?.[0] === 'up')?.[2] as {
      signal: AbortSignal;
    };
    await started?.stop();
    expect(up.signal.aborted).toBe(true);
    await vi.advanceTimersByTimeAsync(185_000);
    expect(join).toHaveBeenCalledTimes(1);
    expect(logs).toEqual([]);
  });

  it('a waiting `tailscale up` ends only after the 3 minutes, so the hint is logged', async () => {
    const answers: Record<string, string | Error> = { ...ready };
    tailscale(answers);
    const answer = vi.mocked(execFile).getMockImplementation() as any;
    vi.mocked(execFile).mockImplementation(((
      file: any,
      args: any,
      options: any,
      callback: any,
    ) => {
      if (args[0] !== 'up') return answer(file, args, options, callback);
      setTimeout(
        () => callback(new Error('killed'), '', 'raw output'),
        options.timeout,
      );
      return {};
    }) as any);
    await hook().runner_started?.(asking(async () => {}));
    answers['status --json'] = waiting;
    await vi.advanceTimersByTimeAsync(200_000);
    expect(logs).toHaveLength(1);
    expect(logs[0]).toContain('not admitted within 3 minutes');
    expect(logs[0]).toContain('bakers tailscale sync');
  });

  it('never logs the login ID of an unexpected server', async () => {
    tailscale(ready);
    const answer = vi.mocked(execFile).getMockImplementation() as any;
    vi.mocked(execFile).mockImplementation(((
      file: any,
      args: any,
      options: any,
      callback: any,
    ) => {
      if (args[0] !== 'up') return answer(file, args, options, callback);
      callback(
        new Error('failed'),
        '',
        `To authenticate, visit:\n\n\thttps://other.test/register/${LOGIN_ID}\n\nno route`,
      );
      return {};
    }) as any);
    await hook().runner_started?.(asking(async () => {}));
    await vi.advanceTimersByTimeAsync(5_000);
    expect(logs).toHaveLength(1);
    expect(logs[0]).toContain('no route');
    expect(logs[0]).toContain('https://other.test/register/[redacted]');
    expect(logs[0]).not.toContain(LOGIN_ID);
  });

  it('a machine signed in there under its name but not admitted is not ok', async () => {
    tailscale({
      ...ready,
      'debug prefs': prefs(LOGIN, 'runner', false),
      'status --json': status('Running', 'bb-box-1'),
    });
    const [row] = (await hook().runner_check?.(asking(async () => {}))) ?? [];
    expect(row?.ok).toBe(false);
    expect(row?.text).toContain('tag:bb-machine');
    expect(row?.text).toContain('tailscale logout');
  });

  describe('on a server that names the machine by UUID', () => {
    const TAGS = ['tag:bb-machine', 'tag:bb-m-uuid-new'];
    const named = (join = async () => {}): RunnerContext => ({
      ...context(LOGIN),
      vpn: {
        session: async () => ({
          login_server: LOGIN,
          machine_uuid: 'uuid-new',
        }),
        join,
      },
    });
    const node = (tags: string[]) => ({
      ...ready,
      'debug prefs': prefs(LOGIN, 'runner', false),
      'status --json': status('Running', 'bb-box-1', tags),
    });

    it('a node admitted for a removed machine of this name is not ok', async () => {
      tailscale(node(['tag:bb-machine', 'tag:bb-m-uuid-old']));
      const [row] = (await hook().runner_check?.(named())) ?? [];
      expect(row?.ok).toBe(false);
      expect(row?.text).toContain('tailscale logout');
      await hook().runner_started?.(named());
      expect(logs.join()).toContain('tailscale logout');
    });

    it.each([
      ['admitted as this machine', TAGS],
      ['joined with the client secret', ['tag:bb-machine']],
    ])('a node %s is ok', async (_name, tags) => {
      tailscale(node(tags));
      expect(await hook().runner_check?.(named())).toEqual([
        { text: 'vpn: ok — joined as bb-box-1', ok: true },
      ]);
    });

    it('is not joined while its node still carries the old tag', async () => {
      const answers: Record<string, string | Error> = { ...ready };
      tailscale(answers);
      const started = hook().runner_started?.(named());
      await vi.advanceTimersByTimeAsync(1_000);
      answers['status --json'] = status('Running', 'bb-box-1', [
        'tag:bb-machine',
        'tag:bb-m-uuid-old',
      ]);
      await vi.advanceTimersByTimeAsync(5_000);
      expect(logs).toEqual([]);
      answers['status --json'] = status('Running', 'bb-box-1', TAGS);
      await vi.advanceTimersByTimeAsync(3_000);
      await started;
      expect(logs.join()).toContain(`joined ${LOGIN} as bb-box-1`);
    });
  });

  describe('on a machine its owner did not opt in', () => {
    const refused = (join = async () => {}): RunnerContext => ({
      ...context(LOGIN),
      vpn: {
        session: async () => ({ login_server: LOGIN, may_join: false }),
        join,
      },
    });

    it('is off with the setting to change, and starts no login', async () => {
      tailscale(ready);
      const join = vi.fn(async () => {});
      expect(await hook().runner_check?.(refused(join))).toEqual([
        {
          text: expect.stringMatching(
            /^vpn: off — .*Private network.*Settings/,
          ),
          ok: true,
        },
      ]);
      await hook().runner_started?.(refused(join));
      await vi.advanceTimersByTimeAsync(5_000);
      expect(ups()).toEqual([]);
      expect(join).not.toHaveBeenCalled();
    });

    it('still joins with a client secret', async () => {
      clientSecret = SECRET;
      tailscale(ready);
      serverAnswers();
      await hook().runner_started?.(refused());
      expect(logs.join()).toContain(`joined ${LOGIN} as bb-box-1`);
    });
  });

  it('never sends a login of another server', async () => {
    const answers: Record<string, string | Error> = { ...ready };
    tailscale(answers);
    const join = vi.fn(async () => {});
    const started = hook().runner_started?.(asking(join));
    await vi.advanceTimersByTimeAsync(1_000);
    answers['status --json'] = waiting.replace(LOGIN, 'https://other.test');
    await vi.advanceTimersByTimeAsync(185_000);
    await started;
    expect(join).not.toHaveBeenCalled();
  });

  it('runner check explains who admits the machine, and names the secret as the other way', async () => {
    tailscale(ready);
    const rows = await hook().runner_check?.(asking(async () => {}));
    expect(rows?.[0]?.ok).toBe(true);
    expect(rows?.[0]?.text).toContain('bakers tailscale sync');
    expect(rows?.[0]?.text).toContain('client_secret');
  });
});

describe('VPN prerequisites', () => {
  it.each([
    ['the tailscale client', { version: undefined }, 'tailscale.com/download'],
    [
      'tailscaled',
      { 'debug prefs': new Error('x') },
      'systemctl enable --now tailscaled',
    ],
    [
      'operator rights',
      { 'debug prefs': prefs('', 'someone') },
      'tailscale set --operator=runner',
    ],
    [
      'the user bakers',
      { id: new Error('no such user') },
      'useradd --create-home bakers',
    ],
  ])('missing %s: one message with its fix, nothing changed, check fails', async (_name, change, fix) => {
    const answers: Record<string, string | Error> = { ...ready };
    for (const [k, v] of Object.entries(change))
      if (v === undefined) delete answers[k];
      else answers[k] = v;
    vi.spyOn(process, 'platform', 'get').mockReturnValue('linux');
    tailscale(answers);
    serverAnswers();
    await hook().runner_started?.(context(LOGIN));
    expect(fetchMock).not.toHaveBeenCalled();
    expect(vi.mocked(execFile).mock.calls.map((c) => c[1]?.[0])).not.toContain(
      'up',
    );
    expect(logs).toHaveLength(1);
    expect(logs[0]).toContain(fix);
    const rows = await check(LOGIN);
    expect(rows).toHaveLength(1);
    expect(rows[0]?.ok).toBe(false);
    expect(rows[0]?.text).toContain(fix);
    expect(rows[0]?.text).toContain('rerun `bakers runner check`');
  });

  it('unsupported OS: names Linux or macOS', async () => {
    vi.spyOn(process, 'platform', 'get').mockReturnValue('win32');
    tailscale(ready);
    const [row] = await check(LOGIN);
    expect(row?.ok).toBe(false);
    expect(row?.text).toContain('Linux or macOS');
    expect(execFile).not.toHaveBeenCalled();
  });
});

describe('VPN SSH user', () => {
  const as = (ssh_user: string): RunnerContext => ({
    ...context(LOGIN),
    vpn: { session: async () => ({ login_server: LOGIN, ssh_user }) },
  });
  const looked = () =>
    vi
      .mocked(execFile)
      .mock.calls.filter(([file]) => file === 'id')
      .map(([, args]) => args);

  it('names the configured user when it does not exist, and asks for no bakers', async () => {
    tailscale({ ...ready, id: new Error('no such user') });
    const [row] = (await hook().runner_check?.(as('coder'))) ?? [];
    expect(row?.ok).toBe(false);
    expect(row?.text).toContain('the local user coder does not exist');
    expect(row?.text).not.toContain('user bakers');
    expect(looked()).toEqual([['-u', 'coder']]);
  });

  it('ignores the addon option ssh_user', async () => {
    tailscale(ready);
    await tailscaleHook({ ssh_user: 'other' }).runner_check?.(as('coder'));
    await tailscaleHook({ ssh_user: 'other' }).runner_check?.(context(LOGIN));
    expect(looked()).toEqual([
      ['-u', 'coder'],
      ['-u', 'bakers'],
    ]);
  });

  it('fails the check for a name that is no plain local user', async () => {
    tailscale(ready);
    const [row] = (await hook().runner_check?.(as('-G'))) ?? [];
    expect(row?.ok).toBe(false);
    expect(row?.text).toContain('not a plain local user name');
    expect(looked()).toEqual([]);
  });
});

describe('VPN secrets', () => {
  it('keeps the secret, token and key out of logs and check rows when the join fails', async () => {
    tailscale({
      ...ready,
      up: Object.assign(
        new Error(`Command failed: tailscale up --auth-key ${KEY}`),
        {
          code: 1,
        },
      ),
    });
    serverAnswers();
    await hook().runner_started?.(context(LOGIN));
    const rows = await check(LOGIN);
    const seen = [...logs, ...rows.map((r) => r.text)].join('\n');
    expect(logs.join('\n')).toContain('join failed');
    for (const secret of [SECRET, KEY, 'hskey-oauthtok-1-x'])
      expect(seen).not.toContain(secret);
  });

  it('publishes no secret in the registration', async () => {
    tailscale({
      ...ready,
      'status --json': status('Running', 'bb-box-1', ['tag:bb-machine']),
    });
    const machine: { connection_url?: string | null } = {};
    await hook().before_conductor_start?.(machine, {
      id: 'c',
      project: 'p',
      variant: 'conductor',
    });
    expect(JSON.stringify(machine)).not.toContain('hskey');
  });
});

describe('VPN state report', () => {
  const joined = vi.fn<(joined: boolean) => void>();
  const address = vi.fn<(url: string) => void>();
  const admitted = status('Running', 'bb-box-1', ['tag:bb-machine']);
  const node = (answer: string | Error) => ({
    ...ready,
    'debug prefs': prefs(LOGIN, 'runner', false),
    'status --json': answer,
  });
  const reporting = (
    session: Partial<VpnSession> | (() => Promise<VpnSession>) = {},
  ): RunnerContext => ({
    ...context(LOGIN),
    publishVpnJoined: joined,
    publishConnectionUrl: address,
    vpn: {
      session:
        typeof session === 'function'
          ? session
          : async () => ({ login_server: LOGIN, ...session }),
    },
  });
  const states = () => joined.mock.calls.map(([state]) => state);
  beforeEach(() => {
    clientSecret = undefined;
    joined.mockReset();
    address.mockReset();
    vi.useFakeTimers();
  });
  afterEach(() => void vi.useRealTimers());

  it('follows the machine in both directions, at the start and every minute', async () => {
    const answers: Record<string, string | Error> = node(admitted);
    tailscale(answers);
    await hook().runner_started?.(reporting());
    await vi.advanceTimersByTimeAsync(0);
    expect(states()).toEqual([true]);
    answers['status --json'] = status('Stopped');
    await vi.advanceTimersByTimeAsync(60_000);
    expect(states()).toEqual([true, false]);
    answers['status --json'] = admitted;
    await vi.advanceTimersByTimeAsync(60_000);
    expect(states()).toEqual([true, false, true]);
  });

  it.each([
    ['stopped', status('Stopped', 'bb-box-1', ['tag:bb-machine'])],
    ['signed out', status('NeedsLogin')],
    ['in another network', status('Running', 'laptop')],
    ['not admitted yet', status('Running', 'bb-box-1')],
    ['another machine', status('Running', 'bb-box-2', ['tag:bb-machine'])],
    [
      'admitted as an earlier machine',
      status('Running', 'bb-box-1', ['tag:bb-machine', 'tag:bb-m-old']),
    ],
  ])('%s is not joined', async (_n, answer) => {
    tailscale(node(answer));
    await hook().runner_started?.(reporting({ machine_uuid: 'new' }));
    await vi.advanceTimersByTimeAsync(0);
    expect(states()).toEqual([false]);
    expect(address).not.toHaveBeenCalled();
  });

  it.each([
    ['fails or times out', new Error('timeout')],
    ['is starting', status('Starting')],
    ['has no state yet', status('NoState')],
    ['answers no JSON', 'oops'],
  ])('a client that %s reports nothing, and is asked again', async (_n, answer) => {
    const answers: Record<string, string | Error> = node(answer);
    tailscale(answers);
    await hook().runner_started?.(reporting());
    await vi.advanceTimersByTimeAsync(60_000);
    expect(joined).not.toHaveBeenCalled();
    answers['status --json'] = admitted;
    await vi.advanceTimersByTimeAsync(60_000);
    expect(states()).toEqual([true]);
  });

  it('asks bakers again until it answered once', async () => {
    tailscale(node(admitted));
    const session = vi
      .fn<() => Promise<VpnSession>>()
      .mockRejectedValueOnce(new Error('down'))
      .mockRejectedValueOnce(new Error('down'))
      .mockResolvedValue({ login_server: LOGIN });
    await hook().runner_started?.(reporting(session));
    await vi.advanceTimersByTimeAsync(0);
    expect(joined).not.toHaveBeenCalled();
    await vi.advanceTimersByTimeAsync(180_000);
    expect(states()).toEqual([true, true, true]);
    expect(session).toHaveBeenCalledTimes(3);
  });

  it('never runs two checks at once', async () => {
    tailscale(node(admitted));
    const answer = vi.mocked(execFile).getMockImplementation() as any;
    let hanging = 0;
    vi.mocked(execFile).mockImplementation(((...call: any[]) => {
      if (call[1][0] === 'status' && call[2].timeout === 1500) {
        hanging++;
        return {};
      }
      return answer(...call);
    }) as any);
    await hook().runner_started?.(reporting());
    await vi.advanceTimersByTimeAsync(600_000);
    expect(hanging).toBe(1);
    expect(joined).not.toHaveBeenCalled();
  });

  it('ends when the runner stops', async () => {
    tailscale(node(admitted));
    const started = await hook().runner_started?.(reporting());
    await vi.advanceTimersByTimeAsync(0);
    await started?.stop();
    await vi.advanceTimersByTimeAsync(600_000);
    expect(states()).toEqual([true]);
  });

  it.each([
    ['the host bakers names', { host: 'bb-named' }, 'bb-named', true],
    ['its own rule on an older server', {}, 'bb-box-1', true],
    ['no host without a valid name', { host: null }, 'bb-box-1', false],
  ])('uses %s', async (_n, session, host, state) => {
    tailscale(node(status('Running', host, ['tag:bb-machine'])));
    await hook().runner_started?.(reporting(session));
    await vi.advanceTimersByTimeAsync(0);
    expect(states()).toEqual([state]);
  });

  it('a machine without a valid host name is reported, not joined', async () => {
    tailscale(ready);
    clientSecret = SECRET;
    await hook().runner_started?.(reporting({ host: null }));
    expect(ups()).toEqual([]);
    expect(logs.join()).toContain('machine_id');
  });

  it.each([
    ['the SSH user', { ssh_user: 'coder' }, [['ssh://coder@bb-box-1']]],
    ['bakers from an older server', {}, [['ssh://bakers@bb-box-1']]],
    ['nothing for a refused name', { ssh_user: 'root' }, []],
  ])('gives an older server the address once per join, with %s', async (_n, session, sent) => {
    tailscale(node(admitted));
    await hook().runner_started?.(reporting(session));
    await vi.advanceTimersByTimeAsync(180_000);
    expect(address.mock.calls).toEqual(sent);
  });
});

describe('Tailscale IPv4 address beside the VPN', () => {
  const start = async (answer: string) => {
    tailscale({ 'status --json': answer, 'ip -4': '100.64.0.10' });
    const machine: { connection_url?: string | null } = {};
    await tailscaleHook({ ssh_user: 'other' }).before_conductor_start?.(
      machine,
      { id: 'c', project: 'p', variant: 'conductor' },
    );
    return machine;
  };

  it('is not published by a joined machine', async () => {
    expect(
      await start(status('Running', 'bb-box-1', ['tag:bb-machine'])),
    ).toEqual({});
  });

  it('is published by a machine in a network of its own', async () => {
    expect(await start(status('Running', 'laptop'))).toEqual({
      connection_url: 'ssh://other@100.64.0.10:22',
    });
  });
});
