import { rmSync } from 'node:fs';
import {
  isThreadName,
  type LaunchScript,
  renderTemplate,
  requireRows,
  threadName,
  truncateOpenTabTitle,
  watchLaunch,
  writeLaunchScript,
} from '@bakers-build/addon-herdr/shared';
import type {
  BbExecutor,
  ConductorFileConfig,
  ExecutorCapabilities,
  ExecutorDeps,
  ExecutorPlugin,
  OpenWorkspaceContext,
  SpawnedSession,
  SpawnRunInput,
  SpawnRunInputBase,
  SpawnThreadInput,
} from '@bakers-build/conductor/contract';
import type { ConductorLogger } from '@bakers-build/core';
import {
  deriveCheckoutRoot,
  loadRunClone,
  shellQuote,
  slugify,
} from '@bakers-build/core';
import { type OrcaExecutorOptions, resolveTabLabel } from './config.js';
import {
  assertOrcaReachable,
  createOrcaExec,
  isRecord,
  type OrcaExec,
} from './orca-cli.js';
import {
  DEFAULT_ADOPT_TIMEOUT_MS,
  DEFAULT_OPEN_LAYOUT,
  defaultSleep,
  noopLogger,
  registerRepo,
  type Sleep,
  waitForAdoption,
} from './workspace.js';

export type { OrcaExecutorOptions } from './config.js';
export { OrcaError, type OrcaExec } from './orca-cli.js';
export {
  type OrcaOpenLayout,
  OrcaWorkspace,
  type OrcaWorkspaceOptions,
  orcaWorkspace,
} from './workspace.js';

/** Exact trailing `#<runId>` token, so `#7` never matches `#77`. */
function titleMatchesRun(title: unknown, runId: number): boolean {
  if (typeof title !== 'string') return false;
  const m = title.match(/#(\d+)$/);
  return m !== null && Number(m[1]) === runId;
}

/** What a run's terminal is called and how it is found again. */
interface TerminalNames {
  title(input: SpawnRunInputBase, options: OrcaExecutorOptions): string;
  /** `SpawnedSession.sessionRef`, and the `key` `cleanupRun` gets. */
  key(input: SpawnRunInputBase): string;
  /** Whether a listed terminal is this run's, judged by one of its titles. */
  matches(
    title: unknown,
    terminal: Record<string, unknown>,
    key: string,
    runId: number,
  ): boolean;
  /** The worktree whose terminal it is; default the run's workspace. */
  worktree?(
    options: OrcaExecutorOptions,
    input: SpawnRunInputBase,
  ): string | undefined;
  /** A failed cleanup is thrown: nothing but another call would end the agent. */
  throwOnFailure?: true;
}

const ticketTerminals: TerminalNames = {
  title: (input: SpawnRunInput, options) =>
    `${renderTemplate(resolveTabLabel(options, input.ticket.state), {
      identifier: input.ticket.identifier,
      state: input.ticket.state,
      title: input.ticket.title,
      title_slug: slugify(input.ticket.title),
      run_uuid: input.run.uuid,
      workspace_path: input.workspacePath,
    })} #${input.run.id}`,
  key: (input: SpawnRunInput) => input.ticket.branchName,
  matches: (title, { branch }, key, runId) =>
    typeof branch === 'string' &&
    branch.replace(/^refs\/heads\//, '') === key &&
    titleMatchesRun(title, runId),
};

/**
 * A thread's terminal is one of the main checkout or of its own worktree, whose
 * branch may change meanwhile. Orca knows no copy a thread may work in: that
 * terminal is one of the main checkout, and the launch goes to the copy itself.
 */
export const threadTerminals: TerminalNames = {
  title: ({ thread }: SpawnThreadInput) => threadName(thread),
  key: ({ thread }: SpawnThreadInput) => thread.uuid,
  matches: (title, _terminal, thread) => isThreadName(title, thread),
  worktree: ({ root }, { workspacePath }) =>
    loadRunClone(workspacePath) ? root : workspacePath,
  throwOnFailure: true,
};

/** Tab id → tab title from `terminal list --include-visual-layouts`. */
function visualTabTitles(layouts: unknown): Map<string, unknown> {
  const titles = new Map<string, unknown>();
  const walk = (node: unknown): void => {
    if (!isRecord(node)) return;
    if (Array.isArray(node.tabs)) {
      for (const tab of node.tabs) {
        if (isRecord(tab) && typeof tab.tabId === 'string') {
          titles.set(tab.tabId, tab.title);
        }
      }
    }
    walk(node.first);
    walk(node.second);
  };
  if (Array.isArray(layouts)) {
    for (const layout of layouts) {
      if (isRecord(layout)) walk(layout.root);
    }
  }
  return titles;
}

/**
 * Whether a listed terminal carries the title. Desktop Orca keeps the rename on
 * the tab while the terminal reports the agent's own title; headless Orca keeps
 * it on the terminal.
 */
function hasTitle(
  terminal: Record<string, unknown>,
  tabTitles: Map<string, unknown>,
  matches: (title: unknown) => boolean,
): boolean {
  return (
    matches(terminal.title) ||
    (typeof terminal.tabId === 'string' &&
      matches(tabTitles.get(terminal.tabId)))
  );
}

/**
 * A terminal no tab shows has the id `pty:…` and carries its own name. Any
 * other keeps the name on its tab: without that one it may be the thread's.
 */
function assertTabTitles(
  rows: Record<string, unknown>[],
  tabTitles: Map<string, unknown>,
): void {
  if (
    rows.some(
      ({ tabId }) =>
        typeof tabId === 'string' &&
        !tabId.startsWith('pty:') &&
        tabTitles.get(tabId) === undefined,
    )
  )
    throw new Error('orca listed a terminal without the title of its tab');
}

/**
 * Executor hosting each run's agent in an Orca terminal of the run's
 * directory. Terminal handles do not survive an Orca restart, so none is kept
 * beyond the call that obtained it: a run's terminal is found again by its
 * title (see {@link TerminalNames}).
 */
export class OrcaExecutor implements BbExecutor {
  readonly id = 'orca';

  constructor(
    private readonly options: OrcaExecutorOptions,
    private readonly execOrca: OrcaExec = createOrcaExec(),
    private readonly logger: ConductorLogger = noopLogger,
    private readonly sleep: Sleep = defaultSleep,
    private readonly names: TerminalNames = ticketTerminals,
  ) {}

  capabilities(): ExecutorCapabilities {
    return { persistent: true };
  }

  async startRun(input: SpawnRunInputBase): Promise<SpawnedSession> {
    const title = this.names.title(input, this.options);
    const worktree =
      this.names.worktree?.(this.options, input) ?? input.workspacePath;
    await this.adopt(worktree);

    let launch: LaunchScript | undefined;
    let handle: string | undefined;
    try {
      // Orca's `terminal create` takes no env: the run's env travels inside the
      // 0600 launch script, never in argv; the terminal is typed `sh '<file>'`.
      launch = writeLaunchScript(this.commandFor(input));
      const created = await this.execOrca([
        'terminal',
        'create',
        '--worktree',
        `path:${worktree}`,
        '--title',
        title,
        '--command',
        launch.typedCommand,
      ]);
      const terminal = isRecord(created) ? created.terminal : undefined;
      handle =
        isRecord(terminal) && typeof terminal.handle === 'string'
          ? terminal.handle
          : undefined;
      if (!handle) {
        throw new Error('orca terminal create returned no terminal handle');
      }
      // A create `--title` is only a launch title the agent's OSC title replaces;
      // a rename is a manual name restarts keep (on the tab in desktop Orca, on
      // the terminal headless), so cleanupRun can still find it.
      await this.execOrca([
        'terminal',
        'rename',
        '--terminal',
        handle,
        '--title',
        title,
      ]);
      const readHandle = handle;
      await watchLaunch(launch, {
        ...(this.options.launch_watch ?? {}),
        readPane: () => this.readTail(readHandle),
      });
      return { sessionRef: this.names.key(input) };
    } catch (err) {
      if (launch) {
        rmSync(launch.dir, { recursive: true, force: true });
      }
      if (handle) {
        await this.closeTerminal(handle);
      }
      throw err;
    }
  }

  private async readTail(handle: string): Promise<string> {
    const read = await this.execOrca([
      'terminal',
      'read',
      '--terminal',
      handle,
    ]);
    const tail =
      isRecord(read) && isRecord(read.terminal)
        ? read.terminal.tail
        : undefined;
    return Array.isArray(tail) ? tail.join('\n') : '';
  }

  /** Best-effort unless `rethrow`: a live or unverifiable stop must not abort the caller. */
  private async closeTerminal(handle: string, rethrow = false): Promise<void> {
    try {
      await this.execOrca(['terminal', 'close', '--terminal', handle]);
    } catch (err) {
      if (rethrow) throw err;
      this.logger.warn(
        { terminal: handle, err: String(err) },
        'orca terminal close failed (best-effort, ignored)',
      );
    }
  }

  /**
   * No-op, as for herdr: the transcript is captured after this call, and
   * {@link cleanupRun} closing the terminal is what ends the agent.
   */
  async stopRun(_key: string): Promise<void> {}

  /** Orca returns 200 rows unless told otherwise; a cut-off run terminal would leak. */
  private listTerminals(): Promise<unknown> {
    return this.execOrca([
      'terminal',
      'list',
      '--include-visual-layouts',
      '--limit',
      '10000',
    ]);
  }

  async hasTerminal(thread: string): Promise<boolean> {
    await assertOrcaReachable(this.execOrca);
    const listed = await this.listTerminals();
    const { terminals, visualLayouts } = isRecord(listed) ? listed : {};
    const tabTitles = visualTabTitles(visualLayouts);
    const rows = requireRows(terminals, 'handle');
    if (
      rows.some((t) =>
        hasTitle(t, tabTitles, (title) => isThreadName(title, thread)),
      )
    )
      return true;
    assertTabTitles(rows, tabTitles);
    return false;
  }

  /** Close every terminal of this run; best-effort unless the names say {@link TerminalNames.throwOnFailure}. */
  async cleanupRun(key: string, runId: number): Promise<void> {
    let listed: unknown;
    try {
      // An Orca that is not running lists nothing, which says nothing about the agent.
      if (this.names.throwOnFailure) await assertOrcaReachable(this.execOrca);
      listed = await this.listTerminals();
    } catch (err) {
      if (this.names.throwOnFailure) throw err;
      this.logger.warn(
        { branch: key, runId, err: String(err) },
        'orca terminal list failed (best-effort, ignored)',
      );
      return;
    }
    const { terminals: list, visualLayouts } = isRecord(listed) ? listed : {};
    const tolerated = Array.isArray(list) ? list : [];
    const terminals = this.names.throwOnFailure
      ? requireRows(list, 'handle')
      : tolerated;
    const tabTitles = visualTabTitles(visualLayouts);
    let matched = false;
    for (const t of terminals) {
      if (
        isRecord(t) &&
        typeof t.handle === 'string' &&
        hasTitle(t, tabTitles, (title) =>
          this.names.matches(title, t, key, runId),
        )
      ) {
        matched = true;
        await this.closeTerminal(t.handle, this.names.throwOnFailure);
      }
    }
    // A missed match would otherwise leak a running agent without a trace.
    if (!matched) {
      if (this.names.throwOnFailure) assertTabTitles(terminals, tabTitles);
      this.logger.warn(
        { branch: key, runId },
        'no orca terminal found for this run; its agent may still be running',
      );
    }
  }

  /**
   * Open the ticket overview terminal of a freshly created worktree (the
   * conductor calls this only on create). The worktree may come from any
   * workspace: Orca adopts it first. Best-effort: a failure is logged, never
   * thrown, so it cannot wedge dispatch.
   */
  async openWorkspace(path: string, ctx: OpenWorkspaceContext): Promise<void> {
    // `??`, not `||`: an explicit `open: {}` must survive as the opt-out.
    const open = this.options.open ?? DEFAULT_OPEN_LAYOUT;
    if (open.command === undefined) {
      return;
    }
    const vars = {
      identifier: ctx.identifier,
      branch: ctx.branch,
      title: ctx.title,
      worktree_path: path,
    };
    try {
      await this.adopt(path);
      await this.execOrca([
        'terminal',
        'create',
        '--worktree',
        `path:${path}`,
        '--title',
        renderTemplate(open.title ?? '{identifier} · {title}', {
          ...vars,
          title: truncateOpenTabTitle(ctx.title),
        }),
        '--command',
        renderTemplate(open.command, vars),
      ]);
    } catch (err) {
      this.logger.warn(
        { branch: ctx.branch, worktree: path, err: String(err) },
        'orca overview terminal failed (best-effort, ignored)',
      );
    }
  }

  /**
   * Make Orca resolve `path` as a worktree: register the repo (so a worktree
   * made by any workspace, not only Orca's, becomes visible), then wait for
   * Orca's rescan to adopt it.
   */
  private async adopt(path: string): Promise<void> {
    await assertOrcaReachable(this.execOrca);
    if (this.options.root) {
      await registerRepo(this.execOrca, this.options.root);
    }
    await waitForAdoption(
      this.execOrca,
      path,
      this.options.adopt_timeout_ms ?? DEFAULT_ADOPT_TIMEOUT_MS,
      this.sleep,
    );
  }

  private commandFor(input: SpawnRunInputBase): string {
    const env = Object.entries(input.env ?? {}).map(([key, value]) => {
      if (!/^[A-Za-z_][A-Za-z0-9_]*$/.test(key)) {
        throw new Error(`invalid environment variable name for orca: ${key}`);
      }
      return `${key}=${shellQuote(value)}`;
    });
    const command = input.command ?? this.options.command ?? 'claude';
    return [...env, command].join(' ');
  }
}

export function orcaExecutor(
  options: OrcaExecutorOptions = {},
): ExecutorPlugin {
  const create =
    (names: TerminalNames) =>
    async (config: ConductorFileConfig, deps: ExecutorDeps) => {
      const root = await deriveCheckoutRoot(config.config_path, {
        ...(options.root !== undefined ? { override: options.root } : {}),
        ...(options.execGit ? { execGit: options.execGit } : {}),
      });
      return new OrcaExecutor(
        {
          ...options,
          command: options.command ?? 'claude',
          root,
        },
        createOrcaExec(),
        deps.logger,
        defaultSleep,
        names,
      );
    };
  return {
    kind: 'executor',
    id: 'orca',
    requiredModules: [],
    createExecutor: create(ticketTerminals),
    createThreadExecutor: create(threadTerminals),
  };
}

// The class is exported too, so the default export is what lets the config
// resolver pick the factory without an `export:` key.
export default orcaExecutor;
