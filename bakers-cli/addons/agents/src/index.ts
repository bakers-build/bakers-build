import { loadConductorConfig } from '@bakers-build/conductor';
import {
  type ConductorFileConfig,
  selectAgents,
} from '@bakers-build/conductor/contract';
import {
  addonEnvSources,
  type BbCommandPlugin,
  hideEnvValues,
  homeBbDir,
  loadEnvFiles,
  resolveConfigPath,
  resolveRunEnv,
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
        const root = homeBbDir();
        // No run here: the runtime level is the catalog default's.
        const catalog = config.catalogs?.runtime;
        const runtime = catalog?.default ?? 'system';
        // Only the created agent knows its model credential's names. No connection
        // is loaded here, so the config has no `site`; agents do not read it.
        const agents = await selectAgents(config as ConductorFileConfig);
        const report = agentReport(
          config,
          (c) =>
            resolveRunEnv({
              key: {
                project: config.project,
                runtime,
                harness: c.agent.id,
                alias: c.alias ?? c.agent.id,
              },
              root,
              files,
              shell: process.env,
              declared: c.agent.secretEnv ?? [],
              runtimeOptsOutOfEnvFile:
                catalog?.entries[runtime]?.runtimeEnvFile === false,
              modelAuthNames: Object.keys(
                agents[config.agents.indexOf(c)]?.agent.modelApi?.auth ?? {},
              ),
            }).sources,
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
