import {
  copyFileSync,
  existsSync,
  mkdirSync,
  readdirSync,
  realpathSync,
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
    for (const entry of readdirSync(configDir, { withFileTypes: true })) {
      const path = join(configDir, entry.name);
      if (entry.isDirectory()) {
        symlinkSync(path, join(config, entry.name));
        readPaths.push(path);
      } else if (entry.isFile()) copyFileSync(path, join(config, entry.name));
    }
  }
  const env: Record<string, string> = {};
  for (const key of OPENCODE_SECRET_ENV)
    if (!context.env[key] && hostEnv[key]) env[key] = hostEnv[key] as string;
  const bindPaths: RunBind[] = [];
  const keyed = OPENCODE_SECRET_ENV.some((key) => context.env[key] || env[key]);
  if (!keyed && existsSync(join(dataDir, 'auth.json'))) {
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
