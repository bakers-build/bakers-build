/** A machine and the e-mails that may see it. */
export interface Machine {
  machine_id: string;
  uuid: string;
  viewers: string[];
  /** As bakers answered it: unchecked, and absent from an older server. */
  ssh_user?: unknown;
}

/** One tailnet node. */
export interface Device {
  id: string;
  name: string;
  addresses: string[];
  tags?: string[];
}

interface Rule {
  action: 'accept';
  src: string[];
  dst: string[];
  users?: string[];
}

export interface Policy {
  tagOwners: Record<string, string[]>;
  hosts: Record<string, string>;
  acls: Rule[];
  ssh: Rule[];
}

export const MACHINE_TAG = 'tag:bb-machine';
export const HOST_LABEL = /^[a-z0-9]([a-z0-9-]{0,57}[a-z0-9])?$/;
const EMAIL = /^[^\s@*:,]+@[^\s@*:,]+\.[^\s@*:,]+$/;

/** A machine's own tag, which only the sync gives. */
export const tagOf = (uuid: string): string => `tag:bb-m-${uuid}`;

/**
 * The local user SSH signs in as: `bakers` when the server names none, undefined
 * for anything but a plain local user name. The server checks the same; whoever
 * writes a rule must not rely on that.
 */
export function sshUserOf(value: unknown): string | undefined {
  if (value === undefined) return 'bakers';
  return typeof value === 'string' &&
    /^(?!root$)[a-z_][a-z0-9._-]{0,31}$/i.test(value)
    ? value
    : undefined;
}

/** The node name of a machine. */
export const hostOf = (machineId: string): string =>
  `bb-${machineId.toLowerCase()}`;

/**
 * Renders the complete policy: deny by default, per viewer and machine one
 * port-22 accept, and per machine one ssh accept as its one user. An odd machine or
 * viewer is skipped and logged, so every other revocation still applies. Throws
 * when the result could grant more than that, so the caller writes nothing.
 */
export function render(
  machines: Machine[],
  devices: Device[],
  log: (line: string) => void,
): Policy {
  // Full replace must keep the tag ownerless, so no user can claim a machine's tag.
  const policy: Policy = {
    tagOwners: { [MACHINE_TAG]: [] },
    hosts: {},
    acls: [],
    ssh: [],
  };
  // Owners register IDs independently, so a duplicate could open another owner's node.
  const registered = new Map<string, number>();
  for (const { machine_id } of machines) {
    registered.set(
      hostOf(machine_id),
      (registered.get(hostOf(machine_id)) ?? 0) + 1,
    );
  }
  const sorted = [...machines].sort((a, b) =>
    a.machine_id.localeCompare(b.machine_id),
  );
  for (const machine of sorted) {
    const { machine_id } = machine;
    if ((registered.get(hostOf(machine_id)) ?? 0) > 1) {
      log(`skip machine ${machine_id}: its ID is registered more than once`);
      continue;
    }
    const viewers = machine.viewers.filter((viewer) => {
      if (EMAIL.test(viewer)) return true;
      log(`skip viewer ${viewer} of machine ${machine_id}: not an e-mail`);
      return false;
    });
    if (viewers.length === 0) continue;
    if (!HOST_LABEL.test(machine_id.toLowerCase())) {
      log(`skip machine ${machine_id}: not a valid host label`);
      continue;
    }
    const user = sshUserOf(machine.ssh_user);
    if (user === undefined) {
      log(
        `skip machine ${machine_id}: its SSH user is not a plain local user name`,
      );
      continue;
    }
    const host = hostOf(machine_id);
    const nodes = devices.filter(
      (device) =>
        device.name.split('.')[0]?.toLowerCase() === host &&
        (device.tags ?? []).includes(MACHINE_TAG),
    );
    if (nodes.length !== 1) {
      if (nodes.length > 1)
        log(`skip machine ${machine_id}: ${nodes.length} nodes named ${host}`);
      continue;
    }
    // shortcut: IPv4 only, as Headscale assigns both families by default; add IPv6 for v6-only tailnets.
    const ip = nodes[0]?.addresses.find((address) => !address.includes(':'));
    if (!ip) {
      log(`skip machine ${machine_id}: node ${host} has no IPv4 address`);
      continue;
    }
    policy.hosts[host] = `${ip}/32`;
    for (const viewer of viewers.sort()) {
      policy.acls.push({
        action: 'accept',
        src: [viewer],
        dst: [`${host}:22`],
      });
    }
    // Headscale rejects a host alias as ssh dst; a shared tag would open this user everywhere.
    policy.ssh.push({
      action: 'accept',
      src: viewers,
      dst: [tagOf(machine.uuid)],
      users: [user],
    });
  }
  assertNarrow(policy);
  return policy;
}

/** The guard: e-mail sources only, port 22 only, tailnet IPv4 hosts only, ssh to one machine as one user. */
function assertNarrow(policy: Policy): void {
  const fail = (why: string): never => {
    throw new Error(`refusing to write the policy: ${why}`);
  };
  if (JSON.stringify(policy).includes('*')) fail('wildcard');
  for (const [host, cidr] of Object.entries(policy.hosts)) {
    if (!inTailnet(cidr))
      fail(`host ${host} at ${cidr} is outside 100.64.0.0/10`);
  }
  for (const rule of [...policy.acls, ...policy.ssh]) {
    for (const src of rule.src)
      if (!EMAIL.test(src)) fail(`source ${src} is not an e-mail`);
  }
  for (const rule of policy.acls) {
    for (const dst of rule.dst)
      if (!/^bb-[a-z0-9-]+:22$/.test(dst))
        fail(`destination ${dst} is not port 22`);
  }
  for (const { dst, users } of policy.ssh) {
    if (dst.length !== 1 || !/^tag:bb-m-[0-9a-f-]{36}$/.test(dst[0] ?? ''))
      fail(`ssh destination ${dst} is not one machine`);
    if (users?.length !== 1 || sshUserOf(users[0]) === undefined)
      fail(`ssh users ${users} are not one plain local user`);
  }
}

function inTailnet(cidr: string): boolean {
  const match = /^100\.(\d+)\.(\d+)\.(\d+)\/32$/.exec(cidr);
  return (
    match !== null &&
    Number(match[1]) >= 64 &&
    Number(match[1]) <= 127 &&
    match.slice(2).every((octet) => Number(octet) <= 255)
  );
}

/** The SSH user of each machine a policy names, by the machine's UUID. */
export function sshUsers(policy: {
  ssh?: Partial<Rule>[];
}): Map<string, string> {
  const users = new Map<string, string>();
  for (const rule of policy.ssh ?? []) {
    for (const dst of rule.dst ?? []) {
      if (dst.startsWith(tagOf('')))
        users.set(dst.slice(tagOf('').length), String(rule.users));
    }
  }
  return users;
}

/** The (account, machine) pairs a policy grants, as `account machine` strings. */
export function grants(policy: { acls?: Partial<Rule>[] }): Set<string> {
  const pairs = new Set<string>();
  for (const rule of policy.acls ?? []) {
    for (const src of rule.src ?? []) {
      for (const dst of rule.dst ?? [])
        pairs.add(`${src} ${dst.replace(/^bb-/, '').replace(/:22$/, '')}`);
    }
  }
  return pairs;
}
