import { readFile, writeFile } from 'node:fs/promises';
import {
  type Device,
  HOST_LABEL,
  hostOf,
  MACHINE_TAG,
  type Policy,
  render,
  serverHost,
} from './policy.js';
import {
  caller,
  type Log,
  message,
  type Node,
  Refused,
  type User,
  writePolicy,
} from './sync.js';

/** What bakers answers for one workspace; people are account UUIDs. */
export interface NetworkData {
  /** The workspace's UUID. */
  workspace: string;
  /** Null once an admin cleared it. */
  login_server: string | null;
  machines: {
    machine_id: string;
    /** The machine's own ID; a later machine can take the same `machine_id`. */
    uuid: string;
    viewers: string[];
    /** The waiting Tailscale login of the machine's runner. */
    login_id: string | null;
  }[];
  members: string[];
}

/** An answer only a person can resolve: it ends the sync. */
export class Stop extends Error {}

/** The local Headscale user a machine is registered under before it is tagged. */
const MACHINE_USER = 'bb-machines';

const UUID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/;

const tagOf = (uuid: string): string => `tag:bb-m-${uuid}`;

/**
 * One cycle for a workspace's own Headscale: write the access rules, delete the
 * devices of accounts that left, admit waiting machines, then keep one correctly
 * named node per machine. A failed or malformed read changes nothing.
 *
 * `file` remembers the workspace and its login server from the first cycle on; the
 * API key goes to that address only.
 *
 * `handled` keeps the logins already used, across cycles. A login ID is never logged.
 */
export async function syncNetworkOnce(
  apiKey: string,
  issuer: string,
  file: string,
  read: (workspace?: string) => Promise<unknown>,
  fetch: typeof globalThis.fetch,
  log: Log,
  handled: Set<string>,
): Promise<void> {
  const skip = (error: unknown) =>
    log(`sync skipped, policy unchanged: ${message(error)}`);
  let data: Network;
  try {
    data = await network(file, read);
  } catch (error) {
    if (error instanceof Stop) throw error;
    skip(error);
    return;
  }
  const call = caller(`${data.login_server}/api/v1`, apiKey, fetch);
  const list = async <T>(path: string, key: string): Promise<T[]> => {
    const answer = (await (await call(path)).json()) as Record<string, T[]>;
    if (!Array.isArray(answer?.[key]))
      throw new Error(`${path} answered no ${key}`);
    return answer[key];
  };
  const attempt = (what: string, action: Promise<unknown>) =>
    action.then(
      () => true,
      (error: unknown) => {
        log(`${what} failed: ${message(error)}`);
        return false;
      },
    );
  const uuidOf = (user?: User | null): string | null =>
    user?.provider === 'oidc' && user.providerId?.startsWith(issuer)
      ? user.providerId.slice(issuer.length)
      : null;

  let nodes: Node[];
  let users: User[];
  let live: Partial<Policy>;
  let next: Policy;
  try {
    [nodes, users, live] = await Promise.all([
      list<Node>('/node', 'nodes'),
      list<User>('/user', 'users'),
      livePolicy(call),
    ]);
    next = rules(data, nodes, users, uuidOf, log);
  } catch (error) {
    skip(error);
    return;
  }

  const written = await writePolicy(live, next, log, () =>
    call('/policy', {
      method: 'PUT',
      body: JSON.stringify({ policy: JSON.stringify(next) }),
    }),
  );

  const members = new Set(data.members);
  for (const node of nodes) {
    if (node.tags?.length) continue;
    if (node.user?.name === MACHINE_USER && !node.user.provider) {
      await attempt(
        `removing the untagged node ${node.id}`,
        call(`/node/${node.id}`, { method: 'DELETE' }),
      );
      continue;
    }
    const uuid = uuidOf(node.user);
    if (uuid === null || members.has(uuid)) continue;
    await attempt(
      `removing device ${node.id} of account ${uuid}`,
      call(`/node/${node.id}`, { method: 'DELETE' }),
    );
  }

  // Headscale sets a machine's own tag only once the policy names it.
  if (!written) return;

  const offered = new Set(data.machines.map(({ login_id }) => login_id));
  for (const id of handled) if (!offered.has(id)) handled.delete(id);
  for (const { machine_id, uuid, login_id } of data.machines) {
    const tag = tagOf(uuid);
    if (login_id === null || handled.has(login_id) || !(tag in next.tagOwners))
      continue;
    try {
      await ensureMachineUser(users, call);
      const node = await register(login_id, call, handled);
      const named = node.name.toLowerCase() === hostOf(machine_id);
      if (!named)
        log(`machine ${machine_id} did not join: the login is of ${node.name}`);
      const tagged =
        named &&
        (await attempt(
          `tagging machine ${machine_id}`,
          call(`/node/${node.id}/tags`, {
            method: 'POST',
            body: JSON.stringify({ tags: [MACHINE_TAG, tag] }),
          }),
        ));
      if (tagged) {
        nodes = nodes.filter(({ id }) => id !== node.id);
        nodes.push({ ...node, tags: [MACHINE_TAG, tag] });
        log(`machine ${machine_id} joined`);
      } else {
        await attempt(
          `removing the untagged node ${node.id}`,
          call(`/node/${node.id}`, { method: 'DELETE' }),
        );
      }
    } catch (error) {
      const why = message(error).replaceAll(login_id, '<login>');
      log(`machine ${machine_id} did not join: ${why}`);
    }
  }

  for (const { machine_id, uuid } of data.machines) {
    // Node IDs count up, so the last one is the machine's latest join.
    const own = nodesOf(uuid, nodes).sort(
      (a, b) => Number(a.id) - Number(b.id),
    );
    const latest = own.pop();
    for (const old of own) {
      await attempt(
        `removing the older node ${old.id} of machine ${machine_id}`,
        call(`/node/${old.id}`, { method: 'DELETE' }),
      );
    }
    if (latest && latest.givenName !== hostOf(machine_id)) {
      // A removed machine of the same name may still hold it; names are unique.
      const holder = nodes.find(
        ({ givenName, tags }) =>
          givenName === hostOf(machine_id) &&
          tags?.includes(MACHINE_TAG) &&
          !tags.includes(tagOf(uuid)),
      );
      if (holder) {
        await attempt(
          `renaming node ${holder.id} to old-${holder.id}`,
          call(`/node/${holder.id}/rename/old-${holder.id}`, {
            method: 'POST',
          }),
        );
      }
      await attempt(
        `renaming node ${latest.id} to ${hostOf(machine_id)}`,
        call(`/node/${latest.id}/rename/${hostOf(machine_id)}`, {
          method: 'POST',
        }),
      );
    }
  }
}

type Network = NetworkData & { login_server: string };

/**
 * What bakers answers, for the remembered login server only. An admin of the
 * workspace can change the address, but must not get the API key that way.
 */
async function network(
  file: string,
  read: (workspace?: string) => Promise<unknown>,
): Promise<Network> {
  const known = await remembered(file);
  const data = parse(await read(known?.workspace));
  if (data.login_server === null) {
    if (!known) throw new Error('the workspace names no VPN login server');
    // Cleared: nobody keeps access and nothing joins.
    const machines = data.machines.map((machine) => ({
      ...machine,
      viewers: [],
      login_id: null,
    }));
    return { ...data, machines, login_server: known.login_server };
  }
  const login_server = originOf(data.login_server);
  if (!known)
    await writeFile(
      file,
      `${JSON.stringify({ workspace: data.workspace, login_server }, null, 2)}\n`,
      { mode: 0o600, flag: 'wx' },
    );
  else if (known.login_server !== login_server)
    throw new Error(
      `the VPN login server changed from ${known.login_server} to ${login_server}, which gets no request; if that is right, set login_server to it in ${file}`,
    );
  return { ...data, login_server };
}

/** The workspace and login server of the first cycle; undefined before it. */
async function remembered(
  file: string,
): Promise<{ workspace: string; login_server: string } | undefined> {
  let text: string;
  try {
    text = await readFile(file, 'utf8');
  } catch (error) {
    if ((error as NodeJS.ErrnoException).code === 'ENOENT') return undefined;
    throw error;
  }
  try {
    const { workspace, login_server } = JSON.parse(text);
    if (!UUID.test(workspace)) throw new Error('no workspace UUID');
    return { workspace, login_server: originOf(login_server) };
  } catch (error) {
    throw new Error(`${file} is not readable: ${message(error)}`);
  }
}

/** Scheme, host and port; throws for anything but https, which would show the API key. */
function originOf(server: string): string {
  const url = new URL(server);
  if (url.protocol !== 'https:') throw new Error(`${server} is not https`);
  return url.origin;
}

/** The policy: a rule needs the machine's own tag, its right name, and a known viewer. */
function rules(
  data: Network,
  nodes: Node[],
  users: User[],
  uuidOf: (user: User) => string | null,
  log: Log,
): Policy {
  const mails = new Map<string, string>();
  for (const user of users) {
    const uuid = uuidOf(user);
    if (uuid === null || !user.email) continue;
    // Headscale resolves a rule's source by e-mail or name, so it must fit one user.
    const mail = user.email.toLowerCase();
    const same = users.filter(({ email, name }) =>
      [email?.toLowerCase(), name.toLowerCase()].includes(mail),
    );
    if (same.length === 1) mails.set(uuid, user.email);
    else log(`skip viewer ${mail}: ${same.length} Headscale users match it`);
  }
  const devices: Device[] = data.machines.flatMap(({ machine_id, uuid }) => {
    const own = nodesOf(uuid, nodes);
    return own.length === 1
      ? own
          .filter(({ givenName }) => givenName === hostOf(machine_id))
          .map(({ id, givenName, tags, ipAddresses }) => ({
            id,
            name: givenName,
            user: '',
            addresses: ipAddresses,
            ...(tags ? { tags } : {}),
          }))
      : [];
  });
  const policy = render(
    {
      machines: data.machines.map(({ machine_id, viewers }) => ({
        machine_id,
        login_server: data.login_server,
        viewers: viewers.flatMap((uuid) => mails.get(uuid) ?? []),
      })),
    },
    devices,
    log,
    serverHost(data.login_server) ?? '',
  );
  for (const { machine_id, uuid } of data.machines) {
    if (HOST_LABEL.test(machine_id.toLowerCase()))
      policy.tagOwners[tagOf(uuid)] = [];
  }
  return policy;
}

const nodesOf = (uuid: string, nodes: Node[]): Node[] =>
  nodes.filter(
    ({ tags }) => tags?.includes(MACHINE_TAG) && tags.includes(tagOf(uuid)),
  );

type Call = ReturnType<typeof caller>;

/** The stored policy; a new Headscale has none and answers 500. */
async function livePolicy(call: Call): Promise<Partial<Policy>> {
  let text: string;
  try {
    text = ((await (await call('/policy')).json()) as { policy: string })
      .policy;
  } catch (error) {
    if (message(error).includes('acl policy not found')) return {};
    throw error;
  }
  try {
    return (JSON.parse(text) as Partial<Policy> | null) ?? {};
  } catch {
    // Written by hand with comments; the sync replaces it.
    return {};
  }
}

async function ensureMachineUser(users: User[], call: Call): Promise<void> {
  const named = users.filter(({ name }) => name === MACHINE_USER);
  if (named.length === 0) {
    await call('/user', {
      method: 'POST',
      body: JSON.stringify({ name: MACHINE_USER }),
    });
    users.push({ name: MACHINE_USER });
  } else if (named.length > 1 || named[0]?.provider) {
    throw new Error(`a signed-in account is named ${MACHINE_USER}`);
  }
}

/** Uses up a waiting login. Only an unclear answer leaves it for the next cycle. */
async function register(
  loginId: string,
  call: Call,
  handled: Set<string>,
): Promise<Node> {
  try {
    const response = await call('/auth/register', {
      method: 'POST',
      body: JSON.stringify({ user: MACHINE_USER, authId: loginId }),
    });
    handled.add(loginId);
    return ((await response.json()) as { node: Node }).node;
  } catch (error) {
    if (error instanceof Refused) handled.add(loginId);
    throw error;
  }
}

/** Checks what bakers answered. Every workspace has a member, so none is malformed. */
function parse(answer: unknown): NetworkData {
  const data = answer as NetworkData | null | undefined;
  const strings = (value: unknown) =>
    Array.isArray(value) && value.every((item) => typeof item === 'string');
  if (
    !data ||
    typeof data.workspace !== 'string' ||
    !UUID.test(data.workspace) ||
    (data.login_server !== null && typeof data.login_server !== 'string') ||
    !strings(data.members) ||
    data.members.length === 0 ||
    !Array.isArray(data.machines) ||
    !data.machines.every(
      (machine) =>
        typeof machine?.machine_id === 'string' &&
        typeof machine.uuid === 'string' &&
        UUID.test(machine.uuid) &&
        strings(machine.viewers) &&
        (machine.login_id === null || typeof machine.login_id === 'string'),
    )
  )
    throw new Error('bakers answered no network data');
  return data;
}
