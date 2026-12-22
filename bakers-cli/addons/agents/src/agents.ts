import type { AgentCatalog } from '@bakers-build/conductor/contract';

/** Sandbox-safe catalog; permission entries can contain personal machine paths. */
export function catalogReport(config: AgentCatalog) {
  const report = agentReport(config);
  return {
    ...report,
    agents: report.agents.map(
      ({ permissions: _permissions, ...agent }) => agent,
    ),
  };
}

type Candidate = AgentCatalog['agents'][number];

/**
 * Report the already-resolved catalog; no agent launch or connection I/O.
 * `envSources` gives per agent each run variable's source, never a value;
 * `addonEnv` gives per addon each `*_env` variable's source (`addonEnvSources`).
 */
export function agentReport(
  config: AgentCatalog,
  envSources?: (c: Candidate) => Readonly<Record<string, string>>,
  addonEnv?: Readonly<Record<string, Readonly<Record<string, string>>>>,
) {
  return {
    agents: config.agents.map((c) => {
      const env = envSources?.(c) ?? {};
      return {
        alias: c.alias,
        description: c.description ?? '',
        harness: c.agent.id,
        model: c.model ?? null,
        permissions: c.agent.permissions ?? null,
        ...(Object.keys(env).length ? { secret_env: env } : {}),
      };
    }),
    enabled_agents: config.enabled_agents,
    disabled_agents: config.disabled_agents,
    default_agent: config.default_agent,
    routes: config.routes,
    ...(addonEnv && Object.keys(addonEnv).length
      ? { addon_env: addonEnv }
      : {}),
  };
}
