// The ddev addon's agent tools, served by the conductor on the worktree bound
// to the run. Command tools: every `ddev` call goes through the conductor's
// `request.run`, so the worktree's runtime decides where DDEV runs. Each call
// first checks that DDEV resolves the worktree's own project: an unregistered
// worktree makes DDEV fall back to the registered parent checkout, whose
// containers no run may touch. Typed structurally against the conductor's tool
// contract, so this addon needs no conductor dependency.

import { realpathSync } from 'node:fs';
import { resolve } from 'node:path';

/** Output beyond this many characters is cut from the front. */
export const OUTPUT_CAP = 64 * 1024;
const START_TIMEOUT_MS = 10 * 60_000;
const TIMEOUT_MS = 5 * 60_000;
const RUN_TIMEOUT_MS = 30 * 60_000;

export interface Request {
  worktreePath: string;
  args: Record<string, unknown>;
  signal: AbortSignal;
  /** The conductor's command runner, set for command tools. */
  run?(
    command: string,
    options?: { timeoutMs?: number; args?: readonly string[] },
  ): Promise<{ exitCode: number; output: string }>;
}
export type Handler = (req: Request) => Promise<{ text: string }>;

const tail = (s: string) => (s.length > OUTPUT_CAP ? s.slice(-OUTPUT_CAP) : s);
const real = (path: string) => {
  try {
    return realpathSync(path);
  } catch {
    return resolve(path);
  }
};

export function ddevTools(): Record<string, Handler> {
  const ddev = async (
    req: Request,
    args: string,
    timeoutMs = TIMEOUT_MS,
    argv?: readonly string[],
  ) => {
    if (!req.run)
      throw new Error('ddev tools run only through the runner command runner');
    const { exitCode, output } = await req.run(`ddev ${args}`, {
      timeoutMs,
      ...(argv ? { args: argv } : {}),
    });
    const text = `exit ${exitCode}\n${tail(output)}`;
    if (exitCode !== 0) throw new Error(text);
    return { exitCode, output, text };
  };
  /** The described project, refused unless its approot is the worktree. */
  const ownProject = async (req: Request) => {
    const { output } = await ddev(req, 'describe -j');
    let raw: Record<string, unknown> | undefined;
    try {
      raw = JSON.parse(output.trim().split('\n').pop() ?? '').raw;
    } catch {}
    const approot = typeof raw?.approot === 'string' ? raw.approot : undefined;
    if (!raw || !approot || real(approot) !== real(req.worktreePath)) {
      throw new Error(
        `DDEV resolves the project at ${approot ?? '(unknown)'}, not this worktree (${req.worktreePath}); run bash .bakers/scripts/worktree-post.sh in the worktree to register it.\n${tail(output)}`,
      );
    }
    return raw;
  };
  /**
   * A failed image build step (log-stderr.sh) makes DDEV rebuild without cache
   * on every start, silently; surface it as the start's error instead.
   */
  const guarded = async (req: Request, started: { text: string }) => {
    const check = 'exec log-stderr.sh --show';
    const { output } = await ddev(req, check);
    if (output.trim())
      throw new Error(`${started.text}\nddev ${check}:\n${tail(output)}`);
    return started;
  };
  return {
    ddev_status: async (req) => {
      const raw = await ownProject(req);
      return {
        text: JSON.stringify({
          name: raw.name,
          status: raw.status,
          primary_url: raw.primary_url,
          services: Object.fromEntries(
            Object.entries(
              (raw.services ?? {}) as Record<string, { status?: string }>,
            ).map(([name, s]) => [name, s.status]),
          ),
        }),
      };
    },
    ddev_start: async (req) => {
      await ownProject(req);
      return {
        text: (await guarded(req, await ddev(req, 'start', START_TIMEOUT_MS)))
          .text,
      };
    },
    // Offered only where the environment runs inside the run, which owns its only DDEV project.
    ddev: async (req) => {
      const argv = req.args.args as string[];
      const done = await ddev(req, '"$@"', RUN_TIMEOUT_MS, argv);
      return {
        text: ['start', 'restart'].includes(argv[0] ?? '')
          ? (await guarded(req, done)).text
          : done.text,
      };
    },
  };
}
