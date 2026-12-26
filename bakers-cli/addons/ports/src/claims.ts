// BB-676 Task 2 (spec v2 split) — claim raw observations into named,
// tunnel-ready services. A claimer consumes raw IDENTITIES (array indices
// into one `RawDiscovery` pass), never a global port number: two containers
// or two site rules can share a port, so "port already seen" would silently
// merge them. Claimers run in precedence order (configured processes, the
// configured claimer packages, then the opt-in all-Node rule — specific
// before broad); each receives only what the previous claimer left in
// `remaining`.
//
// This package owns naming/reconciliation and the process claimers (host
// processes matched by the ports addon's `services` settings, no Docker
// call). Which processes are tunnelled is configuration, not code here; an
// unmatched listener stays unclaimed — still no numeric-port fallback.
// Container discovery and claiming belong to claimer packages named in
// `with.claimers` (a `Claimer` each, see below): ports fires no `docker`
// call itself and knows no runtime's conventions.

import { discoverHostPorts, type HostDiscoveryDeps } from './discovery.js';
import {
  DEFAULT_STORYBOOK,
  LABEL_RE,
  type ServiceRules,
} from './service-config.js';
import type {
  ClaimContext,
  ClaimedDiscovery,
  ClaimedService,
  HttpProbe,
  RawDiscovery,
  RawPort,
} from './types.js';

export type {
  ClaimContext,
  ClaimedDiscovery,
  ClaimedService,
  ClaimStatus,
  HttpProbe,
  TunnelRule,
} from './types.js';

/** What a claimer's `discover` may call: a bounded command exec and a plain
 *  file read (`null` for a missing file). */
export type ClaimerDeps = Pick<HostDiscoveryDeps, 'run'> & ConfigFileDeps;

/** One claimer's own observations for a pass, plus the private `context` its
 *  `claim` reads back (merged into the `ClaimContext` it is handed). */
export interface ClaimerDiscovery<C extends object = object>
  extends RawDiscovery {
  readonly context?: C;
}

/** The contract a claimer package exports as `claimer` (named in the ports
 *  entry's `with.claimers`). `claim` takes the raw indices it owns out of
 *  `remaining` and returns their services. */
export interface Claimer<C extends object = object> {
  discover(worktree: string, deps: ClaimerDeps): Promise<ClaimerDiscovery<C>>;
  claim(
    raw: readonly RawPort[],
    remaining: Set<number>,
    ctx: ClaimContext & Partial<C>,
  ): ClaimedService[];
}

const TICKET_RE = /^[a-z][a-z0-9]*(?:-[a-z0-9]+)*-\d+$/;

/**
 * `https://<lowercase-ticket>-<key>.<zone>` — pure, no I/O (spec: naming stays
 * a pure exported function). Throws on an invalid ticket, key, zone or a
 * combined label over 63 bytes; never truncates.
 */
export function publicHostname(
  ticket: string,
  key: string,
  zone: string,
): string {
  if (!zone || /[:/*]/.test(zone) || zone.includes('://')) {
    throw new Error(`invalid zone (must be a bare hostname): ${zone}`);
  }
  const t = ticket.toLowerCase();
  if (!TICKET_RE.test(t)) {
    throw new Error(
      `invalid ticket identifier (expected project-key-number): ${ticket}`,
    );
  }
  const k = key.toLowerCase();
  if (!LABEL_RE.test(k)) {
    throw new Error(`invalid service key (must be a DNS-safe label): ${key}`);
  }
  const label = `${t}-${k}`;
  if (Buffer.byteLength(label, 'utf8') > 63) {
    throw new Error(`combined label exceeds 63 bytes: ${label}`);
  }
  return `${label}.${zone}`;
}

/** The Node default inspector port. */
const INSPECTOR_DEFAULT_PORT = 9229;
const INSPECT_FLAG_RE = /^--inspect(-brk|-wait|-port)?(?:=(.*))?$/;
const PORT_VALUE_RE = /^(?:.*:)?(\d+)$/;

/**
 * Inspector ports a command line names: `--inspect`, `--inspect-brk`,
 * `--inspect-wait` or `--inspect-port`, as `=port`, `=host:port` or a separate
 * argument; a bare `--inspect*` means the default 9229. Pure, for tests.
 */
export function inspectorPorts(cmdline: string): number[] {
  const tokens = cmdline.split(/\s+/);
  const ports: number[] = [];
  tokens.forEach((token, i) => {
    const flag = INSPECT_FLAG_RE.exec(token);
    if (!flag) return;
    const value = flag[2] ?? tokens[i + 1] ?? '';
    const port = PORT_VALUE_RE.exec(value)?.[1];
    if (port !== undefined) ports.push(Number(port));
    else if (flag[2] === undefined && flag[1] !== '-port')
      ports.push(INSPECTOR_DEFAULT_PORT);
  });
  return ports;
}

/** Where a listener answers HTTP: loopback for a loopback or wildcard
 *  bind, else the bound address. */
function probeOrigin(p: RawPort): string {
  const a = p.hostAddress ?? '';
  if (a.includes(':'))
    return a === '::' || a === '::1'
      ? `[::1]:${p.hostPort}`
      : `[${a}]:${p.hostPort}`;
  const loopback =
    a === '' ||
    a === '*' ||
    a === '0.0.0.0' ||
    a === 'localhost' ||
    a.startsWith('127.');
  return `${loopback ? '127.0.0.1' : a}:${p.hostPort}`;
}

/** Includes the first `fetch` of a cold `node` on a loaded machine. */
const PROBE_TIMEOUT_MS = 2_000;

type InspectorVerdict = 'inspector' | 'http' | 'unchecked' | null;

/** Probe `/json/version`: `'inspector'` for a Node inspector, `null` for no
 *  HTTP answer at all, `'unchecked'` when the probe could not run or timed out, else `'http'`. */
async function probeInspector(
  p: RawPort,
  probe: HttpProbe,
): Promise<InspectorVerdict> {
  let result: Awaited<ReturnType<HttpProbe>>;
  try {
    result = await probe(`http://${probeOrigin(p)}/json/version`, {
      timeoutMs: PROBE_TIMEOUT_MS,
    });
  } catch {
    return 'unchecked';
  }
  if (!result) return null;
  try {
    const browser = (JSON.parse(result.body) as { Browser?: unknown }).Browser;
    if (typeof browser === 'string' && browser.startsWith('node.js/'))
      return 'inspector';
  } catch {
    // Not JSON: an ordinary HTTP server.
  }
  return 'http';
}

/** A loopback `/index.json` answering as a Storybook v5 static build. */
async function isStaticStorybook(
  p: RawPort,
  probe: HttpProbe,
): Promise<boolean> {
  let result: Awaited<ReturnType<HttpProbe>>;
  try {
    result = await probe(`http://127.0.0.1:${p.hostPort}/index.json`, {
      timeoutMs: PROBE_TIMEOUT_MS,
    });
  } catch {
    return false;
  }
  if (!result || !result.ok) return false;
  try {
    const b = JSON.parse(result.body) as { v?: unknown; entries?: unknown };
    return b.v === 5 && !!b.entries && typeof b.entries === 'object';
  } catch {
    return false;
  }
}

function processClaim(key: string, claim: string, p: RawPort): ClaimedService {
  return {
    key,
    claim,
    status: 'healthy',
    local: `http://127.0.0.1:${p.hostPort}`,
    rawPorts: [p],
    rules: [
      {
        key,
        service: `http://127.0.0.1:${p.hostPort}`,
        // Dev servers (Vite, VitePress, Storybook) reject a foreign Host.
        hostHeader: `localhost:${p.hostPort}`,
      },
    ],
  };
}

/**
 * The process claimers over one pass: an inspector exclusion, then each
 * configured entry in order (a match on the command line; the entry keyed
 * `storybook` also claims a loopback static build by its `/index.json`).
 * Further matches of one entry get `<key>-<port>`. Only worktree-owned host
 * listeners are considered. Each listener a claimer would take is first
 * checked for a Node inspector (port 9229, an `--inspect*` flag of its own
 * process, or a `/json/version` probe) and stays unclaimed when it is one.
 */
async function claimProcesses(
  raw: readonly RawPort[],
  remaining: Set<number>,
  ctx: ClaimContext,
  rules: ServiceRules,
): Promise<{
  services: ClaimedService[];
  allNode: () => Promise<ClaimedService[]>;
}> {
  const hosts = [...remaining].filter(
    (i) => raw[i]!.hostPort !== undefined && raw[i]!.containerId === undefined,
  );
  // Inspectors are never claimed but stay listed as unclaimed.
  const blocked = new Set(
    hosts.filter((i) => {
      const p = raw[i]!;
      return (
        p.hostPort === INSPECTOR_DEFAULT_PORT ||
        inspectorPorts(p.cmdline ?? '').includes(p.hostPort!)
      );
    }),
  );
  const probed = new Map<number, Promise<InspectorVerdict>>();
  const answer = (i: number) => {
    let r = probed.get(i);
    if (!r) {
      r = probeInspector(raw[i]!, ctx.probe);
      probed.set(i, r);
    }
    return r;
  };
  const free = () => hosts.filter((i) => remaining.has(i) && !blocked.has(i));
  // The listeners of `matched` the probe verdict lets through, by port.
  const take = async (
    matched: number[],
    keep: (r: InspectorVerdict) => boolean,
  ) => {
    const verdicts = await Promise.all(matched.map(answer));
    const ok = matched.filter((_, n) => keep(verdicts[n]!));
    matched.forEach((i, n) => {
      if (verdicts[n] === 'inspector') blocked.add(i);
    });
    return ok.sort((a, b) => raw[a]!.hostPort! - raw[b]!.hostPort!);
  };

  const services: ClaimedService[] = [];
  for (const rule of rules.entries) {
    const needle = rule.match.toLowerCase();
    const candidates = free();
    const matched = candidates.filter((i) =>
      raw[i]!.cmdline?.toLowerCase().includes(needle),
    );
    if (rule.key === DEFAULT_STORYBOOK.key) {
      const statics = await Promise.all(
        candidates
          .filter(
            (i) =>
              !matched.includes(i) &&
              (raw[i]!.hostAddress === '127.0.0.1' ||
                raw[i]!.hostAddress === 'localhost'),
          )
          .map(async (i) =>
            (await isStaticStorybook(raw[i]!, ctx.probe)) ? i : undefined,
          ),
      );
      for (const i of statics) if (i !== undefined) matched.push(i);
    }
    // Explicit entries claim without a probe answer, like Storybook always did.
    const ok = await take(matched, (r) => r === 'http' || r === null);
    ok.forEach((i, idx) => {
      remaining.delete(i);
      const p = raw[i]!;
      services.push(
        processClaim(
          idx === 0 ? rule.key : `${rule.key}-${p.hostPort}`,
          'process',
          p,
        ),
      );
    });
  }

  const allNode = async () => {
    if (!rules.allNode) return [];
    const node = free().filter((i) => {
      const exe = (raw[i]!.cmdline ?? '').split(/\s+/)[0]!.split('/').pop();
      return exe === 'node' || exe === 'nodejs';
    });
    // Fail closed: no HTTP answer at all is not claimed by the broad rule.
    const ok = await take(node, (r) => r === 'http');
    return ok.map((i) => {
      remaining.delete(i);
      const p = raw[i]!;
      return processClaim(`node-${p.hostPort}`, 'node', p);
    });
  };
  return { services, allNode };
}

/** Run claimers in precedence order over one raw discovery pass, specific
 *  before broad: configured process entries (with the default `storybook`),
 *  the configured `claimers` in order, then the opt-in all-Node rule.
 *  A claimer's keys never change: a process claim on a key a claimer
 *  produced becomes `<key>-<port>`. */
export async function claimServices(
  raw: RawDiscovery,
  ctx: ClaimContext,
  rules: ServiceRules,
  claimers: readonly Claimer[] = [],
): Promise<ClaimedDiscovery> {
  const remaining = new Set(raw.ports.map((_, i) => i));
  let unchecked: unknown;
  const probe: HttpProbe = async (url, opts) => {
    try {
      return await ctx.probe(url, opts);
    } catch (err) {
      // A silent listener is just no static Storybook; only the inspector check must end.
      if (
        !url.endsWith('/index.json') ||
        (err as Error).name !== 'TimeoutError'
      )
        unchecked = err;
      throw err;
    }
  };
  const processes = await claimProcesses(
    raw.ports,
    remaining,
    { ...ctx, probe },
    rules,
  );
  const claimed = claimers.flatMap((c) => c.claim(raw.ports, remaining, ctx));
  const nodes = await processes.allNode();
  const claimedKeys = new Set(claimed.map((s) => s.key));
  const renamed = [...processes.services, ...nodes].map((s) => {
    if (!claimedKeys.has(s.key)) return s;
    const key = `${s.key}-${s.rawPorts[0]!.hostPort}`;
    return { ...s, key, rules: s.rules.map((r) => ({ ...r, key })) };
  });
  const unclaimed = [...remaining]
    .sort((a, b) => a - b)
    .map((i) => raw.ports[i]!);
  return {
    services: [...renamed, ...claimed],
    // `wholePass`: reap must not read an unchecked, so unclaimed, service as gone.
    diagnostics: unchecked
      ? [
          ...raw.diagnostics,
          {
            source: 'host',
            wholePass: true,
            message: `processes that could not be checked for a Node inspector are not shared: ${unchecked instanceof Error ? unchecked.message : String(unchecked)}`,
          },
        ]
      : raw.diagnostics,
    unclaimed,
  };
}

/** A plain file reader for claimers — kept distinct from
 *  `HostDiscoveryDeps` since it is file I/O, not a command exec. */
export interface ConfigFileDeps {
  /** `null` for ENOENT; throwing is reserved for a real I/O failure. */
  readFile(path: string): Promise<string | null>;
}

/** Compose raw lookup and claims — the `list`/`up` entry point.
 *  Listener discovery (process-rule candidates) and every configured
 *  claimer look where `deps` runs, the worktree's VM or the host; a claimer's
 *  `context` joins the `ClaimContext` all claimers are handed. */
export async function discoverClaimedServices(
  worktree: string,
  deps: HostDiscoveryDeps & ConfigFileDeps,
  opts: {
    readonly ticket: string;
    readonly zone: string;
    readonly probe: HttpProbe;
    readonly rules: ServiceRules;
    readonly claimers?: readonly Claimer[];
  },
): Promise<ClaimedDiscovery> {
  const claimers = opts.claimers ?? [];
  const [host, ...found] = await Promise.all([
    discoverHostPorts(worktree, deps),
    ...claimers.map((c) => c.discover(worktree, deps)),
  ]);
  const raw: RawDiscovery = {
    ports: [host, ...found].flatMap((d) => d.ports),
    diagnostics: [host, ...found].flatMap((d) => d.diagnostics),
  };
  const context = Object.assign({}, ...found.map((d) => d.context));
  return claimServices(
    raw,
    {
      ...context,
      worktree,
      ticket: opts.ticket,
      zone: opts.zone,
      probe: opts.probe,
    },
    opts.rules,
    claimers,
  );
}
