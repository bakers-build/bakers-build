// The ports addon's agent tools, served by the conductor — the only writer
// of the machine's tunnel routes. Every tool acts on the worktree bound to
// the caller (a run's session, or the operator's cwd), never on an argument,
// and only on services that worktree claims. `bakers ports up/down/status/
// reap` call these same tools through the conductor.

import { existsSync, realpathSync } from 'node:fs';
import type {
  ToolHandler,
  ToolRequest,
} from '@bakers-build/conductor/contract';
import { homeBbDir, isDispatchBlocked } from '@bakers-build/core';
import { servicesToShare, shareAll } from './claim-share.js';
import type { ClaimedDiscovery, TunnelRule } from './claims.js';
import { discoverClaimedServices } from './claims.js';
import {
  assertNoMachinePorts,
  bringUpTunnel,
  loadClaimers,
  loadPortsTransport,
  type OperationContext,
  type PortsTransport,
  readMachineTunnelRecords,
  reapTunnels,
  type TunnelDesiredRecord,
  takeDownTunnel,
  withProblems,
} from './core.js';
import { nodeTunnelOpsDeps } from './deps-node.js';
import {
  currentBranch,
  liveTunnel,
  resolveTicketIdentifier,
  selectService,
  serviceLine,
  staleKeys,
  unclaimedLine,
} from './index.js';
import { stateHome } from './managed.js';
import { type PlacedRun, placedDeps } from './placed.js';
import { findLinkTarget } from './resolve-link.js';
import { serviceRules } from './service-config.js';
import type { OpResult, ReapLiveness, ReapResult } from './tunnel-ops.js';
import { recordMatchesRule } from './tunnel-ops.js';

export interface PortsToolDeps {
  loadTransport(): Promise<
    | { readonly ok: true; readonly transport: PortsTransport }
    | { readonly ok: false; readonly message: string }
  >;
  /** `run`: the placed run bound to `worktree`; discovery runs through it and fails without one. */
  discover(
    worktree: string,
    ticket: string,
    zone: string,
    run?: PlacedRun,
  ): Promise<ClaimedDiscovery>;
  readRecords(worktree: string): Promise<readonly TunnelDesiredRecord[]>;
  bringUp(
    rule: TunnelRule,
    ctx: OperationContext,
  ): Promise<OpResult & { readonly url?: string | undefined }>;
  takeDown(
    worktree: string,
    key: string | undefined,
    ctx: OperationContext,
  ): Promise<OpResult>;
  reap(
    ctx: Pick<OperationContext, 'home' | 'transport' | 'signal'>,
    isLive: (record: TunnelDesiredRecord) => Promise<ReapLiveness>,
  ): Promise<ReapResult>;
  branch(worktree: string): string | null;
  home(): string;
}

/** Container labels carry the real path; discovery matches it exactly. */
function canonicalPath(path: string): string {
  try {
    return realpathSync(path);
  } catch {
    return path;
  }
}

async function transportOf(deps: PortsToolDeps): Promise<PortsTransport> {
  const loaded = await deps.loadTransport();
  if (!loaded.ok) throw new Error(loaded.message);
  return loaded.transport;
}

function ticketOf(
  deps: PortsToolDeps,
  ticket: ToolRequest['ticket'],
  worktree: string,
): string {
  if (ticket) return ticket.identifier;
  const resolved = resolveTicketIdentifier(undefined, deps.branch(worktree));
  if (!resolved.ok) throw new Error(resolved.message);
  return resolved.identifier;
}

/** Why services may be missing from a pass: what blinded all of it. */
const withheld = (discovery: ClaimedDiscovery): string[] =>
  discovery.diagnostics.filter((d) => d.wholePass).map((d) => d.message);

/** The caller's placed run, bound to `worktree`. */
function placedAt(
  run: ToolRequest['run'],
  worktree: string,
): PlacedRun | undefined {
  return (
    run &&
    ((command, opts = {}) => run(command, { ...opts, worktreePath: worktree }))
  );
}

type Hooks = Pick<ToolRequest, 'run' | 'exposePort' | 'unexposePort'>;

/** The rule as a transport must dial it: the runtime's exposed target, if any, the discovered one kept beside it. */
async function exposed(
  rule: TunnelRule,
  worktreePath: string,
  hooks: Hooks,
  signal: AbortSignal,
): Promise<TunnelRule> {
  const target = await hooks.exposePort?.({
    worktreePath,
    key: rule.key,
    service: rule.service,
    ...(rule.hostHeader ? { hostHeader: rule.hostHeader } : {}),
    ...(rule.direct ? { direct: rule.direct } : {}),
    signal,
  });
  if (!target) return rule;
  // A container origin inside the runtime is unreachable from the host, unless the runtime exposed it too.
  const { direct: _, ...rest } = rule;
  return {
    ...rest,
    service: target.service,
    discovered: rule.service,
    ...(target.direct ? { direct: target.direct } : {}),
  };
}

type Exposure = Pick<
  TunnelDesiredRecord,
  'worktree' | 'key' | 'discovered' | 'direct'
>;

/** Ends the exposure of tunnels that are gone, unless a present record of the worktree still dials it (`web` and its aliases share one). */
async function unexposed(
  deps: PortsToolDeps,
  ended: readonly Exposure[],
  hooks: Hooks,
  signal: AbortSignal,
): Promise<void> {
  for (const r of ended) {
    if (r.discovered === undefined || !hooks.unexposePort) continue;
    const still = (await deps.readRecords(r.worktree)).some(
      (other) =>
        other.desired === 'present' && other.discovered === r.discovered,
    );
    if (!still)
      await hooks.unexposePort({
        worktreePath: r.worktree,
        key: r.key,
        service: r.discovered,
        ...(r.direct ? { direct: r.direct } : {}),
        signal,
      });
  }
}

/**
 * Exposes and brings up one rule. A refused exposure is this rule's failure, not
 * the others'. An exposure no record holds after a failed bring-up is ended again;
 * a recorded failure keeps it for reap's retry and `down`.
 */
async function upExposed(
  deps: PortsToolDeps,
  rule: TunnelRule,
  ctx: OperationContext,
  hooks: Hooks,
  signal: AbortSignal,
): ReturnType<PortsToolDeps['bringUp']> {
  let target: TunnelRule;
  try {
    target = await exposed(rule, ctx.worktree, hooks, signal);
  } catch (err) {
    return {
      ok: false,
      message: err instanceof Error ? err.message : String(err),
    };
  }
  const end = () =>
    unexposed(
      deps,
      [
        {
          worktree: ctx.worktree,
          key: rule.key,
          discovered: target.discovered,
          direct: target.direct,
        },
      ],
      hooks,
      signal,
    );
  let result: Awaited<ReturnType<PortsToolDeps['bringUp']>>;
  try {
    result = await deps.bringUp(target, ctx);
  } catch (err) {
    await end();
    throw err;
  }
  if (!result.ok) await end();
  return result;
}

async function reapAll(
  deps: PortsToolDeps,
  transport: PortsTransport,
  signal: AbortSignal,
  hooks: Hooks,
) {
  const liveness = async (record: TunnelDesiredRecord) => {
    if (!existsSync(record.worktree)) return { live: false };
    const at = placedAt(hooks.run, record.worktree);
    try {
      await at?.('true', { timeoutMs: 30_000 });
    } catch (err) {
      // A worktree no runtime can place any more (its sandbox removed) is gone like a vanished one;
      // a runtime that could not tell is no evidence.
      return { live: isDispatchBlocked(err) };
    }
    let found: ReturnType<typeof liveTunnel>;
    try {
      found = liveTunnel(
        record,
        await deps.discover(
          record.worktree,
          record.ticket,
          transport.zone ?? '',
          at,
        ),
      );
    } catch {
      // Unreadable settings are no evidence the route is gone: keep it.
      return { live: true };
    }
    // An exposed record whose origin changed is refreshed exposed, never to the unreachable target.
    if (
      found.rule &&
      record.discovered !== undefined &&
      !recordMatchesRule(record, found.rule)
    ) {
      let rule: TunnelRule;
      try {
        rule = await exposed(found.rule, record.worktree, hooks, signal);
      } catch {
        // No exposure is no evidence the route is gone: keep it as it is.
        return { live: true };
      }
      ended.push(record);
      return { live: true, rule };
    }
    return found;
  };
  // Dropped records, and refreshed ones for their old origin.
  const ended: TunnelDesiredRecord[] = [];
  const result = await deps.reap(
    { home: deps.home(), transport, signal },
    async (record) => {
      const verdict = await liveness(record);
      if (!verdict.live) ended.push(record);
      return verdict;
    },
  );
  await unexposed(deps, ended, hooks, signal);
  return result;
}

/**
 * Shares the one claimed service of the worktree a link points at, through the
 * same steps as `ports_up`. False when no shareable service matches the link;
 * throws when the transport is missing or the bring-up fails.
 */
export async function shareLinkService(
  deps: PortsToolDeps,
  link: { url: string; worktreePath: string; signal: AbortSignal },
  hooks: Hooks = {},
): Promise<boolean> {
  const transport = await transportOf(deps);
  const worktree = canonicalPath(link.worktreePath);
  const ticket = ticketOf(deps, undefined, worktree);
  await reapAll(deps, transport, link.signal, hooks);
  const discovery = await deps.discover(
    worktree,
    ticket,
    transport.zone ?? '',
    placedAt(hooks.run, worktree),
  );
  const url = new URL(link.url);
  const rule = findLinkTarget(
    url,
    discovery.services.flatMap((claimed) => claimed.rules.slice(0, 1)),
  );
  if (!rule) return false;
  const result = await upExposed(
    deps,
    rule,
    { worktree, ticket, home: deps.home(), transport, signal: link.signal },
    hooks,
    link.signal,
  );
  if (!result.ok) throw new Error(result.message);
  return true;
}

export function portsTools(deps: PortsToolDeps): Record<string, ToolHandler> {
  return {
    ports_up: async (req) => {
      const transport = await transportOf(deps);
      const worktree = canonicalPath(req.worktreePath);
      const ticket = ticketOf(deps, req.ticket, worktree);
      const lines: string[] = [];
      // A container IP reused by another project after a container restart
      // would serve that project under a stale route, so every `up` first
      // re-checks every recorded route machine-wide, exactly like `reap`.
      const recheck = await reapAll(deps, transport, req.signal, req);
      if (
        !recheck.ok ||
        recheck.removedRecords > 0 ||
        (recheck.refreshedRecords ?? 0) > 0
      )
        lines.push(recheck.message);
      const discovery = await deps.discover(
        worktree,
        ticket,
        transport.zone ?? '',
        placedAt(req.run, worktree),
      );
      const ctx: OperationContext = {
        worktree,
        ticket,
        home: deps.home(),
        transport,
        signal: req.signal,
      };
      const key = req.args.service as string | undefined;
      if (key === undefined) {
        const toShare = servicesToShare(discovery);
        if (toShare.length === 0)
          return {
            text: ['no eligible service to share', ...withheld(discovery)].join(
              '\n',
            ),
          };
        const outcomes = await shareAll(toShare, (claimed) =>
          upExposed(deps, claimed.rules[0]!, ctx, req, req.signal),
        );
        // Tunnel credentials only on request: agents copy tool text into comments.
        const records =
          req.args.access === true ? await deps.readRecords(worktree) : [];
        // A shared service is a named Markdown link; a failure stays plain text.
        for (const { service: claimed, result } of outcomes) {
          const access = records.find((r) => r.key === claimed.key)?.access;
          lines.push(
            result.ok && result.url
              ? `- [${claimed.key}](${result.url})${access ? ` — user \`${access.user}\` · password \`${access.password}\`` : ''}`
              : `${claimed.key}: ${result.message}`,
          );
        }
        lines.push(...withheld(discovery));
        if (outcomes.some(({ result }) => !result.ok))
          throw new Error(lines.join('\n'));
        return { text: ['## Preview links', '', ...lines].join('\n') };
      }
      const selection = selectService(discovery, key);
      if (!selection.ok)
        throw new Error([selection.message, ...withheld(discovery)].join('\n'));
      const claimed = selection.service;
      if (claimed.rules.length === 0)
        throw new Error(
          `${claimed.key} cannot be shared (${claimed.status}${claimed.limitation ? `: ${claimed.limitation}` : ''})`,
        );
      const result = await upExposed(
        deps,
        claimed.rules[0]!,
        ctx,
        req,
        req.signal,
      );
      lines.push(result.message);
      if (claimed.limitation) lines.push(claimed.limitation);
      if (!result.ok) throw new Error(lines.join('\n'));
      return { text: lines.join('\n') };
    },

    ports_list: async (req) => {
      const worktree = canonicalPath(req.worktreePath);
      const ticket = ticketOf(deps, req.ticket, worktree);
      const loaded = await deps.loadTransport();
      const discovery = await deps.discover(
        worktree,
        ticket,
        loaded.ok ? (loaded.transport.zone ?? '') : '',
        placedAt(req.run, worktree),
      );
      const lines = [
        ...(loaded.ok
          ? []
          : [`tunnel sharing off (${loaded.message}) — listing only`]),
        ...discovery.services.map(serviceLine),
        ...discovery.unclaimed.map((port) => unclaimedLine(port, false)),
      ];
      if (discovery.services.length + discovery.unclaimed.length === 0)
        lines.push('No claimed services for this worktree.');
      lines.push(...withheld(discovery));
      return { text: lines.join('\n') };
    },

    ports_down: async (req) => {
      const transport = await transportOf(deps);
      const worktree = canonicalPath(req.worktreePath);
      const key = req.args.service as string | undefined;
      const going = (await deps.readRecords(worktree)).filter(
        (r) => key === undefined || r.key === key,
      );
      const result = await deps.takeDown(worktree, key, {
        worktree,
        ticket: '',
        home: deps.home(),
        transport,
        signal: req.signal,
      });
      if (!result.ok) throw new Error(result.message);
      await unexposed(deps, going, req, req.signal);
      return { text: result.message };
    },

    ports_status: async (req) => {
      const worktree = canonicalPath(req.worktreePath);
      const records = await deps.readRecords(worktree);
      let stale = new Set<string>();
      const [first] = records;
      if (first) {
        try {
          stale = staleKeys(
            records,
            await deps.discover(
              worktree,
              first.ticket,
              '',
              placedAt(req.run, worktree),
            ),
          );
        } catch {
          // Without discovery nothing is known to be stale.
        }
      }
      const rows = records.map((r) => ({
        service: r.key,
        status: r.applied,
        local: r.service,
        ...(r.url || r.hostname
          ? { url: r.url ?? `https://${r.hostname}` }
          : {}),
        ...(r.error ? { error: r.error } : {}),
        ...(stale.has(r.key) ? { stale: true } : {}),
      }));
      return { text: JSON.stringify(rows) };
    },

    ports_reap: async (req) => {
      const result = await reapAll(
        deps,
        await transportOf(deps),
        req.signal,
        req,
      );
      if (!result.ok) throw new Error(result.message);
      return { text: result.message };
    },
  };
}

/** The live tools for the conductor's effective ports entry `with`. */
export function toolsFor(options: unknown): Record<string, ToolHandler> {
  return portsTools(portsDeps(options));
}

/** The live deps for the conductor's effective ports entry `with`. */
export function portsDeps(options: unknown): PortsToolDeps {
  return {
    loadTransport: async () => {
      const [problem] = withProblems(options);
      if (problem) return { ok: false, message: problem };
      try {
        await assertNoMachinePorts();
        return {
          ok: true,
          transport: await loadPortsTransport(options, homeBbDir()),
        };
      } catch (err) {
        return {
          ok: false,
          message: err instanceof Error ? err.message : String(err),
        };
      }
    },
    discover: async (worktree, ticket, zone, run) => {
      // Never the host instead: a process there could be shared in place of the VM's service.
      if (!run) throw new Error('ports discovery needs a placed run');
      const at = placedDeps(run, worktree);
      return discoverClaimedServices(worktree, at, {
        ticket,
        zone,
        probe: at.probe,
        rules: serviceRules(options),
        claimers: await loadClaimers(options, homeBbDir()),
      });
    },
    readRecords: (worktree) =>
      readMachineTunnelRecords(worktree, stateHome(), nodeTunnelOpsDeps),
    bringUp: (rule, ctx) => bringUpTunnel(rule, ctx, nodeTunnelOpsDeps),
    takeDown: (worktree, key, ctx) =>
      takeDownTunnel(worktree, key, ctx, nodeTunnelOpsDeps),
    reap: (ctx, isLive) => reapTunnels(ctx, isLive, nodeTunnelOpsDeps),
    branch: currentBranch,
    home: stateHome,
  };
}
