import { existsSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import {
  type AgentRunContext,
  type AgentRunPreparation,
  stageHome,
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
): AgentRunPreparation {
  const source = context.env.PI_CODING_AGENT_DIR ?? agentDir;
  // stat follows symlinks: dotfile managers link folders into place.
  const isFolder = (name: string) =>
    statSync(join(source, name), { throwIfNoEntry: false })?.isDirectory();
  return stageHome(context, {
    source,
    home: join('.pi', 'agent'),
    homeEnv: 'PI_CODING_AGENT_DIR',
    // pi writes settings back, so they are copies.
    copy: ['settings.json', 'models.json'],
    // Extensions, skills, prompts and themes are shared read-only. Sessions stay
    // private: a run pins its transcript into the worktree with --session-dir.
    share: existsSync(source)
      ? readdirSync(source).filter(
          (name) => name !== 'sessions' && isFolder(name),
        )
      : [],
    // Keys travel beside the login, as on the host: auth.json holds one login per
    // provider, and a shell key for one provider must not sign out another.
    secrets: PI_SECRET_ENV,
    sharedLogins: ['auth.json'],
  });
}
