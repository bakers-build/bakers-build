import { expect, it } from 'vitest';
import { GrokAgent, grokInstallCommand } from '../src/index.js';

it('installs its CLI under the harness id for isolating runtimes', () => {
  const agent = new GrokAgent();
  expect(agent.installCommand).toBe(grokInstallCommand);
  expect(agent.installCommand).toContain('https://x.ai/cli/unified/install.sh');
});

// The installer links grok (symlink chain) to a binary that needs ~/.grok/runtime, so the whole
// tree moves out of root's home; copying one regular file named grok matched nothing.
it('keeps the installed tree readable for the run user and links grok onto the PATH', () => {
  expect(grokInstallCommand).toContain('mv /root/.grok /opt/grok');
  expect(grokInstallCommand).toContain(
    'ln -s /opt/grok/bin/grok /usr/local/bin/grok',
  );
  expect(grokInstallCommand).not.toContain('-type f');
});
