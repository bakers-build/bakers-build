import { expect, it } from 'vitest';
import { OpencodeAgent, opencodeInstallCommand } from '../src/index.js';

it('installs its CLI under the harness id for isolating runtimes', () => {
  const agent = new OpencodeAgent();
  expect(agent.installCommand).toBe(opencodeInstallCommand);
  expect(agent.installCommand).toContain('opencode-ai');
});
