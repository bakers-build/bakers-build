import { expect, it } from 'vitest';
import { CodexAgent, codexInstallCommand } from '../src/index.js';

it('installs its CLI under the harness id for isolating runtimes', () => {
  const agent = new CodexAgent();
  expect(agent.installCommand).toBe(codexInstallCommand);
  expect(agent.installCommand).toContain('@openai/codex');
});
it('declares both of its API keys for credential proxies', () => {
  const agent = new CodexAgent();
  expect(agent.proxyServices).toEqual({
    CODEX_API_KEY: 'openai',
    OPENAI_API_KEY: 'openai',
  });
});
