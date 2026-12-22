import { readFile } from 'node:fs/promises';
import {
  type Device,
  grants,
  type Policy,
  render,
  type Visibility,
} from './policy.js';

export interface Env {
  /** The machine-visibility file bakers writes on a shared volume. */
  VISIBILITY_FILE: string;
  VPN_API_URL: string;
  VPN_API_KEY: string;
  /** The public host of the Headscale this sync writes to. */
  VPN_DOMAIN: string;
}

/** A Headscale user. */
export interface User {
  name: string;
  email?: string;
  provider?: string;
  /** For a bakers sign-in: the issuer, then the account's ID, in a workspace's own network its UUID. */
  providerId?: string;
}

/** A device as Headscale's own API lists it. */
export interface Node {
  id: string;
  /** The host name the machine reports. */
  name: string;
  givenName: string;
  tags?: string[];
  ipAddresses: string[];
  user?: User | null;
}

export type Log = (line: string) => void;

export const TIMEOUT_MS = 10_000;

/** The API answered 4xx, so it did not apply the request. */
export class Refused extends Error {}

/**
 * Syncs forever. A cycle starts only after the previous one ended, so a stalled
 * cycle never writes its older policy over a newer one.
 */
export async function syncLoop(
  env: Env,
  fetch: typeof globalThis.fetch,
  log: Log,
  pause: () => Promise<unknown>,
): Promise<never> {
  for (;;) {
    await syncOnce(env, fetch, log).catch((error: unknown) =>
      log(`sync failed: ${message(error)}`),
    );
    await pause();
  }
}

/**
 * One cycle: read the visibility file and the tailnet, write the rendered policy if it
 * differs from the live one, then delete the devices of accounts that are not
 * active or have another e-mail by now: a rule names an e-mail, which someone else
 * can have taken over. Any read or
 * guard failure writes nothing and logs one line; the next cycle retries. A failed
 * write never stops the deletes.
 */
export async function syncOnce(
  env: Env,
  fetch: typeof globalThis.fetch,
  log: Log,
): Promise<void> {
  const call = caller(`${env.VPN_API_URL}/api`, env.VPN_API_KEY, fetch);
  let visibility: Visibility;
  let devices: Device[];
  let nodes: Node[];
  let live: Partial<Policy>;
  let next: Policy;
  try {
    visibility = await readVisibility(env.VISIBILITY_FILE);
    const answer = (await (await call('/v2/tailnet/-/devices')).json()) as {
      devices?: Device[];
    };
    if (!Array.isArray(answer?.devices))
      throw new Error('the device answer has no device list');
    devices = answer.devices;
    const listed = (await (await call('/v1/node')).json()) as {
      nodes?: Node[];
    };
    if (!Array.isArray(listed?.nodes))
      throw new Error('the node answer has no node list');
    nodes = listed.nodes;
    live = (await (await call('/v2/tailnet/-/acl')).json()) as Partial<Policy>;
    next = render(visibility, devices, log, env.VPN_DOMAIN);
  } catch (error) {
    log(`sync skipped, policy unchanged: ${message(error)}`);
    return;
  }

  await writePolicy(live, next, log, () =>
    call('/v2/tailnet/-/acl', { method: 'POST', body: JSON.stringify(next) }),
  );

  const mails = new Map(
    visibility.accounts.map(({ id, mail }) => [id, mail.toLowerCase()]),
  );
  for (const { id, tags, user } of nodes) {
    // A local Headscale user is the operator's own business.
    if (tags?.length || user?.provider !== 'oidc') continue;
    const account = user.providerId?.split('/').pop() ?? '';
    if (mails.has(account) && mails.get(account) === user.email?.toLowerCase())
      continue;
    const owner = user.email ?? user.name;
    try {
      await call(`/v1/node/${id}`, { method: 'DELETE' });
      log(
        `device ${id} of ${owner} removed: its account is not active or has another e-mail`,
      );
    } catch (error) {
      log(`node delete failed for ${owner} (${id}): ${message(error)}`);
    }
  }
}

/** A client of the Headscale API; an answer other than 2xx throws. */
export function caller(
  base: string,
  key: string,
  fetch: typeof globalThis.fetch,
): (path: string, init?: RequestInit) => Promise<Response> {
  return async (path, init) => {
    const response = await fetch(`${base}${path}`, {
      ...init,
      headers: {
        authorization: `Bearer ${key}`,
        accept: 'application/json',
        'content-type': 'application/json',
      },
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
    if (!response.ok) {
      const answer = `${path} answered ${response.status} ${await response.text()}`;
      throw response.status < 500 ? new Refused(answer) : new Error(answer);
    }
    return response;
  };
}

/** Writes and audits a changed policy; false when the write is not confirmed. */
export async function writePolicy(
  live: Partial<Policy>,
  next: Policy,
  log: Log,
  write: () => Promise<unknown>,
): Promise<boolean> {
  if (canonical(live) === canonical(next)) return true;
  const before = grants(live);
  try {
    await write();
    audit(before, grants(next), log);
    return true;
  } catch (error) {
    if (error instanceof Refused) {
      log(`policy write rejected: ${message(error)}`);
    } else {
      // It may be applied; the next cycle would then see no change to log.
      log(`policy write unconfirmed: ${message(error)}`);
      audit(before, grants(next), log, { unconfirmed: true });
    }
    return false;
  }
}

/** Machine visibility from the file bakers writes; missing or malformed throws. */
async function readVisibility(path: string): Promise<Visibility> {
  const visibility = JSON.parse(await readFile(path, 'utf8')) as Visibility;
  const strings = (list: unknown) =>
    Array.isArray(list) && list.every((item) => typeof item === 'string');
  if (
    !visibility ||
    !Array.isArray(visibility.accounts) ||
    // Every site has an active account, so none is malformed.
    visibility.accounts.length === 0 ||
    !visibility.accounts.every(
      (account) =>
        typeof account?.id === 'string' && typeof account.mail === 'string',
    ) ||
    !Array.isArray(visibility.machines) ||
    !visibility.machines.every(
      (machine) =>
        typeof machine?.machine_id === 'string' &&
        (machine.login_server === null ||
          typeof machine.login_server === 'string') &&
        strings(machine.viewers),
    )
  ) {
    throw new Error(`${path} has an unexpected machine-visibility shape`);
  }
  return visibility;
}

/** JSON with sorted keys, so key order never counts as a change. */
function canonical(value: unknown): string {
  return JSON.stringify(value, (_key, v: unknown) =>
    v && typeof v === 'object' && !Array.isArray(v)
      ? Object.fromEntries(
          Object.entries(v).sort(([a], [b]) => a.localeCompare(b)),
        )
      : v,
  );
}

function audit(
  before: Set<string>,
  after: Set<string>,
  log: Log,
  extra: { unconfirmed?: true } = {},
): void {
  const time = new Date().toISOString();
  const line = (event: string, pair: string) => {
    const [account, machine] = pair.split(' ');
    log(JSON.stringify({ event, account, machine, time, ...extra }));
  };
  for (const pair of after) if (!before.has(pair)) line('grant_added', pair);
  for (const pair of before) if (!after.has(pair)) line('grant_removed', pair);
}

export const message = (error: unknown): string =>
  error instanceof Error ? error.message : String(error);
