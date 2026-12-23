/** Stages the private home of one run from a harness's folder on the host. */

import {
  chmodSync,
  cpSync,
  existsSync,
  mkdirSync,
  realpathSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { dirname, join } from 'node:path';
import type { AgentRunContext, AgentRunPreparation } from './agent.js';

/** What a run gets of a harness's host folder. Names are relative to `source` and `home` alike. */
export interface RunHomeLayout {
  /** The harness's folder on the host. */
  source: string;
  /** The folder below the run home that takes its place. */
  home: string;
  /** The env variable that points the harness at the staged home. */
  homeEnv?: string;
  /** Folders to create before anything is put in them, with their mode: `{ credentials: 0o700 }`. */
  dirs?: Readonly<Record<string, number>>;
  /** Files and folders the run may change without touching the host's. */
  copy?: readonly string[];
  /** Folders linked read-only. */
  share?: readonly string[];
  /** Transcript folders: created on the host and linked, so they outlive the run. */
  persist?: readonly string[];
  /** Names forwarded from `context.secrets`; one set in `context.env` wins. */
  secrets?: readonly string[];
  /** Login files the run shares with the host; never list one in `copy` too. */
  sharedLogins?: readonly string[];
}

/** Stage one folder of the run home. Sources missing on the host are skipped. */
export function stageHome(
  context: AgentRunContext,
  layout: RunHomeLayout,
): AgentRunPreparation {
  const { source, homeEnv } = layout;
  const home = join(context.homePath, layout.home);
  mkdirSync(home, { recursive: true });
  for (const [name, mode] of Object.entries(layout.dirs ?? {})) {
    mkdirSync(join(home, name), { recursive: true, mode });
    // mkdir applies the umask and leaves an existing folder's mode alone.
    chmodSync(join(home, name), mode);
  }
  const present = (names: readonly string[] = []) =>
    names.filter((name) => existsSync(join(source, name)));

  for (const name of present(layout.copy))
    cpSync(join(source, name), join(home, name), {
      recursive: true,
      dereference: true,
    });

  const link = (name: string) => {
    mkdirSync(dirname(join(home, name)), { recursive: true });
    symlinkSync(join(source, name), join(home, name));
    return join(source, name);
  };
  const readPaths = present(layout.share).map(link);
  const persist = layout.persist ?? [];
  for (const name of persist)
    mkdirSync(join(source, name), { recursive: true });
  const writePaths = persist.map(link);

  const env: Record<string, string> = homeEnv ? { [homeEnv]: home } : {};
  for (const name of layout.secrets ?? []) {
    const secret = context.secrets?.[name];
    if (!context.env[name] && secret) env[name] = secret;
  }
  // The run shares the host's login file, never a copy: a refresh in one copy
  // rotates the token and logs every other copy out.
  const bindPaths = present(layout.sharedLogins).map((name) => {
    const target = join(home, name);
    mkdirSync(dirname(target), { recursive: true });
    writeFileSync(target, '', { mode: 0o600 });
    return { source: realpathSync(join(source, name)), target };
  });

  return {
    env,
    readPaths,
    writePaths,
    ...(bindPaths.length ? { bindPaths } : {}),
  };
}
