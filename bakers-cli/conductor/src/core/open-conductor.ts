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
  selectThreadExecutor,
  selectWorkspace,
} from '../plugins/plugins.js';
import type { ConductorFileConfig } from '../types.js';
import { Conductor, type ConductorDeps } from './conductor.js';

/**
 * Where a conductor keeps what must survive a restart and a one-shot poll,
 * beside its config file: the frozen tickets it has observed, the holds shown.
 */
function stateFileOf(
  config: ConductorFileConfig,
  kind: 'frozen' | 'holds',
): string {
  const file = config.config_path;
  return join(dirname(file), `${basename(file, '.js')}.${kind}.json`);
}

/** The conductor of `config`; what `overrides` leaves out comes from the config and this machine. */
export async function openConductor(
  config: ConductorFileConfig,
  overrides: Partial<ConductorDeps> = {},
): Promise<Conductor> {
  const checkoutRoot =
    overrides.checkoutRoot ?? (await deriveCheckoutRoot(config.config_path));
  const logger = overrides.logger ?? createLogger({ checkoutRoot });
  const threadExecutor =
    overrides.threadExecutor ?? (await selectThreadExecutor(config, logger));
  return new Conductor({
    config,
    checkoutRoot,
    logger,
    envFiles: overrides.envFiles ?? loadEnvFiles(),
    remote: overrides.remote ?? (await selectRemote(config)),
    executor: overrides.executor ?? (await selectExecutor(config, logger)),
    ...(threadExecutor ? { threadExecutor } : {}),
    workspace: overrides.workspace ?? (await selectWorkspace(config, logger)),
    agents: overrides.agents ?? (await selectAgents(config)),
    frozenStateFile: overrides.frozenStateFile ?? stateFileOf(config, 'frozen'),
    holdStateFile: overrides.holdStateFile ?? stateFileOf(config, 'holds'),
    readMachine:
      overrides.readMachine ??
      (() => readMachineContext(undefined, { project: config.project })),
    ...(overrides.envRoot ? { envRoot: overrides.envRoot } : {}),
    ...(overrides.runHook ? { runHook: overrides.runHook } : {}),
  });
}
