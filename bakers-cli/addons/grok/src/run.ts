import { join } from 'node:path';
import {
  type AgentRunContext,
  type AgentRunPreparation,
  stageHome,
} from '@bakers-build/conductor/contract';

export function encodeGrokSessionCwd(cwd: string): string {
  return encodeURIComponent(cwd);
}

/** The model credential a Grok run may receive from the secrets file. */
export const GROK_SECRET_ENV = ['XAI_API_KEY'] as const;

/** Prepare Grok's files in the home supplied by any execution backend. */
export function prepareGrokRun(
  context: AgentRunContext,
  grokHome: string,
): AgentRunPreparation {
  const key = GROK_SECRET_ENV.some(
    (name) => context.env[name] || context.secrets?.[name],
  );
  return stageHome(context, {
    source: grokHome,
    home: '.grok',
    homeEnv: 'GROK_HOME',
    // A managed launch writes its profile into sandbox.toml; requirements.toml
    // keeps an enterprise policy in force.
    copy: ['config.toml', 'sandbox.toml', 'requirements.toml'],
    // Transcripts land in the user Grok home, where the conductor reads them.
    persist: [join('sessions', encodeGrokSessionCwd(context.workspacePath))],
    secrets: GROK_SECRET_ENV,
    // A key replaces the login.
    sharedLogins: key ? [] : ['auth.json'],
  });
}
