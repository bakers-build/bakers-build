import type { SpawnRunInput } from '@bakers-build/conductor/contract';
import { loadRunClone, slugify } from '@bakers-build/core';
import {
  type HerdrExecutorOptions,
  type ResolvedConfig,
  renderTemplate,
  resolveStateConfig,
} from './config.js';
import { type HerdrExec, isRecord, parseJson } from './pane-layout.js';
import { AGENT_SHELL_ENV, envArgs } from './panes.js';
import type { RunTerminal, RunTerminals } from './run-terminals.js';
import { parseTabList } from './workspace-close.js';
import { parseWorkspaceList } from './workspace-list.js';
import {
  listWorktrees,
  openCloneWorkspace,
  resolveWorktreeEntry,
  type WorktreeEntry,
} from './worktrees.js';

/**
 * Extract the open workspace id from `herdr worktree open`'s own JSON. herdr
 * returns it in the result envelope under any of these keys (herdr 0.7.x):
 * `workspace.workspace_id`, `worktree.open_workspace_id`, or
 * `root_pane.workspace_id`. Returns null when the payload carries none (e.g. an
 * error envelope), so the caller can fall back to a list lookup or surface the
 * failure. This is the reliable success path — no branch match involved.
 */
export function parseWorkspaceOpen(output: string): string | null {
  const parsed = parseJson(output, 'worktree open');
  const result = isRecord(parsed)
    ? (parsed.result as
        | {
            workspace?: { workspace_id?: unknown };
            worktree?: { open_workspace_id?: unknown };
            root_pane?: { workspace_id?: unknown };
          }
        | undefined)
    : undefined;
  const candidates = [
    result?.workspace?.workspace_id,
    result?.worktree?.open_workspace_id,
    result?.root_pane?.workspace_id,
  ];
  for (const c of candidates) {
    if (typeof c === 'string' && c) {
      return c;
    }
  }
  return null;
}

/**
 * Whether a tab label carries the exact `#<runId>` token that `startRun` emits
 * (`<identifier> · <state> #<run.id>`). Anchored on the trailing token and
 * compared numerically, so `#4339` never matches `#43390` / `#433` (BB-183
 * AC-3). A label with no trailing `#<digits>` token (a non-run tab) never
 * matches.
 */
function labelMatchesRun(label: string, runId: number): boolean {
  const m = label.match(/#(\d+)$/);
  return m !== null && Number(m[1]) === runId;
}

function parseTabCreate(output: string): { paneId: string; tabId: string } {
  const parsed = parseJson(output, 'tab create');
  const result = isRecord(parsed)
    ? (parsed.result as
        | {
            root_pane?: { pane_id?: unknown };
            tab?: { tab_id?: unknown };
          }
        | undefined)
    : undefined;
  const paneId = result?.root_pane?.pane_id;
  const tabId = result?.tab?.tab_id;
  if (typeof paneId !== 'string' || typeof tabId !== 'string') {
    throw new Error('herdr tab create returned invalid schema');
  }
  return { paneId, tabId };
}

/** A ticket run's terminal: a tab of its branch's workspace, labelled `… #<runId>`. */
export class TicketTabs implements RunTerminals {
  constructor(
    private readonly options: HerdrExecutorOptions,
    private readonly execHerdr: HerdrExec,
  ) {}

  /** List worktrees anchored to the parent repo root (see {@link listWorktrees}). */
  private listWorktrees(): Promise<WorktreeEntry[]> {
    return listWorktrees(this.execHerdr, this.options.root);
  }

  /**
   * Find the worktree entry (path + open_workspace_id) for a branch via
   * worktree list. Returns null if the branch has no worktree.
   */
  private async findWorktreeByBranch(
    branch: string,
  ): Promise<WorktreeEntry | null> {
    const entries = await this.listWorktrees();
    return entries.find((e) => e.branch === branch) ?? null;
  }

  /**
   * Find the open_workspace_id for a worktree by its stable `worktreePath`
   * (falling back to `branch`; see {@link resolveWorktreeEntry}). Unlike
   * {@link findWorktreeByBranch}, this does not rely on the mutable branch —
   * it is the `open` lookup the BB-114 fix hangs on. Returns null when the
   * worktree is not listed as open.
   */
  private async findOpenWorkspace(
    branch: string,
    worktreePath?: string,
  ): Promise<string | null> {
    const entries = await this.listWorktrees();
    return (
      resolveWorktreeEntry(entries, branch, worktreePath)?.open_workspace_id ??
      null
    );
  }

  async open(input: SpawnRunInput): Promise<RunTerminal> {
    const branchName = input.ticket.branchName;
    const workspacePath = input.workspacePath;
    const cfg: ResolvedConfig = resolveStateConfig(
      this.options,
      input.ticket.state,
    );
    // 1. Already-open workspace for THIS worktree, keyed by the stable
    //    identifier-derived PATH — never the branch (BB-114): the checked-out
    //    branch is mutable (a coding agent may switch/rename it) and herdr
    //    reports `null` for a detached HEAD, so a branch match is unreliable.
    let workspaceId = await this.findOpenWorkspace(branchName, workspacePath);
    // A run clone is a worktree only the host registered: open it by path.
    if (!workspaceId && loadRunClone(workspacePath))
      workspaceId = await openCloneWorkspace(
        this.execHerdr,
        this.options.root,
        branchName,
        workspacePath,
      );

    // 2. Open workspace if not already open. Reattach from the PARENT repo
    //    root, never the linked worktree path: herdr rejects an open whose
    //    --cwd is a linked worktree with `linked_worktree_source` ("New and
    //    open actions start from the repo parent workspace"), so passing
    //    input.workspacePath (the linked path) makes every first dispatch of a
    //    closed-on-disk worktree fail — the run is released and re-claimed in a
    //    loop. Mirrors the teardown's reattach. Fall back to the linked path
    //    only when no root is configured (rootless test callers).
    if (!workspaceId) {
      const openOutput = await this.execHerdr([
        'worktree',
        'open',
        '--cwd',
        this.options.root ?? workspacePath,
        '--branch',
        branchName,
        '--no-focus',
        '--json',
      ]);
      // Take the id from `open`'s OWN output — the reliable success path, with
      // no branch match. Only if it carries none do we re-derive from the list
      // (matched by the stable path, not the branch).
      workspaceId = parseWorkspaceOpen(openOutput);
      if (!workspaceId) {
        const entries = await this.listWorktrees();
        workspaceId =
          resolveWorktreeEntry(entries, branchName, workspacePath)
            ?.open_workspace_id ?? null;
        if (!workspaceId) {
          // Surface the ACTUAL cause (AC #3): herdr's own open output and the
          // worktree state it listed — not just the generic per-branch message.
          throw new Error(
            `herdr worktree open did not yield a workspace id for path ${workspacePath} (branch ${branchName}). ` +
              `open output: ${openOutput.trim()}; listed worktrees: ${JSON.stringify(entries)}`,
          );
        }
      }
    }

    const vars: Record<string, string> = {
      identifier: input.ticket.identifier,
      title: input.ticket.title,
      title_slug: slugify(input.ticket.title),
      run_uuid: input.run.uuid,
      workspace_path: input.workspacePath,
    };

    // 3. Create tab — NO --json flag; label includes the run-id token. The tab's
    // root pane IS the agent pane, so it is created carrying the agent-shell
    // marker: the interactive shell must see it at startup for the user's opt-in
    // history isolation to fire (BB-64). The run's own env (BB-99) stays out
    // of here — it travels inside a 0600 launch script, so no secret moves into
    // the pane environment or the typed line.
    const { paneId: rootPaneId, tabId } = parseTabCreate(
      await this.execHerdr([
        'tab',
        'create',
        '--workspace',
        workspaceId,
        '--label',
        `${input.ticket.identifier} · ${input.ticket.state} #${input.run.id}`,
        '--no-focus',
        ...envArgs(AGENT_SHELL_ENV),
      ]),
    );

    // BB-374: panel label on the state root pane (best-effort). Tab --label
    // above stays the stop/state matching string and is intentionally not the
    // resolved StateConfig.tab_label path.
    await this.execHerdr([
      'pane',
      'rename',
      rootPaneId,
      renderTemplate(cfg.panelLabel, vars),
    ]).catch(() => {});

    return {
      paneId: rootPaneId,
      panes: cfg.panes,
      vars,
      sessionRef: branchName,
      close: async () => {
        await this.execHerdr(['tab', 'close', tabId]).catch(() => {});
      },
    };
  }

  /**
   * Close ONLY the branch-workspace tab whose label carries the `#<runId>`
   * token (`herdr tab close <tab_id>`), killing that PTY (BB-183). The run
   * identity lives in the tab label, so teardown is run-scoped: a sibling run's
   * tab and any non-run tab in the same workspace are left untouched, and a
   * missing match is a quiet no-op. Best-effort: a failing close is swallowed.
   * No `/exit`/C-c and no `(done)` rename — the matched tab simply goes away.
   * The branch worktree is untouched (that is `HerdrWorkspace.remove`).
   */
  async cleanup(branch: string, runId: number): Promise<void> {
    // A branch without a herdr worktree may be an older run clone's plain
    // workspace, found by its label.
    const entry = await this.findWorktreeByBranch(branch);
    const workspaceId = entry
      ? (entry.open_workspace_id ?? null)
      : (parseWorkspaceList(await this.execHerdr(['workspace', 'list'])).find(
          (workspace) => workspace.label === branch,
        )?.workspaceId ?? null);
    if (!workspaceId) {
      return;
    }
    const tabs = parseTabList(
      await this.execHerdr(['tab', 'list', '--workspace', workspaceId]),
    );
    const match = tabs.find((tab) => labelMatchesRun(tab.label, runId));
    if (!match) {
      return; // no tab for this run — quiet best-effort no-op (AC-4)
    }
    try {
      await this.execHerdr(['tab', 'close', match.tabId]);
    } catch {
      // ignore — best-effort: a failing tab-close must not abort finalisation
    }
  }
}
