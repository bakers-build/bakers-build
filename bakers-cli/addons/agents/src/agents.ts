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

/** Where a run's env values come from; built by the caller from the env files. */
export interface SecretSources {
  /** Per candidate, each layered name and the path of the file that wins. */
  sources: (candidate: Candidate) => Readonly<Record<string, string>>;
  shell: Readonly<Record<string, string | undefined>>;
  machineFile: string;
}

/**
 * Each name a run of `c` gets: `shell`, the winning file's path, or `unset`
 * for a declared name. Undeclared machine-file names never reach a run.
 */
function secretEnv(c: Candidate, s: SecretSources): Record<string, string> {
  const sources = s.sources(c);
  const declared = c.agent.secretEnv ?? [];
  const names = [
    ...declared,
    ...Object.keys(sources).filter(
      (n) => !declared.includes(n) && sources[n] !== s.machineFile,
    ),
  ];
  return Object.fromEntries(
    names.map((n) => [n, s.shell[n] ? 'shell' : (sources[n] ?? 'unset')]),
  );
}

/**
 * Report the already-resolved catalog; no agent launch or connection I/O.
 * With `secrets`, each agent's run variables show their source, never a value;
 * `addonEnv` gives per addon each `*_env` variable's source (`addonEnvSources`).
 */
export function agentReport(
  config: AgentCatalog,
  secrets?: SecretSources,
  addonEnv?: Readonly<Record<string, Readonly<Record<string, string>>>>,
) {
  return {
    agents: config.agents.map((c) => {
      const env = secrets ? secretEnv(c, secrets) : {};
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
