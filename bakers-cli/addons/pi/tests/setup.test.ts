import { expect, it } from 'vitest';
import { PiAgent, piInstallCommand } from '../src/index.js';

it('installs its CLI under the harness id for isolating runtimes', () => {
  const agent = new PiAgent();
  expect(agent.installCommand).toBe(piInstallCommand);
  expect(agent.installCommand).toContain('@earendil-works/pi-coding-agent');
});
