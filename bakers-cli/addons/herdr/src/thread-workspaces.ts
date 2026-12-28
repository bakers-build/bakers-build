import type { SpawnThreadInput } from '@bakers-build/conductor/contract';
import { requireRows } from './list-rows.js';
import { parseFirstPane, parseRootPane } from './open-layout.js';
import { type HerdrExec, isRecord, parseJson } from './pane-layout.js';
import { AGENT_SHELL_ENV, envArgs } from './panes.js';
import type { RunTerminal, RunTerminals } from './run-terminals.js';
import { isThreadName, threadName } from './thread-name.js';
import { parseWorkspaceOpen } from './ticket-tabs.js';
import { ensureFocusSafeToRemove } from './worktrees.js';

/** The ids of the thread's workspaces; throws when herdr cannot tell. */
async function threadWorkspaceIds(
  execHerdr: HerdrExec,
  thread: string,
): Promise<string[]> {
  const listed = parseJson(
    await execHerdr(['workspace', 'list']),
    'workspace list',
  );
  const result = isRecord(listed) ? listed.result : undefined;
  return requireRows(
    isRecord(result) ? result.workspaces : undefined,
    'workspace_id',
  )
    .filter((ws) => isThreadName(ws.label, thread))
    .map((ws) => ws.workspace_id as string);
}

/** Whether herdr lists the thread's workspace; throws when it cannot tell. */
export async function hasThreadWorkspace(
  execHerdr: HerdrExec,
  thread: string,
): Promise<boolean> {
  return (await threadWorkspaceIds(execHerdr, thread)).length > 0;
}

/** A thread's terminal: a workspace of its own in the thread's directory (checkout, worktree or copy), so it has an entry in herdr's list. */
export class ThreadWorkspaces implements RunTerminals {
  constructor(
    private readonly root: string | undefined,
    private readonly execHerdr: HerdrExec,
  ) {}

  async open(input: SpawnThreadInput): Promise<RunTerminal> {
    const output = await this.execHerdr([
      'workspace',
      'create',
      '--cwd',
      input.workspacePath,
      '--label',
      threadName(input.thread),
      '--no-focus',
      ...envArgs(AGENT_SHELL_ENV),
    ]);
    const id = parseWorkspaceOpen(output);
    if (!id)
      throw new Error(
        `herdr workspace create did not yield a workspace: ${output.trim()}`,
      );
    const pane =
      parseRootPane(output, 'workspace create') ??
      parseFirstPane(await this.execHerdr(['pane', 'list', '--workspace', id]));
    if (!pane) {
      await this.close(id).catch(() => {});
      throw new Error(`herdr workspace ${id} has no pane`);
    }
    return {
      paneId: pane.paneId,
      panes: [],
      vars: {},
      sessionRef: input.thread.uuid,
      close: () => this.close(id).catch(() => {}),
    };
  }

  /** Throws when herdr cannot list or close: only then the runner tries again. */
  async cleanup(thread: string): Promise<void> {
    for (const id of await threadWorkspaceIds(this.execHerdr, thread))
      await this.close(id);
  }

  /** Moves a watching client to the checkout first; closes either way, since the thread has ended. */
  private async close(id: string): Promise<void> {
    await ensureFocusSafeToRemove(
      { execHerdr: this.execHerdr, ...(this.root ? { root: this.root } : {}) },
      id,
    ).catch(() => false);
    await this.execHerdr(['workspace', 'close', id]);
  }
}
