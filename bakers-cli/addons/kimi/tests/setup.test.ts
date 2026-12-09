import { expect, it } from 'vitest';
import { KimiAgent, kimiInstallCommand } from '../src/index.js';

it('installs its CLI under the harness id for isolating runtimes', () => {
  const agent = new KimiAgent();
  expect(agent.installCommand).toBe(kimiInstallCommand);
  expect(agent.installCommand).toContain('@moonshot-ai/kimi-code');
});
