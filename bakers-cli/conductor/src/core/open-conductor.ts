import { basename, dirname, join } from 'node:path';
import {
  createLogger,
  deriveCheckoutRoot,
  loadEnvFiles,
  readMachineContext,
} from '@bakers-build/core';
import {
  selectAgents,
  selectExecutor,
  selectRemote,
  selectWorkspace,
} from '../plugins/plugins.js';
import type { ConductorFileConfig } from '../types.js';
import { Conductor, type ConductorDeps } from './conductor.js';

/**
 * Where a conductor keeps the frozen tickets it has observed, beside its
 * config file, so freeze hooks survive a restart and a one-shot poll.
 */
function frozenStateFileOf(config: ConductorFileConfig): string {
  const file = config.config_path;
  return join(dirname(file), `${basename(file, '.js')}.frozen.json`);
}

/** The conductor of `config`; what `overrides` leaves out comes from the config and this machine. */
export async function openConductor(
  config: ConductorFileConfig,
  overrides: Partial<ConductorDeps> = {},
): Promise<Conductor> {
  const checkoutRoot =
    overrides.checkoutRoot ?? (await deriveCheckoutRoot(config.config_path));
  const logger = overrides.logger ?? createLogger({ checkoutRoot });
  return new Conductor({
    config,
    checkoutRoot,
    logger,
    envFiles: overrides.envFiles ?? loadEnvFiles(),
    remote: overrides.remote ?? (await selectRemote(config)),
    executor: overrides.executor ?? (await selectExecutor(config, logger)),
    workspace: overrides.workspace ?? (await selectWorkspace(config, logger)),
    agents: overrides.agents ?? (await selectAgents(config)),
    frozenStateFile: overrides.frozenStateFile ?? frozenStateFileOf(config),
    readMachine:
      overrides.readMachine ??
      (() => readMachineContext(undefined, { project: config.project })),
    ...(overrides.envRoot ? { envRoot: overrides.envRoot } : {}),
    ...(overrides.runHook ? { runHook: overrides.runHook } : {}),
  });
}
