// Joins the workspace's VPN login server: with the operator's OAuth client secret
// through a single-use key the runner mints itself, without it by asking the
// workspace's `bakers tailscale sync` to admit the waiting login. bakers installs and
// changes nothing on the machine: a missing piece is reported with its fix.

import { execFile } from 'node:child_process';
import { userInfo } from 'node:os';
import type {
  RunnerCheckRow,
  RunnerContext,
  VpnSession,
} from '@bakers-build/conductor/contract';
import { hostOf, sshUserOf } from './policy.js';

/** How long a machine waits to be admitted. */
const JOIN_MS = 180_000;
/** How often a running runner looks whether its machine is joined. */
const REPORT_MS = 60_000;
const TAG = 'tag:bb-machine';
/** The VPN sync adds this with the machine's UUID, and access follows it. */
const OWN_TAG = 'tag:bb-m-';
const ADMISSION =
  "the workspace's `bakers tailscale sync` must be running to admit it, or the addon's client_secret set";
const RERUN = 'then rerun `bakers runner check`';
export const INSTALL =
  process.platform === 'linux'
    ? 'install it: curl -fsSL https://tailscale.com/install.sh | sh (https://tailscale.com/download)'
    : 'install it from https://tailscale.com/download';

type VpnState =
  | { kind: 'off'; reason?: string }
  | { kind: 'joined'; host: string }
  | { kind: 'missing'; text: string }
  | {
      kind: 'join';
      login: string;
      host: string;
      uuid: string | null | undefined;
      secret?: string;
    };

/** `runner_check`: the VPN row. */
export async function checkVpn(
  ctx: RunnerContext,
  secret?: string,
): Promise<RunnerCheckRow> {
  const state = await vpnState(ctx, secret);
  switch (state.kind) {
    case 'off':
      return {
        text: `vpn: off${state.reason ? ` — ${state.reason}` : ''}`,
        ok: true,
      };
    case 'joined':
      return { text: `vpn: ok — joined as ${state.host}`, ok: true };
    case 'missing':
      return { text: state.text, ok: false };
    case 'join':
      return {
        text:
          `vpn: not joined yet — the runner joins ${state.login} as ${state.host} when it starts` +
          (state.secret ? '' : `; ${ADMISSION}`),
        ok: true,
      };
  }
}

/**
 * `runner_started`: joins once; never throws, never logs the secret, the key or
 * the login ID. Waiting to be admitted goes on in the background until stopped.
 */
export async function joinVpn(
  ctx: RunnerContext,
  secret?: string,
): Promise<{ stop(): Promise<void> } | undefined> {
  const secrets: string[] = [];
  const joinFailed = (err: unknown) => {
    const reason = err instanceof Error ? err.message : String(err);
    ctx.logger.warn({}, redact(`vpn: join failed — ${reason}`, secrets));
  };
  try {
    const state = await vpnState(ctx, secret);
    if (state.kind === 'missing') ctx.logger.warn({}, state.text);
    if (state.kind !== 'join') return undefined;
    if (!state.secret) {
      const { login, host, uuid } = state;
      const end = new AbortController();
      void askToJoin(ctx, login, host, uuid, secrets, end.signal).then(
        () => ctx.logger.info({}, `vpn: joined ${login} as ${host}`),
        (err: unknown) => {
          if (!end.signal.aborted) joinFailed(err);
        },
      );
      return { stop: async () => end.abort() };
    }
    secrets.push(state.secret);
    const key = await mintKey(state.login, state.secret, secrets);
    secrets.push(key);
    const up = await tailscale(
      [
        'up',
        '--reset',
        '--login-server',
        state.login,
        '--auth-key',
        key,
        '--advertise-tags',
        TAG,
        '--ssh',
        '--hostname',
        state.host,
      ],
      60000,
    );
    if (!up.ok) throw new Error(`tailscale up failed: ${up.stderr.trim()}`);
    ctx.logger.info({}, `vpn: joined ${state.login} as ${state.host}`);
  } catch (err) {
    joinFailed(err);
  }
  return undefined;
}

/**
 * `runner_started`: reports whether this machine is joined, at once and every
 * minute until stopped. Beside the heartbeat, one check at a time, so a hanging
 * client delays nothing; without a usable answer bakers keeps the last state.
 */
export function reportVpn(ctx: RunnerContext): { stop(): void } {
  const { vpn, machineId } = ctx;
  if (!vpn || !machineId) return { stop: () => {} };
  let stopped = false;
  let timer: ReturnType<typeof setTimeout> | undefined;
  let session: VpnSession | undefined;
  let last = false;
  const report = async () => {
    session ??= await vpn.session();
    const host = hostIn(session, machineId);
    const current = await joinedHost(session.machine_uuid);
    if (stopped || current === undefined) return;
    const joined = current !== null && current === host;
    ctx.publishVpnJoined?.(joined);
    // An older server knows only the address; this one computes it.
    const user = sshUserOf(session.ssh_user);
    if (joined && !last && user !== undefined)
      ctx.publishConnectionUrl?.(`ssh://${user}@${host}`);
    last = joined;
  };
  const loop = async () => {
    // bakers did not answer: the next round asks again.
    await report().catch(() => {});
    if (!stopped) timer = setTimeout(loop, REPORT_MS).unref();
  };
  void loop();
  return {
    stop: () => {
      stopped = true;
      clearTimeout(timer);
    },
  };
}

/** The name bakers gives this machine, null without a valid one; an older server leaves it to the addon. */
const hostIn = (session: VpnSession, machineId: string): string | null =>
  session.host === undefined ? hostOf(machineId) : session.host;

/**
 * Starts a login, hands its ID to bakers and waits until the VPN sync has
 * admitted and tagged this machine. bakers keeps a request for 2 minutes, so it
 * is repeated. The login ID goes into `secrets`: whoever has it could admit it.
 */
async function askToJoin(
  ctx: RunnerContext,
  login: string,
  host: string,
  uuid: string | null | undefined,
  secrets: string[],
  signal: AbortSignal,
): Promise<void> {
  const args = ['up', '--reset', '--login-server', login, '--ssh'];
  let failed: string | undefined;
  // Ends only once the machine is admitted, so it is not awaited. Its limit is
  // past the deadline below, which gives the better reason.
  void tailscale([...args, '--hostname', host], JOIN_MS + 15000, signal).then(
    (up) => {
      if (!up.ok) failed = `tailscale up failed: ${up.stderr.trim()}`;
    },
  );
  const waiting = `${login}/register/`.toLowerCase();
  const deadline = Date.now() + JOIN_MS;
  let asked = { id: '', at: 0 };
  let refused = '';
  while (Date.now() < deadline) {
    await new Promise((resolve) => setTimeout(resolve, 2000));
    signal.throwIfAborted();
    if ((await joinedHost(uuid)) === host) return;
    if (failed !== undefined) throw new Error(failed);
    const status = json(await tailscale(['status', '--json']));
    const url = String(status?.AuthURL ?? '');
    if (!url.toLowerCase().startsWith(waiting)) continue;
    const id = url.slice(waiting.length);
    if (id === asked.id && Date.now() - asked.at < 60000) continue;
    asked = { id, at: Date.now() };
    secrets.push(id);
    refused = await (ctx.vpn?.join?.(id) ?? Promise.resolve()).then(
      () => '',
      (err: unknown) => ` (${err instanceof Error ? err.message : err})`,
    );
  }
  throw new Error(`not admitted within 3 minutes${refused}: ${ADMISSION}`);
}

/**
 * The tailnet name of a VPN join (`bb-…`, tagged {@link TAG}, running), null when
 * this machine is in none, undefined when the client gave no usable answer.
 * Short limit: it runs inside the 5 s start-hook deadline.
 */
export async function joinedHost(
  uuid?: string | null,
): Promise<string | null | undefined> {
  const status = json(await tailscale(['status', '--json'], 1500));
  const state = String(status?.BackendState);
  if (['Stopped', 'NeedsLogin', 'NeedsMachineAuth'].includes(state))
    return null;
  if (state !== 'Running') return undefined;
  const self = (status?.Self ?? {}) as { HostName?: unknown; Tags?: unknown };
  return typeof self.HostName === 'string' &&
    /^bb-[a-z0-9-]+$/.test(self.HostName) &&
    tagged(self.Tags) &&
    !ofOtherMachine(self.Tags, uuid)
    ? self.HostName
    : null;
}

const tagged = (tags: unknown): tags is unknown[] =>
  Array.isArray(tags) && tags.includes(TAG);

/** Admitted as another machine. A join with the client secret adds no such tag. */
function ofOtherMachine(
  tags: unknown[],
  uuid: string | null | undefined,
): boolean {
  return (
    !!uuid &&
    !tags.includes(OWN_TAG + uuid) &&
    tags.some((tag) => String(tag).startsWith(OWN_TAG))
  );
}

async function vpnState(
  ctx: RunnerContext,
  secret?: string,
): Promise<VpnState> {
  if (!ctx.vpn || !ctx.machineId) return { kind: 'off' };
  const session = await ctx.vpn.session();
  const { login_server: login, machine_uuid: uuid } = session;
  if (login === null) return { kind: 'off' };
  // Also when it is joined: without the opt-in the sync gives it no rule.
  if (session.may_join === false && !secret)
    return {
      kind: 'off',
      reason:
        "its owner did not opt in; tick Private network in the machine's Settings in bakers.build",
    };
  const host = hostIn(session, ctx.machineId);
  const darwin = process.platform === 'darwin';
  const missing = (what: string, fix: string): VpnState => ({
    kind: 'missing',
    text: `vpn: ${what} — ${fix}; ${RERUN}`,
  });
  if (host === null)
    return missing(
      'machine_id gives this machine no valid host name',
      'use at most 59 letters, digits and inner hyphens',
    );
  if (process.platform !== 'linux' && !darwin)
    return missing(
      `Tailscale SSH does not run on ${process.platform}`,
      'use a Linux or macOS machine (https://tailscale.com/kb/1193/tailscale-ssh)',
    );
  if (!(await tailscale(['version'])).ok)
    return missing('the tailscale client is not installed', INSTALL);
  const local = await localState(login);
  if ('error' in local)
    return missing(
      'tailscaled is not running',
      darwin
        ? 'start the Tailscale app'
        : 'start it: sudo systemctl enable --now tailscaled',
    );
  const { prefs, status, running, other } = local;
  const self = (status.Self ?? {}) as { HostName?: unknown; Tags?: unknown };
  if (other !== undefined)
    return missing(
      `this machine is signed in to ${other}, not ${login}`,
      'run `tailscale logout` to let the runner join',
    );
  const sshUser = sshUserOf(session.ssh_user);
  if (sshUser === undefined)
    return missing(
      'the SSH user set for this machine is not a plain local user name',
      "change SSH user in the machine's Settings in bakers.build",
    );
  if (!(await run('id', ['-u', sshUser])).ok)
    return missing(
      `the local user ${sshUser} does not exist`,
      darwin
        ? `create it: sudo sysadminctl -addUser ${sshUser}`
        : `create it: sudo useradd --create-home ${sshUser}`,
    );
  if (running && self.HostName === host) {
    const problem = !tagged(self.Tags)
      ? `without ${TAG}`
      : ofOtherMachine(self.Tags, uuid)
        ? 'as an earlier machine of this name'
        : undefined;
    return problem === undefined
      ? { kind: 'joined', host }
      : missing(
          `this machine is signed in to ${login} ${problem}, so nobody reaches it`,
          'run `tailscale logout` and restart the runner to let it join',
        );
  }
  // Not $USER: a service manager may leave it unset.
  const user = userInfo().username;
  if (!darwin && process.getuid?.() !== 0 && prefs.OperatorUser !== user)
    return missing(
      `tailscaled does not let ${user} run tailscale up`,
      `allow it: sudo tailscale set --operator=${user}`,
    );
  if (!secret && !ctx.vpn.join)
    return missing(
      'client_secret of the Tailscale addon is not set',
      "set it in ~/.bakers/machine.config.js to the runners' OAuth client secret from your VPN operator",
    );
  return {
    kind: 'join',
    login,
    host,
    uuid,
    ...(secret ? { secret } : {}),
  };
}

type Json = Record<string, unknown>;

/** Where the local client is signed in, seen from `login`; `error` is its own message when it does not answer. */
export async function localState(login: string): Promise<
  | { error: string }
  | {
      prefs: Json;
      status: Json;
      running: boolean;
      signedIn: boolean;
      /** The control server it is signed in to, when that is not `login`. */
      other: string | undefined;
    }
> {
  const answers = [
    await tailscale(['debug', 'prefs']),
    await tailscale(['status', '--json']),
  ];
  const [prefs, status] = answers.map(json);
  if (!prefs || !status)
    return { error: answers.find(({ ok }) => !ok)?.stderr.trim() ?? '' };
  const control = String(prefs.ControlURL ?? '').replace(/\/+$/, '');
  const running = status.BackendState === 'Running';
  // Stopped or Starting keeps the sign-in; only a logged-out machine is free to join.
  const signedIn = running || prefs.LoggedOut === false;
  const other =
    signedIn && control.toLowerCase() !== login.toLowerCase()
      ? control
      : undefined;
  return { prefs, status, running, signedIn, other };
}

/** A single-use key for {@link TAG} that expires after 300 s. */
async function mintKey(
  login: string,
  secret: string,
  secrets: string[],
): Promise<string> {
  // The secret reads `<prefix>-client-<id>-<secret>`; Tailscale needs the id, Headscale takes either.
  const id = /^[a-z]+-client-([^-]+)-/.exec(secret)?.[1];
  const tokenRes = await fetch(`${login}/api/v2/oauth/token`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      grant_type: 'client_credentials',
      ...(id ? { client_id: id } : {}),
      client_secret: secret,
    }).toString(),
    signal: AbortSignal.timeout(15000),
  });
  if (!tokenRes.ok)
    throw new Error(
      `the login server refused the OAuth client (HTTP ${tokenRes.status})`,
    );
  const token = ((await tokenRes.json()) as { access_token?: unknown })
    .access_token;
  if (typeof token !== 'string' || !token)
    throw new Error('the login server answered no access token');
  secrets.push(token);
  const keyRes = await fetch(`${login}/api/v2/tailnet/-/keys`, {
    method: 'POST',
    headers: {
      Authorization: `Bearer ${token}`,
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({
      capabilities: {
        devices: {
          create: {
            reusable: false,
            ephemeral: false,
            preauthorized: true,
            tags: [TAG],
          },
        },
      },
      expirySeconds: 300,
    }),
    signal: AbortSignal.timeout(15000),
  });
  if (!keyRes.ok)
    throw new Error(
      `the login server refused a join key (HTTP ${keyRes.status})`,
    );
  const key = ((await keyRes.json()) as { key?: unknown }).key;
  if (typeof key !== 'string' || !key)
    throw new Error('the login server answered no join key');
  return key;
}

interface Ran {
  ok: boolean;
  stdout: string;
  stderr: string;
}

export function tailscale(
  args: string[],
  timeout = 3000,
  signal?: AbortSignal,
): Promise<Ran> {
  return run('tailscale', args, timeout, signal);
}

/** Runs without a shell; the error message (it names the arguments) is never passed on. */
function run(
  file: string,
  args: string[],
  timeout = 3000,
  signal?: AbortSignal,
): Promise<Ran> {
  return new Promise((resolve) => {
    execFile(
      file,
      args,
      { encoding: 'utf8', timeout, maxBuffer: 1 << 20, signal },
      (error, stdout, stderr) =>
        resolve({ ok: !error, stdout: String(stdout), stderr: String(stderr) }),
    );
  });
}

function json(ran: Ran): Json | undefined {
  if (!ran.ok) return undefined;
  try {
    const value = JSON.parse(ran.stdout) as unknown;
    return value && typeof value === 'object' ? (value as Json) : undefined;
  } catch {
    return undefined;
  }
}

/** Hides the secrets, and the login ID in every login URL, whoever's it is. */
function redact(text: string, secrets: readonly string[]): string {
  return secrets.reduce(
    (out, secret) => (secret ? out.split(secret).join('[redacted]') : out),
    text.replace(/(\/register\/)[^\s"']+/gi, '$1[redacted]'),
  );
}
