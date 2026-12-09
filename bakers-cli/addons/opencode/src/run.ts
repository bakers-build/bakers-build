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

/** Provider keys an OpenCode run may receive from the secrets file. */
export const OPENCODE_SECRET_ENV = [
  'ANTHROPIC_API_KEY',
  'OPENAI_API_KEY',
  'GEMINI_API_KEY',
  'OPENROUTER_API_KEY',
] as const;

/**
 * Prepare OpenCode's files in the home supplied by any execution backend. The
 * runtimes set HOME to that home, so OpenCode finds them at its XDG defaults.
 */
export function prepareOpencodeRun(
  context: AgentRunContext,
  dataDir: string,
  configDir: string,
  hostEnv: Readonly<Record<string, string | undefined>> = context.secrets ?? {},
): AgentRunPreparation {
  const data = join(context.homePath, '.local', 'share', 'opencode');
  mkdirSync(data, { recursive: true });
  // Transcripts land in the host storage, where the conductor reads them.
  const storage = join(dataDir, 'storage');
  mkdirSync(storage, { recursive: true });
  symlinkSync(storage, join(data, 'storage'));
  // Config files are writable copies; its folders (agents, commands, plugins) are shared read-only.
  const readPaths: string[] = [];
  if (existsSync(configDir)) {
    const config = join(context.homePath, '.config', 'opencode');
    mkdirSync(config, { recursive: true });
    for (const name of readdirSync(configDir)) {
      const path = join(configDir, name);
      // stat follows symlinks: dotfile managers link config into place.
      const kind = statSync(path, { throwIfNoEntry: false });
      if (kind?.isDirectory()) {
        symlinkSync(path, join(config, name));
        readPaths.push(path);
      } else if (kind?.isFile()) copyFileSync(path, join(config, name));
    }
  }
  const env: Record<string, string> = {};
  for (const key of OPENCODE_SECRET_ENV)
    if (!context.env[key] && hostEnv[key]) env[key] = hostEnv[key] as string;
  const bindPaths: RunBind[] = [];
  // Keys travel beside the login, as on the host: auth.json holds one login per
  // provider, and a shell key for one provider must not sign out another.
  if (existsSync(join(dataDir, 'auth.json'))) {
    // The run shares the host's login file, never a copy: a refresh in one
    // copy rotates the token and logs every other copy out.
    const login = join(data, 'auth.json');
    writeFileSync(login, '', { mode: 0o600 });
    bindPaths.push({
      source: realpathSync(join(dataDir, 'auth.json')),
      target: login,
    });
  }
  return {
    env,
    readPaths,
    writePaths: [storage],
    ...(bindPaths.length ? { bindPaths } : {}),
  };
}
