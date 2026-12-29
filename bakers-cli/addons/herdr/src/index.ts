import { rmSync } from 'node:fs';
import type {
  BbExecutor,
  ExecutorCapabilities,
  ExecutorPlugin,
  OpenWorkspaceContext,
  SpawnedSession,
  SpawnRunInputBase,
} from '@bakers-build/conductor/contract';
import type { ConductorLogger } from '@bakers-build/core';
import { exec, loadRunClone, shellQuote } from '@bakers-build/core';
import type { HerdrExecutorOptions } from './config.js';
import {
  type LaunchScript,
  watchLaunch,
  writeLaunchScript,
} from './launch-script.js';
import {
  applyOpenLayout,
  DEFAULT_OPEN_LAYOUT,
  isEmptyLayout,
  parseFirstPane,
  parseRootPane,
  type RootPane,
} from './open-layout.js';
import { applyPaneLayout, type HerdrExec } from './pane-layout.js';
import { AGENT_SHELL_ENV } from './panes.js';
import { deriveHerdrRoot } from './root-anchor.js';
import type { RunTerminals } from './run-terminals.js';
import { herdrServerPreflight } from './server-preflight.js';
import { hasThreadTerminal, ThreadWorkspaces } from './thread-workspaces.js';
import { TicketTabs } from './ticket-tabs.js';
import {
  closeBranchWorkspace,
  sweepLeftoverWorkspaces,
  type WorkspaceCloseDeps,
} from './workspace-close.js';
import {
  listWorktrees,
  openCloneWorkspace,
  resolveWorktreeEntry,
  type WorktreeEntry,
} from './worktrees.js';

export { DEFAULT_OPEN_LAYOUT, type OpenLayout } from './open-layout.js';
export type { HerdrExec } from './pane-layout.js';
export { envArgs } from './panes.js';
// BB-139: the herdr workspace lives in the same package now (the separate
// @bakers-build/addon-herdr-workspace was merged in). The package DEFAULT export
// stays the executor (below); herdrWorkspace + HerdrWorkspace are named exports.
export {
  HerdrWorkspace,
  type HerdrWorkspaceOptions,
  herdrWorkspace,
} from './workspace.js';
export {
  parseWorkspaceList,
  type WorkspaceEntry,
} from './workspace-list.js';

async function defaultExec(
  args: string[],
  opts?: { redactArgs?: (args: string[]) => string[] },
): Promise<string> {
  return exec('herdr', args, opts);
}

const noopLogger: ConductorLogger = {
  debug() {},
  info() {},
  warn() {},
  error() {},
};

export class HerdrExecutor implements BbExecutor {
  readonly id = 'herdr';

  constructor(
    private readonly options: HerdrExecutorOptions,
    private readonly execHerdr: HerdrExec = defaultExec,
    private readonly logger: ConductorLogger = noopLogger,
    private readonly terminals: RunTerminals = new TicketTabs(
      options,
      execHerdr,
    ),
  ) {}

  capabilities(): ExecutorCapabilities {
    return {
      persistent: true,
      ...(this.terminals instanceof ThreadWorkspaces
        ? { placesThreads: true }
        : {}),
    };
  }

  /** List worktrees anchored to the parent repo root (see {@link listWorktrees}). */
  private listWorktrees(): Promise<WorktreeEntry[]> {
    return listWorktrees(this.execHerdr, this.options.root);
  }

  /**
   * Lay out a freshly created worktree's herdr workspace with the `open`
   * layout (BB-139/BB-234) — after `after_create`, which builds what the layout
   * command may name (BB-237). The worktree may come from any workspace: its
   * herdr workspace is found by path (falling back to `branch`), or opened from
   * the parent repo root when none is open yet. Best-effort: nothing resolvable
   * is a silent no-op, a failure is logged and swallowed.
   */
  async openWorkspace(path: string, ctx: OpenWorkspaceContext): Promise<void> {
    // `??`, not `||`: an explicit `open: {}` must survive as the opt-out.
    const open = this.options.open ?? DEFAULT_OPEN_LAYOUT;
    if (isEmptyLayout(open)) {
      return;
    }
    let root: RootPane | null = null;
    try {
      const entry = resolveWorktreeEntry(
        await this.listWorktrees(),
        ctx.branch,
        path,
      );
      // A run clone is a worktree only the host registered: open it by path.
      const open =
        entry?.open_workspace_id ??
        (loadRunClone(path)
          ? await openCloneWorkspace(
              this.execHerdr,
              this.options.root,
              ctx.branch,
              path,
            )
          : undefined);
      if (open) {
        root = parseFirstPane(
          await this.execHerdr(['pane', 'list', '--workspace', open]),
        );
      } else {
        root = parseRootPane(
          await this.execHerdr([
            'worktree',
            'open',
            '--cwd',
            this.options.root ?? path,
            '--branch',
            ctx.branch,
            '--no-focus',
            '--json',
          ]),
          'worktree open',
        );
      }
    } catch (err) {
      this.logger.warn(
        { branch: ctx.branch, worktree: path, err: String(err) },
        'herdr open-layout failed (best-effort, ignored)',
      );
      return;
    }
    if (!root) {
      return;
    }
    await applyOpenLayout(this.execHerdr, this.logger, open, root, path, ctx);
  }

  async startRun(input: SpawnRunInputBase): Promise<SpawnedSession> {
    const terminal = await this.terminals.open(input);
    let launch: LaunchScript | undefined;
    try {
      // Run the agent via a short `sh '<script>'` line in the root pane,
      // then split each configured pane — the shared pane-layout primitive
      // (same code path as the workspace open pane). The assembled command
      // (env prefixes + agent argv) lives in a 0600 file, so the typed line
      // stays under the tty canonical cap and secrets never appear in the
      // pane scrollback or exec log. startRun then waits for `started`
      // (slow shells) and a short exit window after that (immediate death).
      // The layout panes belong to the run too, so they are marked as
      // agent shells as well — the executor opts in, the workspace's open-layout
      // caller does not (BB-64). commandFor / writeLaunchScript sit inside
      // the try so an invalid env key or a temp-dir write error still closes
      // the terminal.
      launch = writeLaunchScript(this.commandFor(input), input.agent);
      await applyPaneLayout(
        this.execHerdr,
        terminal.paneId,
        { command: launch.typedCommand, panes: terminal.panes },
        input.workspacePath,
        terminal.vars,
        { env: AGENT_SHELL_ENV },
      );
      await watchLaunch(launch, {
        ...(this.options.launch_watch ?? {}),
        readPane: () =>
          this.execHerdr(['pane', 'read', terminal.paneId, '--lines', '40']),
      });

      return { sessionRef: terminal.sessionRef };
    } catch (err) {
      // Drop the 0600 command file (secrets), then close only what `open` made.
      if (launch) {
        rmSync(launch.dir, { recursive: true, force: true });
      }
      await terminal.close();
      throw err;
    }
  }

  /**
   * No-op: at finalise time the agent is idle and its transcript is already on
   * disk; the {@link cleanupRun} tab-close kills the PTY, so the agent dies
   * implicitly. Kept to satisfy the run lifecycle seam.
   */
  async stopRun(_key: string): Promise<void> {}

  /** End ONE run's terminal; a sibling run's is left alone. See {@link RunTerminals}. */
  cleanupRun(key: string, runId: number): Promise<void> {
    return this.terminals.cleanup(key, runId);
  }

  hasTerminal(thread: string): Promise<boolean> {
    return hasThreadTerminal(this.execHerdr, thread);
  }

  /**
   * Close the branch workspace this executor opened, once the reaper removed
   * its worktree (e.g. with workspace-git). See {@link closeBranchWorkspace}.
   */
  closeWorkspace(branch: string, worktreePath?: string): Promise<boolean> {
    return closeBranchWorkspace(this.closeDeps(), branch, worktreePath);
  }

  /** Close leftovers of earlier versions. See {@link sweepLeftoverWorkspaces}. */
  sweepWorkspaces(): Promise<boolean> {
    return sweepLeftoverWorkspaces(this.closeDeps());
  }

  private closeDeps(): WorkspaceCloseDeps {
    return {
      ...(this.options.root !== undefined ? { root: this.options.root } : {}),
      execHerdr: this.execHerdr,
      logger: this.logger,
      // `??`, as in openWorkspace: `open: {}` is the opt-out.
      open: this.options.open ?? DEFAULT_OPEN_LAYOUT,
    };
  }

  private commandFor(input: SpawnRunInputBase): string {
    const env = Object.entries(input.env ?? {}).map(([key, value]) => {
      if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(key)) {
        throw new Error(`invalid environment variable name for herdr: ${key}`);
      }
      return `${key}=${shellQuote(value)}`;
    });
    // herdr is agent-agnostic: it runs the command the conductor (via the agent
    // plugin) provides, falling back to the configured default. No prompt build
    // and no agent-specific flags here. Non-interactive `sh` eval's the line,
    // so the binary must resolve through PATH (aliases are not loaded).
    const command = input.command ?? this.options.command ?? 'claude';
    return [...env, command].join(' ');
  }
}

export function herdrExecutor(
  options: HerdrExecutorOptions = {},
): ExecutorPlugin {
  const rootOf = (config: { config_path: string }) =>
    deriveHerdrRoot(config.config_path, {
      ...(options.root !== undefined ? { override: options.root } : {}),
      ...(options.execGit ? { execGit: options.execGit } : {}),
    });
  return {
    kind: 'executor',
    id: 'herdr',
    requiredModules: [],
    preflight: () => herdrServerPreflight(),
    async createThreadExecutor(config, deps) {
      const root = await rootOf(config);
      return new HerdrExecutor(
        {
          command: options.command ?? 'claude',
          root,
          ...(options.launch_watch
            ? { launch_watch: options.launch_watch }
            : {}),
        },
        defaultExec,
        deps.logger,
        new ThreadWorkspaces(root, defaultExec),
      );
    },
    async createExecutor(config, deps) {
      // Hooks used to ride on this addon's options; now only the conductor runs
      // them, so a leftover would drop silently. Fail loudly instead.
      if ((options as { hooks?: unknown }).hooks !== undefined) {
        throw new Error(
          "@bakers-build/addon-herdr no longer takes `with.hooks`: move them to the runner config's top-level `hooks`",
        );
      }
      // Derive the parent repo root via the single shared anchor (BB-177) so
      // worktree open reattaches from the main clone, not the linked worktree
      // — identical derivation to the sibling herdrWorkspace.
      const root = await rootOf(config);
      return new HerdrExecutor(
        {
          command: options.command ?? 'claude',
          root,
          ...(options.open ? { open: options.open } : {}),
          ...(options.default ? { default: options.default } : {}),
          ...(options.states ? { states: options.states } : {}),
          ...(options.launch_watch
            ? { launch_watch: options.launch_watch }
            : {}),
        },
        defaultExec,
        deps.logger,
      );
    },
  };
}

// Default export: this module also exports the `HerdrExecutor` class, so the
// config resolver's auto-pick (no `export:`) sees 2 function exports and
// would otherwise throw "specify export" — see conductor/src/config.ts
// `loadNamedPlugin`. The default export makes the factory win.
export default herdrExecutor;
