import { describe, expect, it } from 'vitest';
import { hostExecutes } from '../../src/core/host-executes.js';

const sbx = { isolates: true, environment: 'run' as const };
const docker = { isolates: true, environment: 'host' as const };
const system = { isolates: false, environment: 'host' as const };

describe('hostExecutes', () => {
  it.each([
    ['sbx only', [sbx], {}, false],
    ['sbx and docker', [sbx, docker], {}, true],
    ['sbx and system', [sbx, system], {}, true],
    ['system only (not isolating)', [system], {}, false],
    ['docker only', [docker], {}, true],
    ['environment undeclared', [{ isolates: true }], {}, true],
    [
      'sbx with a command placed on the host',
      [sbx],
      { 'provision_exec.drush': 'host' },
      true,
    ],
    ['sbx with a non-host placement', [sbx], { x: 'environment' }, false],
  ])('%s → %s', (_name, runtimes, placement, expected) => {
    expect(hostExecutes(runtimes, placement)).toBe(expected);
  });
});
