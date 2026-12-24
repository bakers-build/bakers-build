import { grants, type Policy, sshUsers } from './policy.js';

/** A Headscale user. */
export interface User {
  name: string;
  email?: string;
  provider?: string;
  /** For a bakers sign-in: the issuer, then the account's UUID. */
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
  const audit = (extra?: { unconfirmed: true }) =>
    logChanges(live, next, log, extra);
  try {
    await write();
    audit();
    return true;
  } catch (error) {
    if (error instanceof Refused) {
      log(`policy write rejected: ${message(error)}`);
    } else {
      // It may be applied; the next cycle would then see no change to log.
      log(`policy write unconfirmed: ${message(error)}`);
      audit({ unconfirmed: true });
    }
    return false;
  }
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

function logChanges(
  live: Partial<Policy>,
  next: Policy,
  log: Log,
  extra: { unconfirmed?: true } = {},
): void {
  const [before, after] = [grants(live), grants(next)];
  const time = new Date().toISOString();
  const line = (event: string, pair: string) => {
    const [account, machine] = pair.split(' ');
    log(JSON.stringify({ event, account, machine, time, ...extra }));
  };
  for (const pair of after) if (!before.has(pair)) line('grant_added', pair);
  for (const pair of before) if (!after.has(pair)) line('grant_removed', pair);
  const users = sshUsers(live);
  for (const [machine, to] of sshUsers(next)) {
    const from = users.get(machine);
    if (from !== undefined && from !== to) {
      const event = 'ssh_user_changed';
      log(JSON.stringify({ event, machine, from, to, time, ...extra }));
    }
  }
}

export const message = (error: unknown): string =>
  error instanceof Error ? error.message : String(error);
