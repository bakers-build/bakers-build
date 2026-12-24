/**
 * A dispatch failure that cannot heal by itself: the conductor holds the
 * ticket and claims it again only once `recheck` reports it healed.
 */
export class DispatchBlocked extends Error {
  constructor(
    message: string,
    /** True once the cause is gone. */
    readonly recheck: () => boolean | Promise<boolean>,
    /** The message tells a person what to do; the conductor shows it on the ticket. */
    readonly needsPerson = false,
  ) {
    super(message);
    this.name = 'DispatchBlocked';
  }
}

/** Duck-typed, so it holds across copies of this package. */
export const isDispatchBlocked = (err: unknown): err is DispatchBlocked =>
  err instanceof Error &&
  err.name === 'DispatchBlocked' &&
  typeof (err as Partial<DispatchBlocked>).recheck === 'function';
