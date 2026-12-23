import { expect, it } from 'vitest';
import { runtimeSandboxWarning } from '../src/plugins/sandbox-preflight.js';

it('warns about a runtime that checks nothing itself, but not about the host', () => {
  expect(runtimeSandboxWarning()).toBeUndefined();
  expect(runtimeSandboxWarning({ id: 'host' })).toBeUndefined();
  expect(runtimeSandboxWarning({ id: 'bwrap' })).toMatch(
    /runtime bwrap is not checked/,
  );
});

it('does not warn about a runtime that probes its agent, whatever its id', () => {
  expect(
    runtimeSandboxWarning({ id: 'other', probesAgent: true }),
  ).toBeUndefined();
  expect(runtimeSandboxWarning({ id: 'docker' })).toMatch(
    /runtime docker is not checked/,
  );
});

it('does not warn about a runtime that brings its own preflight', () => {
  expect(
    runtimeSandboxWarning({ id: 'sbx', preflight: async () => ({ ok: true }) }),
  ).toBeUndefined();
});
