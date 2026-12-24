import { expect, it } from 'vitest';
import { memoryWarning } from '../../src/core/host-memory.js';

const GIB = 1024 ** 3;
const vm = (gib: number, warm = false) => ({
  ticketMemory: { bytes: gib * GIB, warm },
});

it.each([
  ['fits beside 8 GiB for the host', [vm(8)], 3, 32, undefined],
  ['one ticket too many', [vm(8)], 4, 32, /^max_parallel 4 .* 3 tickets fit/],
  ['a warm-up needs room too', [vm(8, true)], 3, 32, /2 tickets fit/],
  ['the largest runtime counts', [vm(4), vm(16)], 2, 32, /1 ticket fits/],
  ['too small a host', [vm(16)], 1, 16, /0 tickets fit/],
  ['nothing outlives a run', [{}], 99, 16, undefined],
] as const)('%s', (_what, plugins, maxParallel, gib, warning) => {
  const got = memoryWarning([...plugins], maxParallel, gib * GIB);
  if (warning) expect(got).toMatch(warning);
  else expect(got).toBeUndefined();
});
