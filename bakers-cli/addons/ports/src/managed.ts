// The zero-config transport: without a `with.transport` entry the serving
// runner starts `@bakers-build/addon-ports-frp/managed` against its own bakers
// server, and `loadPortsTransport` hands out that running transport. It lives
// in this process because the ports tools run inside the runner.

import { pathToFileURL } from 'node:url';
import type {
  RunnerCheckRow,
  RunnerContext,
} from '@bakers-build/conductor/contract';
import { homeBbDir, resolveModuleEslintStyle } from '@bakers-build/core';
import type { PortsTransport } from './transport.js';

export interface ManagedRunner {
  readonly transport: PortsTransport;
  /** Where this runner keeps its tunnel state and lock, apart from other runners. */
  readonly stateHome: string;
}

/** What `@bakers-build/addon-ports-frp/managed` exports. */
interface ManagedModule {
  startManagedFrp(
    ctx: RunnerContext,
  ): Promise<(ManagedRunner & { stop(): Promise<void> }) | undefined>;
  checkManagedFrp(ctx: RunnerContext): Promise<readonly RunnerCheckRow[]>;
}

const MANAGED_SPEC = '@bakers-build/addon-ports-frp/managed';

let running: ManagedRunner | undefined;

export function managedRunner(): ManagedRunner | undefined {
  return running;
}

export function setManagedRunner(runner: ManagedRunner | undefined): void {
  running = runner;
}

/** A managed runner keeps its tunnels apart from the machine's other runners. */
export function stateHome(): string {
  return running?.stateHome ?? homeBbDir();
}

/** An explicit transport entry keeps its own frpc (or other provider): nothing managed. */
function managed(options: unknown, ctx: RunnerContext): boolean {
  return (
    (options as { transport?: unknown } | undefined)?.transport === undefined &&
    ctx.preview !== undefined
  );
}

async function managedModule(home: string): Promise<ManagedModule> {
  // Loaded lazily: the ports addon has no static dependency on a provider.
  const { loadBases } = await import('./config.js');
  const resolved = resolveModuleEslintStyle(MANAGED_SPEC, loadBases(home));
  if (resolved === undefined)
    throw new Error(`bakers ports cannot resolve '${MANAGED_SPEC}'`);
  return (await import(pathToFileURL(resolved).href)) as ManagedModule;
}

/** `runner_started`: starts the managed frpc when the server offers a preview zone. */
export async function startManaged(
  ctx: RunnerContext,
  options: unknown,
): Promise<{ stop(): Promise<void> } | undefined> {
  if (!managed(options, ctx)) return undefined;
  const started = await (await managedModule(ctx.home)).startManagedFrp(ctx);
  if (!started) return undefined;
  running = { transport: started.transport, stateHome: started.stateHome };
  return {
    stop: async () => {
      running = undefined;
      await started.stop();
    },
  };
}

/** `runner_check`: the managed tunnel's row, none for an explicit entry. */
export async function checkManaged(
  ctx: RunnerContext,
  options: unknown,
): Promise<readonly RunnerCheckRow[]> {
  if (!managed(options, ctx)) return [];
  return (await managedModule(ctx.home)).checkManagedFrp(ctx);
}
