import {
  type Device,
  grants,
  MACHINE_TAG,
  type Policy,
  render,
  type Visibility,
} from './policy.js';

export interface Env {
  BAKERS_URL: string;
  /** A managed bakers key, `<client_id>:<secret>`. */
  BAKERS_API_KEY: string;
  VPN_API_URL: string;
  VPN_API_KEY: string;
}

type Log = (line: string) => void;

/**
 * One cycle: read bakers and the tailnet, write the rendered policy if it
 * differs from the live one, then delete blocked accounts' nodes. Any read or
 * guard failure writes nothing and logs one line; the next cycle retries.
 */
export async function syncOnce(
  env: Env,
  fetch: typeof globalThis.fetch,
  log: Log,
): Promise<void> {
  const vpn = {
    authorization: `Bearer ${env.VPN_API_KEY}`,
    accept: 'application/json',
  };
  let visibility: Visibility;
  let devices: Device[];
  let live: Partial<Policy>;
  let next: Policy;
  try {
    visibility = await readBakers(env, fetch);
    devices =
      (
        (await read(
          fetch,
          `${env.VPN_API_URL}/api/v2/tailnet/-/devices`,
          vpn,
        )) as { devices?: Device[] }
      ).devices ?? [];
    live = (await read(
      fetch,
      `${env.VPN_API_URL}/api/v2/tailnet/-/acl`,
      vpn,
    )) as Partial<Policy>;
    next = render(visibility, devices, log);
  } catch (error) {
    log(`sync skipped, policy unchanged: ${message(error)}`);
    return;
  }

  if (canonical(live) !== canonical(next)) {
    const response = await fetch(`${env.VPN_API_URL}/api/v2/tailnet/-/acl`, {
      method: 'POST',
      headers: { ...vpn, 'content-type': 'application/json' },
      body: JSON.stringify(next),
    }).catch((error: unknown) => error);
    if (!(response instanceof Response) || !response.ok) {
      const why =
        response instanceof Response
          ? `${response.status} ${await response.text()}`
          : message(response);
      log(`policy write rejected: ${why}`);
      return;
    }
    audit(grants(live), grants(next), log);
  }

  const blocked = new Set(visibility.blocked.map((mail) => mail.toLowerCase()));
  for (const device of devices) {
    if (
      (device.tags ?? []).includes(MACHINE_TAG) ||
      !blocked.has(device.user.toLowerCase())
    )
      continue;
    const response = await fetch(
      `${env.VPN_API_URL}/api/v2/device/${encodeURIComponent(device.id)}`,
      {
        method: 'DELETE',
        headers: vpn,
      },
    ).catch((error: unknown) => error);
    if (!(response instanceof Response) || !response.ok) {
      log(
        `node delete failed for ${device.user} (${device.id}): ${response instanceof Response ? response.status : message(response)}`,
      );
    }
  }
}

/** Machine visibility from bakers, through a client_credentials token of the managed key. */
async function readBakers(
  env: Env,
  fetch: typeof globalThis.fetch,
): Promise<Visibility> {
  const separator = env.BAKERS_API_KEY.indexOf(':');
  const token = (await read(
    fetch,
    `${env.BAKERS_URL}/oauth/token`,
    { 'content-type': 'application/x-www-form-urlencoded' },
    {
      method: 'POST',
      body: new URLSearchParams({
        grant_type: 'client_credentials',
        client_id: env.BAKERS_API_KEY.slice(0, separator),
        client_secret: env.BAKERS_API_KEY.slice(separator + 1),
      }).toString(),
    },
  )) as { access_token?: string };
  const body = (await read(
    fetch,
    `${env.BAKERS_URL}/jsonapi/bakers/machine-visibility`,
    {
      authorization: `Bearer ${token.access_token}`,
      accept: 'application/vnd.api+json',
    },
  )) as { data?: { attributes?: Visibility }[] };
  const attributes = body.data?.[0]?.attributes;
  const strings = (list: unknown) =>
    Array.isArray(list) && list.every((item) => typeof item === 'string');
  if (
    !attributes ||
    !strings(attributes.blocked) ||
    !Array.isArray(attributes.machines) ||
    !attributes.machines.every(
      (machine) =>
        typeof machine?.machine_id === 'string' && strings(machine.viewers),
    )
  ) {
    throw new Error('bakers answered an unexpected machine-visibility shape');
  }
  return attributes;
}

async function read(
  fetch: typeof globalThis.fetch,
  url: string,
  headers: Record<string, string>,
  init: RequestInit = {},
): Promise<unknown> {
  const response = await fetch(url, { ...init, headers });
  if (!response.ok)
    throw new Error(
      `${init.method ?? 'GET'} ${url} answered ${response.status}`,
    );
  return response.json();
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

function audit(before: Set<string>, after: Set<string>, log: Log): void {
  const time = new Date().toISOString();
  const line = (event: string, pair: string) => {
    const [account, machine] = pair.split(' ');
    log(JSON.stringify({ event, account, machine, time }));
  };
  for (const pair of after) if (!before.has(pair)) line('grant_added', pair);
  for (const pair of before) if (!after.has(pair)) line('grant_removed', pair);
}

const message = (error: unknown): string =>
  error instanceof Error ? error.message : String(error);
