import { loadConductorConfig } from '@bakers-build/conductor';
import {
  addonEnvSources,
  type BbCommandPlugin,
  hideEnvValues,
  layeredEnv,
  loadEnvFiles,
  resolveConfigPath,
  secretsFilePath,
} from '@bakers-build/core';
import { agentReport } from './agents.js';

const agentsCommand: BbCommandPlugin = {
  kind: 'command',
  name: 'agents',
  describe: 'print the locally resolved agent catalog as JSON',
  register(program) {
    program
      .command('agents')
      .description('Print available aliases and machine defaults as JSON')
      .option('--config <path>', 'runner config path')
      .action(async (options: { config?: string }) => {
        const config = await loadConductorConfig(
          resolveConfigPath(options.config),
        );
        const files = loadEnvFiles();
        // No run here: the runtime level is the catalog default's file.
        const runtime = config.catalogs?.runtime?.default ?? 'system';
        const report = agentReport(
          config,
          {
            sources: (c) =>
              layeredEnv(
                {
                  project: config.project,
                  runtime,
                  harness: c.agent.id,
                  alias: c.alias ?? c.agent.id,
                },
                files,
              ).sources,
            shell: process.env,
            machineFile: secretsFilePath(),
          },
          addonEnvSources(config.addon_env ?? {}, config.project, files),
        );
        process.stdout.write(
          hideEnvValues(`${JSON.stringify(report, null, 2)}\n`),
        );
      });
  },
};
export default agentsCommand;
export { agentReport, catalogReport } from './agents.js';
