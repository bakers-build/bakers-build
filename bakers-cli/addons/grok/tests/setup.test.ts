import { expect, it } from 'vitest';
import { GrokAgent, grokInstallCommand } from '../src/index.js';

it('installs its CLI under the harness id for isolating runtimes', () => {
  const agent = new GrokAgent();
  expect(agent.installCommand).toBe(grokInstallCommand);
  expect(agent.installCommand).toContain('https://x.ai/cli/unified/install.sh');
});
