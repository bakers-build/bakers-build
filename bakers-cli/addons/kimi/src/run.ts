import { existsSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import {
  type AgentRunContext,
  type AgentRunPreparation,
  stageHome,
} from '@bakers-build/conductor/contract';

/**
 * Kimi Code reads no provider key from the shell; these build a provider
 * from the env alone. KIMI_MODEL_API_KEY replaces the stored login.
 */
export const KIMI_SECRET_ENV = [
  'KIMI_MODEL_API_KEY',
  'KIMI_MODEL_NAME',
  'KIMI_MODEL_BASE_URL',
  'KIMI_MODEL_PROVIDER_TYPE',
] as const;

/** Prepare Kimi Code's files in the home supplied by any execution backend. */
export function prepareKimiRun(
  context: AgentRunContext,
  kimiHome: string,
): AgentRunPreparation {
  const source = context.env.KIMI_CODE_HOME ?? kimiHome;
  // Kimi Code builds an env provider only from a key and a model name together.
  const given = { ...context.secrets, ...context.env };
  const keyed = given.KIMI_MODEL_API_KEY && given.KIMI_MODEL_NAME;
  const credentials = join(source, 'credentials');
  const shared = !keyed && existsSync(credentials);
  // shortcut: MCP OAuth logins in credentials/mcp/ stay out; bind them when a run needs one.
  const logins = shared
    ? readdirSync(credentials)
        .filter(
          (name) =>
            name.endsWith('.json') &&
            statSync(join(credentials, name)).isFile(),
        )
        .map((name) => join('credentials', name))
    : [];
  return stageHome(context, {
    source,
    home: '.kimi-code',
    homeEnv: 'KIMI_CODE_HOME',
    ...(shared ? { dirs: { credentials: 0o700 } } : {}),
    copy: ['config.toml', 'tui.toml', 'mcp.json', 'AGENTS.md'],
    share: ['skills'],
    secrets: KIMI_SECRET_ENV,
    sharedLogins: logins,
  });
}
