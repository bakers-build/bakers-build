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

/** Provider keys a pi run may receive from the secrets file. */
export const PI_SECRET_ENV = [
  'ANTHROPIC_API_KEY',
  'OPENAI_API_KEY',
  'GEMINI_API_KEY',
  'OPENROUTER_API_KEY',
] as const;

/** Prepare pi's agent dir in the home supplied by any execution backend. */
export function preparePiRun(
  context: AgentRunContext,
  agentDir: string,
  hostEnv: Readonly<Record<string, string | undefined>> = context.secrets ?? {},
): AgentRunPreparation {
  const source = context.env.PI_CODING_AGENT_DIR ?? agentDir;
  const home = join(context.homePath, '.pi', 'agent');
  mkdirSync(home, { recursive: true });
  // pi writes settings back, so they are copies.
  for (const name of ['settings.json', 'models.json'])
    if (existsSync(join(source, name)))
      copyFileSync(join(source, name), join(home, name));
  // Extensions, skills, prompts and themes are shared read-only. Sessions stay
  // private: a run pins its transcript into the worktree with --session-dir.
  const readPaths: string[] = [];
  if (existsSync(source))
    for (const name of readdirSync(source)) {
      const path = join(source, name);
      // stat follows symlinks: dotfile managers link folders into place.
      const kind = statSync(path, { throwIfNoEntry: false });
      if (name === 'sessions' || !kind?.isDirectory()) continue;
      symlinkSync(path, join(home, name));
      readPaths.push(path);
    }
  const env: Record<string, string> = { PI_CODING_AGENT_DIR: home };
  for (const key of PI_SECRET_ENV)
    if (!context.env[key] && hostEnv[key]) env[key] = hostEnv[key] as string;
  const bindPaths: RunBind[] = [];
  // Keys travel beside the login, as on the host: auth.json holds one login per
  // provider, and a shell key for one provider must not sign out another.
  if (existsSync(join(source, 'auth.json'))) {
    // The run shares the host's login file, never a copy: a refresh in one
    // copy rotates the token and logs every other copy out.
    const login = join(home, 'auth.json');
    writeFileSync(login, '', { mode: 0o600 });
    bindPaths.push({
      source: realpathSync(join(source, 'auth.json')),
      target: login,
    });
  }
  return {
    env,
    readPaths,
    writePaths: [],
    ...(bindPaths.length ? { bindPaths } : {}),
  };
}
