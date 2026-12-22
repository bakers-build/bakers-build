import { existsSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import {
  type AgentRunContext,
  type AgentRunPreparation,
  stageHome,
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
): AgentRunPreparation {
  const data = stageHome(context, {
    source: dataDir,
    home: join('.local', 'share', 'opencode'),
    // Transcripts land in the host storage, where the conductor reads them.
    persist: ['storage'],
    // Keys travel beside the login, as on the host: auth.json holds one login per
    // provider, and a shell key for one provider must not sign out another.
    secrets: OPENCODE_SECRET_ENV,
    sharedLogins: ['auth.json'],
  });
  if (!existsSync(configDir)) return data;
  // stat follows symlinks: dotfile managers link config into place.
  const entries = readdirSync(configDir).map((name) => ({
    name,
    kind: statSync(join(configDir, name), { throwIfNoEntry: false }),
  }));
  // Config files are writable copies; its folders (agents, commands, plugins) are shared read-only.
  const config = stageHome(context, {
    source: configDir,
    home: join('.config', 'opencode'),
    copy: entries.filter((e) => e.kind?.isFile()).map((e) => e.name),
    share: entries.filter((e) => e.kind?.isDirectory()).map((e) => e.name),
  });
  return { ...data, readPaths: config.readPaths };
}
