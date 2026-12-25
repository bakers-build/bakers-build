import type { DispatchBlocked } from '@bakers-build/core';
import { SandboxInUse, type VmBackend, type VmDeps } from './backend.js';
import { commandStarts } from './sandboxes.js';

/** How long the runner's claim loop waits for a recheck. */
const RECHECK_MS = 10_000;

/** `ask`, false when it takes too long and until that call has settled: each would leave a hanging client behind. */
const bounded = (ask: () => Promise<boolean>) => {
  let asking = false;
  return async () => {
    if (asking) return false;
    asking = true;
    const answer = ask().finally(() => {
      asking = false;
    });
    let timer: NodeJS.Timeout | undefined;
    const late = new Promise<boolean>((done) => {
      timer = setTimeout(done, RECHECK_MS, false);
    });
    return Promise.race([answer, late]).finally(() => clearTimeout(timer));
  };
};

/** Replacing a ticket's sandbox that crashed or no longer fits, and holds that end with their sandbox. */
export function replacing(
  backend: VmBackend,
  deps: Pick<VmDeps, 'cachePath' | 'logger'>,
  held: (
    err: unknown,
    cause?: string,
    ended?: () => Promise<boolean>,
    needsPerson?: boolean,
  ) => DispatchBlocked,
  /** Every running sandbox, true while a client works in it. */
  running: () => Promise<Map<string, boolean>>,
) {
  const { label } = backend;
  const inUse = async (name: string) => {
    const busy = (await running()).get(name);
    return (
      busy === true ||
      // Asking a sandbox that does not run would start it.
      (busy === false && (await backend.commandRuns?.(name))) ||
      // Last: a command let in during the checks above counts too.
      commandStarts(deps.cachePath, name)
    );
  };
  /**
   * A hold because of an existing sandbox: where one can be replaced, it also ends once that is gone or free.
   * `needsPerson`: only a person can end it, with the command its message names.
   */
  const heldBy = (
    name: string,
    err: unknown,
    { cause, needsPerson }: { cause?: string; needsPerson?: boolean } = {},
  ) =>
    held(
      err,
      cause,
      backend.commandRuns &&
        bounded(
          async () =>
            !(await backend.list()).some((vm) => vm.name === name) ||
            (err instanceof SandboxInUse && !(await inUse(name))),
        ),
      needsPerson,
    );
  /** Removes an unused sandbox that no longer serves its ticket; the caller creates the next one. */
  const discard = async (name: string, reason: string) => {
    // shortcut: a command let in between this check and the removal, or whose sandbox takes over 10 s to start, fails with its sandbox; lock the sandbox for commands once that happens.
    const used = await inUse(name).catch((err: unknown) => {
      throw heldBy(name, err, {
        cause: `sandbox ${name} ${reason}, and whether it is in use is unknown`,
      });
    });
    if (used)
      throw heldBy(
        name,
        new SandboxInUse(
          `${label}: sandbox ${name} ${reason}, but is in use; it is replaced once it is free`,
        ),
      );
    await backend.remove(name).catch((err: unknown) => {
      // Not in the message: the ticket shows each different one again, and only up to a size.
      deps.logger.warn(
        { sandbox: name, err: String(err) },
        `${label}: sandbox ${name} could not be removed`,
      );
      throw heldBy(
        name,
        `${label}: sandbox ${name} ${reason} and could not be removed; the runner log has the error. ${backend.removeHelp(name)}`,
        { needsPerson: true },
      );
    });
    deps.logger.info(
      { sandbox: name, reason },
      `${label}: removed the ticket sandbox to replace it`,
    );
  };
  return { heldBy, discard };
}
