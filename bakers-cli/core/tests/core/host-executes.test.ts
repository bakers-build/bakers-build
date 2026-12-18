import { describe, expect, it } from 'vitest';
import { hostExecutes, lockedPaths } from '../../src/core/host-executes.js';

const sbx = { isolates: true, environment: 'run' as const };
const docker = { isolates: true, environment: 'host' as const };
const system = { isolates: false, environment: 'host' as const };

describe('hostExecutes', () => {
  it.each([
    ['sbx only', [sbx], false],
    ['sbx and docker', [sbx, docker], true],
    ['sbx and system', [sbx, system], false],
    ['system only (not isolating)', [system], false],
    ['docker only', [docker], true],
    ['environment undeclared', [{ isolates: true }], true],
  ])('%s → %s', (_name, runtimes, expected) => {
    expect(hostExecutes(runtimes)).toBe(expected);
  });
});

describe('lockedPaths', () => {
  it('puts .bakers first on a host runtime', () => {
    expect(lockedPaths(docker, ['.ddev', '.bakers'])).toEqual([
      '.bakers',
      '.ddev',
    ]);
  });
  it('keeps only the own list on a runtime that runs commands in its environment', () => {
    expect(lockedPaths(sbx, ['.github'])).toEqual(['.github']);
  });
  it('locks nothing on a runtime that does not isolate', () => {
    expect(lockedPaths(system, ['.github'])).toEqual([]);
  });
});
