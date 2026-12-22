/**
 * What bakers writes: per machine the login server of its network and the
 * e-mails that may see it, plus the active accounts.
 */
export interface Visibility {
  machines: {
    machine_id: string;
    login_server: string | null;
    viewers: string[];
  }[];
  /** `id` is the subject of the account's sign-in to this network. */
  accounts: { id: string; mail: string }[];
}

/** One tailnet node as the Tailscale API lists it. */
export interface Device {
  id: string;
  name: string;
  user: string;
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

/** The node name of a machine. */
export const hostOf = (machineId: string): string =>
  `bb-${machineId.toLowerCase()}`;

/**
 * Renders the complete policy: deny by default, per viewer and machine one
 * port-22 accept, and per viewer one ssh accept as `bakers`. An odd machine or
 * viewer is skipped and logged, so every other revocation still applies; a
 * machine of another network than `domain` is none of this policy's business. Throws
 * when the result could grant more than that, so the caller writes nothing.
 */
export function render(
  visibility: Pick<Visibility, 'machines'>,
  devices: Device[],
  log: (line: string) => void,
  domain: string,
): Policy {
  // Full replace must keep the tag ownerless, so no user can claim a machine's tag.
  const policy: Policy = {
    tagOwners: { [MACHINE_TAG]: [] },
    hosts: {},
    acls: [],
    ssh: [],
  };
  const sshUsers = new Set<string>();
  const here = domain.toLowerCase();
  // Owners register IDs independently, so a duplicate could open another owner's node.
  // A machine of an unknown network may own that node too, so it counts as well.
  const registered = new Map<string, number>();
  for (const { machine_id, login_server } of visibility.machines) {
    if ((serverHost(login_server) ?? here) !== here) continue;
    registered.set(
      hostOf(machine_id),
      (registered.get(hostOf(machine_id)) ?? 0) + 1,
    );
  }
  const machines = visibility.machines
    .filter(({ login_server }) => serverHost(login_server) === here)
    .sort((a, b) => a.machine_id.localeCompare(b.machine_id));
  for (const machine of machines) {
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
      sshUsers.add(viewer);
    }
  }
  // Headscale rejects a host alias as ssh dst; the per-host acls rule above still gates port 22.
  for (const viewer of [...sshUsers].sort()) {
    policy.ssh.push({
      action: 'accept',
      src: [viewer],
      dst: [MACHINE_TAG],
      users: ['bakers'],
    });
  }
  assertNarrow(policy);
  return policy;
}

/** The host a login server URL names; null when it is missing or unreadable. */
export function serverHost(url: string | null): string | null {
  return url !== null && URL.canParse(url) ? new URL(url).host || null : null;
}

/** The guard: e-mail sources only, port 22 only, tailnet IPv4 hosts only. */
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
