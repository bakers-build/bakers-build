import { describe, expect, it } from 'vitest';
import {
  hostRuntime,
  type RuntimePlugin,
  runtimeTraits,
} from '../../src/plugins/runtime.js';

// The host runtime without its declared traits.
const { boundary: _b, environment: _e, ...undeclared } = hostRuntime;
const plugin = (p: Partial<RuntimePlugin>): RuntimePlugin => ({
  ...undeclared,
  ...p,
});

describe('runtimeTraits', () => {
  it('reads a declared boundary and environment', () => {
    expect(
      runtimeTraits(
        plugin({ isolates: true, boundary: 'microvm', environment: 'run' }),
      ),
    ).toEqual({ isolates: true, boundary: 'microvm', environment: 'run' });
  });

  it('defaults an undeclared isolating runtime to a container with the environment on the host', () => {
    expect(runtimeTraits(plugin({ id: 'x', isolates: true }))).toEqual({
      isolates: true,
      boundary: 'container',
      environment: 'host',
    });
  });

  it('defaults an undeclared host runtime to no boundary', () => {
    expect(runtimeTraits(plugin({ id: 'x', isolates: false }))).toEqual({
      isolates: false,
      boundary: 'none',
      environment: 'host',
    });
  });

  it('declares the host runtime as none/host', () => {
    expect(hostRuntime).toMatchObject({ boundary: 'none', environment: 'host' });
  });
});
