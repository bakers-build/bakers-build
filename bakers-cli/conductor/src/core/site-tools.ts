// The site's bakers tools, proxied on the `bakers` MCP server with the
// conductor's own credentials. Only the allowlist is served, under the plain
// name. Reads go to any project; writes stay in the run's own project, except
// a create in another project and updates of the tickets the run created there.
// A thread never changes the state of the ticket it is about. The thread tools
// stay in the run's own project, reads too, and only a thread gets their writes.
// The site cannot tell a thread from its owner, so what a thread may not do with
// them is refused here: it must not gain rights through another thread.

import type { ConductorLogger } from '@bakers-build/core';
import type { SiteToolClient } from '../plugins/remote.js';
import type { ToolBinding } from '../plugins/tools.js';

/** The site tools a run may call. */
export const SITE_TOOLS: readonly string[] = [
  'bakers_ticket_read',
  'bakers_comment_read',
  'bakers_ticket_search',
  'bakers_ticket_create',
  'bakers_ticket_update',
  'bakers_ticket_classify',
  'bakers_ticket_transition',
  'bakers_run_cancel',
  'bakers_comment_create',
  'bakers_metric_write',
  'bakers_ticket_list',
  'bakers_run_list',
  'bakers_label_list',
  'bakers_project_read',
  'bakers_user_read',
  'bakers_user_search',
  'bakers_team_members',
  'bakers_conductor_list',
  'bakers_conductor_update',
  'bakers_thread_list',
  'bakers_thread_read',
  'bakers_thread_create',
  'bakers_thread_start',
  'bakers_thread_end',
  'bakers_thread_resume',
  'bakers_thread_update',
  'bakers_thread_delete',
];

/** What only a thread may call. */
const THREAD_WRITES = SITE_TOOLS.filter(
  (name) =>
    name.startsWith('bakers_thread_') &&
    !['bakers_thread_list', 'bakers_thread_read'].includes(name),
);

/** The site tools that change a ticket or a thread; a successful call signals `bakers ui`. */
export const SITE_WRITE_TOOLS: readonly string[] = [
  ...THREAD_WRITES,
  'bakers_ticket_create',
  'bakers_ticket_update',
  'bakers_ticket_classify',
  'bakers_ticket_transition',
  'bakers_run_cancel',
  'bakers_comment_create',
];

const WIRE = 'tool_api__';

export interface SiteTool {
  name: string;
  description?: string;
  inputSchema: Record<string, unknown>;
}

export interface SiteToolProxy {
  /** The allowlisted site tools this run may call; none while the site is unreachable. */
  list(binding: ToolBinding): Promise<SiteTool[]>;
  /** Forwards an allowed call; throws a refusal or the site's error text. */
  call(
    name: string,
    args: Record<string, unknown>,
    binding: ToolBinding,
  ): Promise<{ content: unknown[] }>;
}

export function siteToolProxy(
  client: SiteToolClient,
  logger?: ConductorLogger,
): SiteToolProxy {
  return {
    async list(binding) {
      try {
        return (await client.list()).flatMap((t) => {
          const name = t.name.slice(WIRE.length);
          if (
            !t.name.startsWith(WIRE) ||
            !SITE_TOOLS.includes(name) ||
            withheld(name, binding)
          )
            return [];
          return [
            {
              name,
              ...(t.description === undefined
                ? {}
                : { description: t.description }),
              inputSchema: t.inputSchema,
            },
          ];
        });
      } catch (err) {
        // The client forgets a failed listing, so the next tools/list retries.
        logger?.warn(
          { err },
          'site tools unreachable; serving addon tools only',
        );
        return [];
      }
    },
    async call(name, args, binding) {
      const added =
        name === 'bakers_ticket_update'
          ? args.links_add
          : name === 'bakers_ticket_transition'
            ? args.links
            : undefined;
      if (
        Array.isArray(added) &&
        added.some((l) =>
          ENTRY_LINK.test(String((l as { uri?: unknown })?.uri)),
        )
      )
        throw new Error(
          `${name}: an entry point (…/ticket/<id>/link/<key>) reaches a ticket only through link(<key>, {…}, save: true); call that instead`,
        );
      const { ticket } = binding;
      const reason = withheld(name, binding);
      if (reason) throw new Error(`${name}: ${reason}`);
      if (name === ANY_PROJECT && args.active != null)
        throw new Error(
          `${name}: a run may not disable or enable a runner; leave that to the person`,
        );
      const project = binding.project?.id ?? ticket?.projectId;
      const workspace = binding.project?.workspaceId ?? ticket?.workspaceId;
      if (!project)
        throw new Error(
          `${name}: this run's ticket has no project, so it may call no site tool`,
        );
      const owners = ownersOf(binding, project);
      const ownerOf = async (kind: 'ticket' | 'project', ref: string) => {
        const key = `${kind}:${ref}`;
        let owner = owners.get(key);
        if (owner === undefined) {
          const read = await client.call(`${WIRE}bakers_${kind}_read`, {
            [kind]: ref,
          });
          const out = resultJson(read);
          owner = String(kind === 'ticket' ? out.project : out.uuid);
          owners.set(key, owner);
        }
        return owner;
      };

      // The site reads an empty project or workspace as no filter, so empty counts as missing.
      const blank = (v: unknown) => v === undefined || v === null || v === '';
      const scoped = { ...args };
      // Machine-wide cancellation can reach projects outside this run's scope.
      if (
        name === 'bakers_run_cancel' &&
        (blank(scoped.ticket) || !blank(scoped.machine_id))
      )
        throw new Error(
          'In a run, cancel by ticket only; machine_id is not allowed.',
        );
      if (FILLS_PROJECT.includes(name) && blank(scoped.project))
        scoped.project = project;
      if (name === 'bakers_label_list' && workspace && blank(scoped.workspace))
        scoped.workspace = workspace;

      // A create may target another project; its parent and blockers come from there.
      // An update may reach a ticket this run created there.
      let home = project;
      if (name === 'bakers_ticket_create' && !blank(scoped.project))
        home = await ownerOf('project', String(scoped.project));
      if (name === 'bakers_ticket_update')
        home = owners.get(`created:${String(scoped.ticket)}`) ?? project;

      const about = binding.project?.ticket;
      // An empty parent is an answer: a ticket without one.
      if (name === 'bakers_ticket_create' && about?.epic && home === project)
        scoped.parent ??= about.uuid;

      const refs: Array<['ticket' | 'project', string, unknown]> = [
        ['ticket', 'ticket', scoped.ticket],
        ['ticket', 'parent', scoped.parent],
        // blocked_by_remove only drops links on this run's own ticket.
        ...['referenced_tickets_add', 'blocked_by_add', 'blocked_by'].flatMap(
          (arg) =>
            [scoped[arg] ?? []]
              .flat()
              .map((r): ['ticket', string, unknown] => ['ticket', arg, r]),
        ),
        ['project', 'project', scoped.project],
      ];
      for (const [kind, arg, value] of refs) {
        if (value === undefined || value === null) continue;
        if (value === '') {
          // the site reads an empty ticket ref as none
          if (kind === 'ticket') continue;
          throw new Error(
            `${name}: an empty ${arg} would mean every project; this run may only touch project ${project}`,
          );
        }
        // the site decides who may read what
        if (READS.includes(name)) continue;
        const owner = await ownerOf(kind, String(value));
        if (owner !== home)
          throw new Error(
            `${name}: ${arg} ${String(value)} belongs to project ${owner}, this run may only touch project ${home}`,
          );
      }

      if (
        name === 'bakers_ticket_transition' &&
        about &&
        !blank(scoped.state)
      ) {
        // Only the site knows every spelling that names a ticket.
        const read = await client.call(`${WIRE}bakers_ticket_read`, {
          ticket: scoped.ticket,
        });
        if (resultJson(read).id === about.uuid)
          throw new Error(
            `${name}: a thread may not change the state of the ticket it is about; leave that to the person`,
          );
      }

      if (name === 'bakers_thread_create')
        await assertPlainThread(client, scoped, project);
      else if (THREAD_WRITES.includes(name))
        await assertThreadChange(client, name, scoped, binding, project);

      const result = await client.call(`${WIRE}${name}`, scoped);
      if (
        name === 'bakers_thread_read' &&
        resultJson(result).project !== project
      )
        throw new Error(`${name}: the thread belongs to another project`);
      if (name === 'bakers_ticket_create' && home !== project) {
        // shortcut: kept in memory, so a conductor restart forgets it; persist it if runs need that.
        const out = resultJson(result);
        for (const ref of [out.id, out.identifier])
          if (ref) owners.set(`created:${String(ref)}`, home);
      }
      return { content: result.content };
    },
  };
}

/** A ticket's entry point, as the server's `LinkKind::fromUri` classifies it `entry`. */
const ENTRY_LINK = /\/ticket\/[^/?#]+\/link\/[a-z]/i;

/** The one write that names a runner and no project. */
const ANY_PROJECT = 'bakers_conductor_update';

/** Reads and lookups that may name any project or workspace. */
const READS = [
  'bakers_ticket_read',
  'bakers_comment_read',
  'bakers_ticket_search',
  'bakers_ticket_list',
  'bakers_project_read',
  'bakers_label_list',
  'bakers_conductor_list',
];

/** Tools whose missing `project` means the run's project. */
const FILLS_PROJECT = [
  'bakers_ticket_search',
  'bakers_ticket_list',
  'bakers_ticket_create',
  'bakers_thread_list',
];

/** The calls after which an agent opens. */
const OPENS_THREAD = [
  'bakers_thread_create',
  'bakers_thread_start',
  'bakers_thread_resume',
];

/** Why this run does not get the tool at all; undefined: it does. */
function withheld(name: string, { project }: ToolBinding): string | undefined {
  if (project && name === ANY_PROJECT)
    return 'a runner belongs to no project, so a thread may not change it';
  if (!THREAD_WRITES.includes(name)) return undefined;
  if (!project?.thread) return 'only a thread may change threads';
  // Its new thread would run on the host, outside its sandbox.
  return project.thread.isolated && OPENS_THREAD.includes(name)
    ? 'a thread in a runtime that isolates may not open another one; leave that to the person'
    : undefined;
}

/** What is refused in every thread that a thread opens. */
function assertNoLabels(name: string, { labels }: Record<string, unknown>) {
  if (labels != null && !(Array.isArray(labels) && labels.length === 0))
    throw new Error(
      `${name}: a thread may not give another one a label; leave that to the person`,
    );
}

/** Refuses a new thread of another project's runner, or with more rights than reading. */
async function assertPlainThread(
  client: SiteToolClient,
  args: Record<string, unknown>,
  project: string,
): Promise<void> {
  const name = 'bakers_thread_create';
  assertNoLabels(name, args);
  if (args.worktree != null && args.worktree !== false)
    throw new Error(
      `${name}: a thread may not give another one a worktree; leave that to the person`,
    );
  // shortcut: looks at the project's first 100 runners; read further pages once a project has more.
  const { conductors } = resultJson(
    await client.call(`${WIRE}bakers_conductor_list`, { project, limit: 100 }),
  ) as { conductors?: { uuid: string }[] };
  const runner = String(args.conductor).toLowerCase();
  if (!conductors?.some((c) => c.uuid === runner))
    throw new Error(`${name}: this is no enabled runner of project ${project}`);
}

/** Refuses a change of another project's thread, one that adds rights, and one that cuts off itself. */
async function assertThreadChange(
  client: SiteToolClient,
  name: string,
  args: Record<string, unknown>,
  binding: ToolBinding,
  project: string,
): Promise<void> {
  // Only the site knows every spelling of the UUID, and labels may have changed.
  const thread = resultJson(
    await client.call(`${WIRE}bakers_thread_read`, { thread: args.thread }),
  ) as {
    uuid?: string;
    project?: string;
    labels?: unknown[];
    branch?: string | null;
  };
  if (thread.project !== project)
    throw new Error(`${name}: the thread belongs to another project`);
  const setsContext = name === 'bakers_thread_update' && args.context != null;
  if (
    thread.uuid === binding.project?.thread?.uuid &&
    (setsContext ||
      ['bakers_thread_end', 'bakers_thread_delete'].includes(name))
  )
    throw new Error(
      `${name}: a thread may not end or delete itself or change its own context; leave that to the person`,
    );
  assertNoLabels(name, args);
  // The agent is told to read its thread's ticket first, so a ticket briefs it like context.
  const briefs =
    setsContext || (name === 'bakers_thread_update' && args.ticket != null);
  if (!briefs && !OPENS_THREAD.includes(name)) return;
  const extra = thread.branch
    ? 'a worktree'
    : thread.labels?.length
      ? 'a label'
      : undefined;
  if (extra)
    throw new Error(
      `${name}: the thread has ${extra}, so only the person may start or resume it or change its ticket or context`,
    );
}

/** Per run token: resolved ticket and project refs (the run's own ticket is known),
 * and `created:<ref>` → project of the tickets this run created in another project. */
const resolved = new WeakMap<ToolBinding, Map<string, string>>();

function ownersOf(binding: ToolBinding, project: string): Map<string, string> {
  let owners = resolved.get(binding);
  if (!owners) {
    owners = new Map([[`project:${project}`, project]]);
    const { ticket } = binding;
    if (ticket?.uuid) owners.set(`ticket:${ticket.uuid}`, project);
    if (ticket?.identifier) owners.set(`ticket:${ticket.identifier}`, project);
    resolved.set(binding, owners);
  }
  return owners;
}

/** A site tool's JSON result: structured content, else its first text part. */
function resultJson(result: {
  content: unknown[];
  structuredContent?: unknown;
}): Record<string, unknown> {
  if (result.structuredContent && typeof result.structuredContent === 'object')
    return result.structuredContent as Record<string, unknown>;
  const first = result.content[0] as { text?: string } | undefined;
  return JSON.parse(first?.text ?? '{}') as Record<string, unknown>;
}
