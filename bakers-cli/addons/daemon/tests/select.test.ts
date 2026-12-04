import type { ConductorStatus } from '@bakers-build/conductor/contract';
import { describe, expect, it } from 'vitest';
import { nextDelay, selectToStart } from '../src/select.js';

const row = (o: Partial<ConductorStatus>) =>
  ({
    hostKey: 'h',
    autostart: true,
    workspaceRoot: '/w',
    conductorName: 'c',
    ...o,
  }) as ConductorStatus;
const base = {
  hostKey: 'h',
  firstPass: true,
  exists: () => true,
  running: () => false,
  stopped: () => false,
};
const names = (rows: ConductorStatus[], o = {}) =>
  selectToStart(rows, { ...base, ...o }).map((r) => r.conductorName);

describe('selectToStart', () => {
  it('keeps flagged rows only', () => {
    expect(
      names([
        row({ conductorName: 'a' }),
        row({ conductorName: 'b', autostart: false }),
      ]),
    ).toEqual(['a']);
  });
  it('skips other hosts, missing roots and running rows', () => {
    expect(names([row({})])).toEqual(['c']);
    expect(names([row({ hostKey: 'x' })])).toEqual([]);
    expect(names([row({})], { exists: () => false })).toEqual([]);
    expect(names([row({})], { running: () => true })).toEqual([]);
  });
  it('honours a stop marker only after the first pass', () => {
    expect(names([row({})], { stopped: () => true })).toEqual(['c']);
    expect(names([row({})], { stopped: () => true, firstPass: false })).toEqual(
      [],
    );
  });
});

describe('nextDelay', () => {
  it('doubles from one second and caps at one minute', () => {
    expect([0, 1, 2, 3].map(nextDelay)).toEqual([1000, 2000, 4000, 8000]);
    expect(nextDelay(6)).toBe(60000);
    expect(nextDelay(50)).toBe(60000);
  });
});
