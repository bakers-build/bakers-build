import {
  copyFileSync,
  cpSync,
  existsSync,
  lstatSync,
  mkdirSync,
  readFileSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { dirname, join } from 'node:path';
import type {
  AgentRunContext,
  AgentRunPreparation,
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
  hostEnv: Readonly<Record<string, string | undefined>> = context.secrets ?? {},
): AgentRunPreparation {
  const source = context.env.CODEX_HOME ?? configDir;
  const home = join(context.homePath, '.codex');
  mkdirSync(home, { recursive: true });
  // Transcripts land in the source home, where the conductor reads them.
  const sessions = join(source, 'sessions');
  mkdirSync(sessions, { recursive: true });
  symlinkSync(sessions, join(home, 'sessions'));
  // Writable copies: Codex records project trust in config.toml, skips linked
  // .rules files, and the trusted-commands launcher adds a rule beside them.
  if (existsSync(join(source, 'config.toml')))
    copyFileSync(join(source, 'config.toml'), join(home, 'config.toml'));
  if (existsSync(join(source, 'rules')))
    cpSync(join(source, 'rules'), join(home, 'rules'), {
      recursive: true,
      dereference: true,
    });
  // Shared directories are linked each on its own: the runtimes refuse a
  // write path inside a read path.
  // shortcut: files such as the state DB and history start empty in the
  // private home and are discarded with it; link one if it must persist.
  const readPaths: string[] = [];
  for (const name of SHARED) {
    const path = join(source, name);
    if (!existsSync(path) || !lstatSync(path).isDirectory()) continue;
    mkdirSync(dirname(join(home, name)), { recursive: true });
    symlinkSync(path, join(home, name));
    readPaths.push(path);
  }
  const keys = CODEX_SECRET_ENV;
  const env: Record<string, string> = { CODEX_HOME: home };
  if (!keys.some((key) => context.env[key])) {
    const key = keys.find((name) => hostEnv[name]);
    if (key) env[key] = hostEnv[key] as string;
    else if (existsSync(join(source, 'auth.json'))) {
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
        join(home, 'auth.json'),
        login?.tokens
          ? JSON.stringify({
              ...login,
              tokens: { ...login.tokens, refresh_token: NO_REFRESH },
            })
          : raw,
        { mode: 0o600 },
      );
    }
  }
  return { env, readPaths, writePaths: [sessions] };
}
