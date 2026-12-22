import { expect, it } from 'vitest';
import { runtimeDocker } from '../src/index.js';

it('names an agent it cannot install without an image', () => {
  expect(runtimeDocker().agentFailure?.({ id: 'codex' })).toBe(
    'runtime-docker: agent codex has no installCommand; configure an image',
  );
});

it('starts an agent with an installCommand or under a configured image', () => {
  expect(
    runtimeDocker().agentFailure?.({ id: 'codex', installCommand: 'i' }),
  ).toBeUndefined();
  expect(
    runtimeDocker({ image: 'mine' }).agentFailure?.({ id: 'codex' }),
  ).toBeUndefined();
});

it('declares that it probes the agent before the first launch', () => {
  expect(runtimeDocker().probesAgent).toBe(true);
});
