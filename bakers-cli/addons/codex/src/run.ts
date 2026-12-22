import { existsSync, lstatSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import {
  type AgentRunContext,
  type AgentRunPreparation,
  stageHome,
} from '@bakers-build/conductor/contract';

/**
 * Source directories shared read-only; everything else starts fresh and
 * writable in the private home, since Codex writes leftovers such as
 * thread-writer-locks at startup. Marketplace clones live in .tmp/marketplaces.
 */
const SHARED = ['plugins', 'skills', 'packages', '.tmp/marketplaces'];

/** The model credentials a Codex run may receive from the secrets file. */
export const CODEX_SECRET_ENV = ['CODEX_API_KEY', 'OPENAI_API_KEY'] as const;

/** Stands in for the host's refresh token in a run's login copy. */
const NO_REFRESH = 'bakers-no-refresh';

/** Prepare Codex's files in the home supplied by any execution backend. */
export function prepareCodexRun(
  context: AgentRunContext,
  configDir: string,
): AgentRunPreparation {
  const source = context.env.CODEX_HOME ?? configDir;
  const supplied = CODEX_SECRET_ENV.some((name) => context.env[name]);
  const key = CODEX_SECRET_ENV.find((name) => context.secrets?.[name]);
  const out = stageHome(context, {
    source,
    home: '.codex',
    homeEnv: 'CODEX_HOME',
    // Codex records project trust in config.toml, skips linked .rules files,
    // and the trusted-commands launcher adds a rule beside them.
    copy: ['config.toml', 'rules'],
    // Shared directories are linked each on its own: the runtimes refuse a
    // write path inside a read path. A symlinked one is left out.
    // shortcut: files such as the state DB and history start empty in the
    // private home and are discarded with it; link one if it must persist.
    share: SHARED.filter(
      (name) =>
        // lstat alone throws when a parent such as .tmp is no folder.
        existsSync(join(source, name)) &&
        lstatSync(join(source, name)).isDirectory(),
    ),
    // Transcripts land in the source home, where the conductor reads them.
    persist: ['sessions'],
    secrets: supplied || !key ? [] : [key],
  });
  // A key replaces the login.
  if (!supplied && !key && existsSync(join(source, 'auth.json'))) {
    // A private copy whose refresh token is a placeholder: a refresh in the
    // run can never rotate the host's token and log the host out.
    // shortcut: the run lives on the host's access token (~10 days); a run
    // that outlasts it fails until the host refreshes (any host codex call);
    // upgrade when Codex accepts a ChatGPT access token without a refresh token.
    const file = join(source, 'auth.json');
    const raw = readFileSync(file, 'utf8');
    let login: { tokens?: Record<string, unknown> } | null;
    try {
      login = JSON.parse(raw);
    } catch (error) {
      throw new Error(`Codex login ${file} is not valid JSON`, {
        cause: error,
      });
    }
    writeFileSync(
      join(context.homePath, '.codex', 'auth.json'),
      login?.tokens
        ? JSON.stringify({
            ...login,
            tokens: { ...login.tokens, refresh_token: NO_REFRESH },
          })
        : raw,
      { mode: 0o600 },
    );
  }
  return out;
}
