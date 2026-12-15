// Port exposure (`hooks.expose_port`/`unexpose_port`): a runtime whose
// services live outside the host's reach (a sandbox) makes a discovered
// service reachable on the host before ports tunnels it, and ends that when
// the tunnel goes. Ports knows no runtime; it only calls these combiners.

import type { HookListener } from './executor.js';

export interface ExposePortContext {
  worktreePath: string;
  /** The ports service key, e.g. `web`. */
  key: string;
  /** The discovered target, e.g. `https://127.0.0.1:443`. */
  service: string;
  hostHeader?: string;
  /** The service container's own origin (`http://<container IP>:80`); at unexpose, the exposed one. */
  direct?: string;
  signal: AbortSignal;
}

/** A host-reachable target for the service, and optionally for its container origin (dialed without a Host rewrite); undefined keeps the discovered one. */
export type ExposePort = (
  ctx: ExposePortContext,
) => Promise<{ service: string; direct?: string } | undefined>;

export type UnexposePort = (
  ctx: Omit<ExposePortContext, 'hostHeader'>,
) => Promise<void>;

const reason = (err: unknown) =>
  err instanceof Error ? err.message : String(err);

/**
 * The `expose_port` listeners in addon order: the first result wins, a failing one is logged and skipped.
 * With none exposing, a worktree `wraps` places in a runtime is refused: its discovered target is not on the host.
 */
export function exposePortWith(
  listeners: readonly HookListener[],
  warn: (message: string) => void = console.warn,
  wraps: (worktreePath: string) => Promise<boolean> = async () => false,
): ExposePort {
  return async (ctx) => {
    for (const listener of listeners) {
      try {
        const exposed = await listener.expose_port?.(ctx);
        if (exposed) return exposed;
      } catch (err) {
        warn(
          `expose_port listener ${listener.id ?? '(unnamed)'} failed: ${reason(err)}`,
        );
      }
    }
    if (await wraps(ctx.worktreePath))
      throw new Error(
        `${ctx.key} (${ctx.service}) runs in the worktree's runtime and is not reachable from the host: no expose_port listener exposed it`,
      );
    return undefined;
  };
}

/** Every `unexpose_port` listener; a failing one is logged. */
export function unexposePortWith(
  listeners: readonly HookListener[],
  warn: (message: string) => void = console.warn,
): UnexposePort {
  return async (ctx) => {
    for (const listener of listeners) {
      try {
        await listener.unexpose_port?.(ctx);
      } catch (err) {
        warn(
          `unexpose_port listener ${listener.id ?? '(unnamed)'} failed: ${reason(err)}`,
        );
      }
    }
  };
}
