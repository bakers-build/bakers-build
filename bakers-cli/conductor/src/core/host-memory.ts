import { totalmem } from 'node:os';
import type { RuntimePlugin } from '../plugins/runtime.js';

const GIB = 1024 ** 3;
/** What the host keeps for itself. */
const HOST_RESERVE = 8 * GIB;

const gib = (bytes: number) => `${Math.round((bytes / GIB) * 10) / 10} GiB`;

/**
 * The warning when `maxParallel` tickets may need more RAM than the host has;
 * undefined when they fit or no runtime keeps anything running per ticket.
 */
export function memoryWarning(
  runtimes: Array<Pick<RuntimePlugin, 'ticketMemory'>>,
  maxParallel: number,
  total = totalmem(),
): string | undefined {
  // Any ticket may choose the largest one.
  const largest = runtimes
    .flatMap((r) => r.ticketMemory ?? [])
    .sort((a, b) => b.bytes - a.bytes)[0];
  if (!largest) return undefined;
  const warmUps = largest.warm ? 1 : 0;
  const free = Math.max(0, total - HOST_RESERVE);
  const needed = (maxParallel + warmUps) * largest.bytes;
  if (needed <= free) return undefined;
  const fit = Math.max(0, Math.floor(free / largest.bytes) - warmUps);
  return `max_parallel ${maxParallel} may need ${gib(needed)} of RAM (${gib(largest.bytes)} per ticket${warmUps ? ', and one warm-up' : ''}), more than the ${gib(free)} this host has beside 8 GiB for itself: ${fit} ${fit === 1 ? 'ticket fits' : 'tickets fit'} this host; lower max_parallel on the machine's page or the runtime's memory`;
}
