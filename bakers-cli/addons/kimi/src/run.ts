import {
  copyFileSync,
  existsSync,
  mkdirSync,
  readdirSync,
  realpathSync,
  statSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { join } from 'node:path';
import type {
  AgentRunContext,
  AgentRunPreparation,
  RunBind,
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
  hostEnv: Readonly<Record<string, string | undefined>> = context.secrets ?? {},
): AgentRunPreparation {
  const source = context.env.KIMI_CODE_HOME ?? kimiHome;
  const home = join(context.homePath, '.kimi-code');
  mkdirSync(home, { recursive: true });
  for (const name of ['config.toml', 'tui.toml', 'mcp.json', 'AGENTS.md'])
    if (existsSync(join(source, name)))
      copyFileSync(join(source, name), join(home, name));
  const readPaths: string[] = [];
  if (existsSync(join(source, 'skills'))) {
    symlinkSync(join(source, 'skills'), join(home, 'skills'));
    readPaths.push(join(source, 'skills'));
  }
  const env: Record<string, string> = { KIMI_CODE_HOME: home };
  for (const key of KIMI_SECRET_ENV)
    if (!context.env[key] && hostEnv[key]) env[key] = hostEnv[key] as string;
  const bindPaths: RunBind[] = [];
  const credentials = join(source, 'credentials');
  // Kimi Code builds an env provider only from a key and a model name together.
  const given = { ...env, ...context.env };
  const keyed = given.KIMI_MODEL_API_KEY && given.KIMI_MODEL_NAME;
  if (!keyed && existsSync(credentials)) {
    // Each login file is shared, never copied: a refresh in one copy rotates
    // the token and logs every other copy out.
    // shortcut: MCP OAuth logins in credentials/mcp/ stay out; bind them when a run needs one.
    mkdirSync(join(home, 'credentials'), { mode: 0o700 });
    for (const name of readdirSync(credentials)) {
      const path = join(credentials, name);
      if (!name.endsWith('.json') || !statSync(path).isFile()) continue;
      const login = join(home, 'credentials', name);
      writeFileSync(login, '', { mode: 0o600 });
      bindPaths.push({ source: realpathSync(path), target: login });
    }
  }
  return {
    env,
    readPaths,
    writePaths: [],
    ...(bindPaths.length ? { bindPaths } : {}),
  };
}
