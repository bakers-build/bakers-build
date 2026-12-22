import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import {
  type AgentRunContext,
  type AgentRunPreparation,
  stageHome,
} from '@bakers-build/conductor/contract';
import { DispatchBlocked } from '@bakers-build/core';

/** The model credentials a Claude run may receive from the secrets file. */
export const CLAUDE_SECRET_ENV = [
  'CLAUDE_CODE_OAUTH_TOKEN',
  'ANTHROPIC_API_KEY',
] as const;

export function encodeClaudeProjectDir(cwd: string): string {
  return cwd.replace(/[^a-zA-Z0-9]/g, '-');
}

/** Prepare Claude's files in the home supplied by any execution backend. */
export function prepareClaudeRun(
  context: AgentRunContext,
  configDir: string,
): AgentRunPreparation {
  const source = context.env.CLAUDE_CONFIG_DIR ?? configDir;
  const config = join(context.homePath, '.claude');
  mkdirSync(config, { recursive: true });
  // Bypass consent is a user setting. A new private home has none, so a
  // `yolo` run would stop at Claude Code's bypass permissions dialog.
  const settings = existsSync(join(source, 'settings.json'))
    ? JSON.parse(readFileSync(join(source, 'settings.json'), 'utf8'))
    : {};
  writeFileSync(
    join(config, 'settings.json'),
    JSON.stringify({ ...settings, skipDangerousModePermissionPrompt: true }),
  );
  const state = existsSync(join(source, '.claude.json'))
    ? JSON.parse(readFileSync(join(source, '.claude.json'), 'utf8'))
    : {};
  delete state.primaryApiKey;
  const keys = CLAUDE_SECRET_ENV;
  const supplied = keys.some((name) => context.env[name]);
  const key = keys.find((name) => context.secrets?.[name]);
  const loginFile = join(source, '.credentials.json');
  // Env files are read at start, so only a login file heals this without a restart.
  if (!supplied && !key && !existsSync(loginFile))
    throw new DispatchBlocked(
      `claude: no login for the run: no credential file at ${loginFile}, and neither ${keys.join(' nor ')} is set in the shell or a bakers env file`,
      () => existsSync(loginFile),
    );
  const out = stageHome(context, {
    source,
    home: '.claude',
    homeEnv: 'CLAUDE_CONFIG_DIR',
    share: ['plugins'],
    persist: [join('projects', encodeClaudeProjectDir(context.workspacePath))],
    secrets: supplied || !key ? [] : [key],
    // A key replaces the login.
    sharedLogins: supplied || key ? [] : ['.credentials.json'],
  });
  const apiKey = context.env.ANTHROPIC_API_KEY ?? out.env.ANTHROPIC_API_KEY;
  writeFileSync(
    join(config, '.claude.json'),
    JSON.stringify({
      ...state,
      hasCompletedOnboarding: true,
      ...(apiKey
        ? {
            customApiKeyResponses: {
              approved: [apiKey.slice(-20)],
              rejected: [],
            },
          }
        : {}),
    }),
    { mode: 0o600 },
  );
  return out;
}
