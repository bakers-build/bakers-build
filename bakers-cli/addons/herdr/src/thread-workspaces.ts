import type { SpawnThreadInput } from '@bakers-build/conductor/contract';
import { requireRows } from './list-rows.js';
import { parseRootPane } from './open-layout.js';
import { type HerdrExec, isRecord, parseJson } from './pane-layout.js';
import { AGENT_SHELL_ENV, envArgs } from './panes.js';
import type { RunTerminal, RunTerminals } from './run-terminals.js';
import { isAnyThreadName, isThreadName, threadName } from './thread-name.js';
import {
  openBranchWorkspace,
  parseTabCreate,
  parseWorkspaceOpen,
} from './ticket-tabs.js';
import { parseWorkspaceList } from './workspace-list.js';
import {
  ensureFocusSafeToRemove,
  listWorktrees,
  normPath,
} from './worktrees.js';

/** Every row of herdr's workspace or tab list; throws when herdr cannot tell. */
async function rowsOf(
  execHerdr: HerdrExec,
  noun: 'workspace' | 'tab',
  ...fields: string[]
): Promise<Record<string, unknown>[]> {
  const listed = parseJson(await execHerdr([noun, 'list']), `${noun} list`);
  const result = isRecord(listed) ? listed.result : undefined;
  return requireRows(
    isRecord(result) ? result[`${noun}s`] : undefined,
    `${noun}_id`,
    ...fields,
  );
}

/** The ids of the thread's own workspaces, and every tab with its workspace. */
async function threadTerminals(execHerdr: HerdrExec, thread: string) {
  const workspaces = (await rowsOf(execHerdr, 'workspace'))
    .filter((ws) => isThreadName(ws.label, thread))
    .map((ws) => ws.workspace_id as string);
  const allTabs = (await rowsOf(execHerdr, 'tab', 'workspace_id', 'label')).map(
    (tab) => ({
      id: tab.tab_id as string,
      workspaceId: tab.workspace_id as string,
      label: tab.label,
    }),
  );
  const tabs = allTabs.filter(
    (tab) =>
      isThreadName(tab.label, thread) && !workspaces.includes(tab.workspaceId),
  );
  return { workspaces, tabs, allTabs };
}

/** Whether herdr lists the thread's workspace or tab; throws when it cannot tell. */
export async function hasThreadTerminal(
  execHerdr: HerdrExec,
  thread: string,
): Promise<boolean> {
  const { workspaces, tabs } = await threadTerminals(execHerdr, thread);
  return workspaces.length + tabs.length > 0;
}

/**
 * A thread's terminal, in the place its work belongs: a tab of the checkout's or
 * its ticket's workspace, or with its own worktree an entry below the checkout.
 */
export class ThreadWorkspaces implements RunTerminals {
  private last: Promise<unknown> = Promise.resolve();

  constructor(
    private readonly root: string,
    private readonly execHerdr: HerdrExec,
  ) {}

  /** One at a time: opening and ending act on herdr's lists, which another thread would change. */
  private serial<T>(fn: () => Promise<T>): Promise<T> {
    const result = this.last.then(fn);
    this.last = result.catch(() => {});
    return result;
  }

  open(input: SpawnThreadInput): Promise<RunTerminal> {
    return this.serial(() => this.openTerminal(input));
  }

  /** Throws when herdr cannot list or close: only then the runner tries again. */
  cleanup(thread: string): Promise<void> {
    return this.serial(() => this.closeTerminal(thread));
  }

  private async openTerminal(input: SpawnThreadInput): Promise<RunTerminal> {
    const { thread, worktree } = input;
    const workspaceId = worktree?.own
      ? undefined
      : worktree
        ? await openBranchWorkspace(
            this.execHerdr,
            this.root,
            worktree.branch,
            worktree.path,
          )
        : await this.checkoutWorkspace();
    const paneId = workspaceId
      ? await this.openTab(workspaceId, input)
      : await this.openEntry(input);
    return {
      paneId,
      panes: [],
      vars: {},
      sessionRef: thread.uuid,
      close: () => this.cleanup(thread.uuid).catch(() => {}),
    };
  }

  /** The thread's tab in a workspace; its pane is the agent's, so it carries the marker. */
  private async openTab(
    workspaceId: string,
    { thread, workspacePath }: SpawnThreadInput,
  ): Promise<string> {
    const { paneId } = parseTabCreate(
      await this.execHerdr([
        'tab',
        'create',
        '--workspace',
        workspaceId,
        '--cwd',
        workspacePath,
        '--label',
        threadName(thread),
        '--no-focus',
        ...envArgs(AGENT_SHELL_ENV),
      ]),
    );
    return paneId;
  }

  /** The thread's own worktree as an entry of the repository; herdr opens a missing parent. */
  private async openEntry(input: SpawnThreadInput): Promise<string> {
    const opened = await this.execHerdr([
      'worktree',
      'open',
      '--cwd',
      this.root,
      '--path',
      input.workspacePath,
      '--label',
      threadName(input.thread),
      '--no-focus',
      '--json',
    ]);
    const workspaceId = parseWorkspaceOpen(opened);
    if (!workspaceId)
      throw new Error(
        `herdr worktree open did not yield a workspace: ${opened.trim()}`,
      );
    const paneId = await this.openTab(workspaceId, input);
    // `worktree open` takes no `--env`, so its first tab is no place for the agent.
    const blank = parseRootPane(opened, 'worktree open')?.tabId;
    if (blank) await this.execHerdr(['tab', 'close', blank]).catch(() => {});
    return paneId;
  }

  /** The main checkout's workspace, opened when there is none; never one that an earlier version opened for a thread. */
  private async checkoutWorkspace(): Promise<string> {
    const root = normPath(this.root);
    const workspaces = parseWorkspaceList(
      await this.execHerdr(['workspace', 'list']),
    ).filter((ws) => !isAnyThreadName(ws.label));
    const listed = (await listWorktrees(this.execHerdr, this.root)).find(
      (tree) => normPath(tree.path) === root,
    )?.open_workspace_id;
    // `worktree list` names only the first workspace of the checkout.
    const open =
      workspaces.find((ws) => ws.workspaceId === listed) ??
      workspaces.find(
        (ws) => ws.checkoutPath !== null && normPath(ws.checkoutPath) === root,
      );
    if (open) return open.workspaceId;
    const created = await this.execHerdr([
      'workspace',
      'create',
      '--cwd',
      this.root,
      '--no-focus',
    ]);
    const id = parseWorkspaceOpen(created);
    if (!id)
      throw new Error(
        `herdr workspace create did not yield a workspace: ${created.trim()}`,
      );
    return id;
  }

  private async closeTerminal(thread: string): Promise<void> {
    const { workspaces, tabs, allTabs } = await threadTerminals(
      this.execHerdr,
      thread,
    );
    for (const id of workspaces) await this.closeWorkspace(id);
    for (const { id, workspaceId } of tabs) {
      // herdr closes a workspace with its last tab.
      if (allTabs.every((t) => t.id === id || t.workspaceId !== workspaceId))
        await this.openPlainTab(workspaceId);
      await this.execHerdr(['tab', 'close', id]);
    }
  }

  private async openPlainTab(workspaceId: string): Promise<void> {
    const checkoutPath = parseWorkspaceList(
      await this.execHerdr(['workspace', 'list']),
    ).find((ws) => ws.workspaceId === workspaceId)?.checkoutPath;
    await this.execHerdr([
      'tab',
      'create',
      '--workspace',
      workspaceId,
      '--cwd',
      checkoutPath ?? this.root,
      '--no-focus',
    ]);
  }

  /** Moves a watching client to the checkout first; closes either way, since the thread has ended. */
  private async closeWorkspace(id: string): Promise<void> {
    await ensureFocusSafeToRemove(
      { execHerdr: this.execHerdr, root: this.root },
      id,
    ).catch(() => false);
    await this.execHerdr(['workspace', 'close', id]);
  }
}
