import { expect, it } from 'vitest';
import { runtimeMicrosandbox } from '../src/index.js';

it('names an agent without an installCommand', () => {
  const plugin = runtimeMicrosandbox();
  expect(plugin.agentFailure?.({ id: 'kimi' })).toBe(
    'runtime-microsandbox: agent kimi has no installCommand',
  );
  expect(
    plugin.agentFailure?.({ id: 'kimi', installCommand: 'i' }),
  ).toBeUndefined();
});
