// Project links (`hooks.links`): a command on the host prints a URL for this
// worktree, such as a one-time login. The caller picks the key and the args,
// never the command; args reach it as env variables, never as shell text.

import type { TestAccount } from '@bakers-build/core';
import { type MessageInput, validateArgs } from '@bakers-build/message';
import type { LinkDefinition } from '../types.js';
import { type CommandRunner, commandRunner } from './commands.js';
import type { HookListener } from './executor.js';
import type { ExposePort, UnexposePort } from './expose.js';
import type { DiscoveredInbox } from './message.js';
import type { DiscoveredTools, ToolRequest } from './tools.js';

export const LINK_TIMEOUT_MS = 25_000;

/** Basic auth a shared URL needs; only the links inbox passes it on, never the agents' tool. */
export interface LinkAccess {
  user: string;
  password: string;
}

export interface ResolveLinkContext {
  url: string;
  worktreePath: string;
  /** The machine allows tunnels (`tunnel: true` in machine.config.js), read for this request. */
  tunnel: boolean;
  /** The request's signal; a listener that starts a tunnel stops with it. */
  signal: AbortSignal;
  /** The worktree's placed run under the `ports` key, as the ports tools get it. */
  run?: NonNullable<ToolRequest['run']>;
  exposePort?: ExposePort;
  unexposePort?: UnexposePort;
}

type SharedLink = { url: string; shared: true; access?: LinkAccess };

/** Rewrites a local URL to a shared one (a tunnel); undefined keeps it local. */
export type ResolveLink = (
  ctx: ResolveLinkContext,
) => Promise<SharedLink | undefined>;

/** The listeners combined; it reads the machine policy itself and adds the placed run and expose hooks. */
export type LinkResolver = (
  ctx: Pick<ResolveLinkContext, 'url' | 'worktreePath' | 'signal'>,
) => Promise<SharedLink | undefined>;

/** What `resolveLinkWith` adds to every request beside the machine policy. */
export interface LinkResolverContext {
  /** The placed run for a worktree. */
  run?: (
    worktreePath: string,
    signal: AbortSignal,
  ) => NonNullable<ToolRequest['run']>;
  exposePort?: ExposePort;
  unexposePort?: UnexposePort;
}

export interface LinkContext {
  worktreePath: string;
  signal: AbortSignal;
  resolve: LinkResolver;
  /** Runs the link command as `link.<key>`; default: on the host. */
  runner?: CommandRunner;
  accounts?: Record<string, TestAccount> | undefined;
}

/** The link's args as a message input: enum values with their labels (a `test_account` arg takes the accounts), else free text. */
export function linkInput(
  def: LinkDefinition,
  accounts?: Record<string, TestAccount>,
): MessageInput {
  const args = Object.entries(def.args ?? {});
  return {
    type: 'object',
    required: args.filter(([, arg]) => !arg.optional).map(([name]) => name),
    properties: Object.fromEntries(
      args.map(([name, arg]) => [
        name,
        {
          type: 'string',
          ...(arg.description ? { description: arg.description } : {}),
          // No accounts is an empty enum, never free text.
          ...(arg.test_account
            ? {
                enum: Object.keys(accounts ?? {}),
                enumLabels: accountLabels(accounts ?? {}),
              }
            : arg.enum
              ? { enum: Object.keys(arg.enum), enumLabels: arg.enum }
              : { maxLength: 2048 }),
          ...(arg.pattern ? { pattern: arg.pattern } : {}),
        },
      ]),
    ),
  };
}

const accountLabels = (accounts: Record<string, TestAccount>) =>
  Object.fromEntries(Object.entries(accounts).map(([n, a]) => [n, a.label]));

/** The addons' `resolve_link` listeners in addon order: the first result wins, a failing one is logged and skipped. `tunnel` is read once per request; a failing read counts as false. */
export function resolveLinkWith(
  listeners: readonly HookListener[],
  tunnel: () => Promise<boolean>,
  warn: (message: string) => void = console.warn,
  extra: LinkResolverContext = {},
): LinkResolver {
  return async (request) => {
    const { run, ...hooks } = extra;
    const ctx = {
      ...request,
      ...hooks,
      ...(run ? { run: run(request.worktreePath, request.signal) } : {}),
      tunnel: await tunnel().catch(() => false),
    };
    for (const listener of listeners) {
      try {
        const shared = await listener.resolve_link?.(ctx);
        if (shared) return shared;
      } catch (err) {
        warn(
          `resolve_link listener ${listener.id ?? '(unnamed)'} failed: ${redacted(err instanceof Error ? err.message : String(err))}`,
        );
      }
    }
    return undefined;
  };
}

/** Output for an error: every http(s) URL cut to its origin, as a URL can carry a token. */
function redacted(output: string): string {
  return output.replace(/https?:\/\/[^\s"'<>]+/gi, (found) => {
    try {
      return `${new URL(found).origin}/…`;
    } catch {
      return 'URL…';
    }
  });
}

function lastUrl(output: string): string | undefined {
  for (const line of output.split('\n').reverse()) {
    try {
      const { protocol } = new URL(line.trim());
      // The line as printed: normalizing could alter a token in the URL.
      if (protocol === 'http:' || protocol === 'https:') return line.trim();
    } catch {
      // Not a URL line.
    }
  }
  return undefined;
}

/** Validates the args, runs the link's command and returns its URL, shared when `resolve` rewrites it. */
export async function runLink(
  def: LinkDefinition,
  key: string,
  args: Record<string, unknown>,
  ctx: LinkContext,
): Promise<{ url: string; shared: boolean; access?: LinkAccess }> {
  const valid = validateArgs(linkInput(def, ctx.accounts), args);
  if (!valid.ok)
    throw new Error(
      `link ${key}: invalid arguments: ${valid.errors.join('; ')}`,
    );
  // Every declared arg is set, so an absent one cannot inherit a stale value.
  // Values travel as env, forwarded into a runtime by name: never shell text.
  const env = Object.fromEntries(
    Object.keys(def.args ?? {}).map((name) => [
      `BAKERS_LINK_${name.toUpperCase()}`,
      String(args[name] ?? ''),
    ]),
  );
  const { exitCode, output } = await (ctx.runner ?? commandRunner()).run(
    `link.${key}`,
    ctx.worktreePath,
    def.command,
    { env, signal: ctx.signal, timeoutMs: LINK_TIMEOUT_MS },
  );
  if (exitCode !== 0)
    throw new Error(`link ${key}: exit ${exitCode}\n${redacted(output)}`);
  // shortcut: stdout and stderr arrive interleaved, so a URL on stderr counts too; split them if a command prints one there.
  const url = lastUrl(output);
  if (!url)
    throw new Error(`link ${key}: no URL in the output\n${redacted(output)}`);
  return (
    (await ctx.resolve({
      url,
      worktreePath: ctx.worktreePath,
      signal: ctx.signal,
    })) ?? {
      url,
      shared: false,
    }
  );
}

/** The ticket's entry point for people: `<ticketUrl>/link/<key>?…`, the set args in declared order. Built from key and args alone, so it never holds what the command printed. */
export function entryPoint(
  ticketUrl: string,
  key: string,
  def: LinkDefinition,
  args: Record<string, unknown>,
): string {
  const query = new URLSearchParams(
    Object.keys(def.args ?? {})
      .filter((name) => args[name] !== undefined && args[name] !== '')
      .map((name) => [name, String(args[name])]),
  ).toString();
  return `${ticketUrl.replace(/\/+$/, '')}/link/${encodeURIComponent(key)}${query ? `?${query}` : ''}`;
}

/** The core `link(key, args?)` tool, offered only when the project has links. */
export function linkTools(
  links: Record<string, LinkDefinition>,
  accounts?: Record<string, TestAccount>,
): DiscoveredTools[] {
  const keys = Object.keys(links);
  if (keys.length === 0) return [];
  const listed = Object.entries(links)
    .map(([key, def]) => {
      const args = Object.entries(def.args ?? {}).map(
        ([name, arg]) =>
          `${name}${arg.optional ? '?' : ''}${
            arg.enum || (arg.test_account && accounts)
              ? ` (${Object.entries(
                  arg.test_account && accounts
                    ? accountLabels(accounts)
                    : (arg.enum ?? {}),
                )
                  .map(([value, label]) => `${value} (${label})`)
                  .join(', ')})`
              : arg.pattern
                ? ` (text matching ${arg.pattern})`
                : ' (text)'
          }${arg.description ? `: ${arg.description}` : ''}`,
      );
      return `\n- ${key}: ${def.description}${def.secret ? ' [secret]' : ''}${
        args.length ? `; args: ${args.join('; ')}` : ''
      }`;
    })
    .join('');
  const accountList = Object.entries(accounts ?? {})
    .map(
      ([name, a]) =>
        `\n- ${name} (${a.label}) via ${a.authenticate}${a.expect ? `, expect ${a.expect}` : ''}${a.state ? `, state ${a.state}` : ''}`,
    )
    .join('');
  return [
    {
      name: 'conductor',
      version: '1',
      tools: {
        contract: 1,
        tools: {
          link: {
            description: `Get the ticket's entry point for people (comments, outtakes, questions and testing instructions) to one of the project's configured links (${keys.join(', ')}): it opens the link for whoever follows it, running its command then, so this call runs nothing and the result is safe to share; without a ticket URL it says no entry point exists. With save: true it also stores the entry point under the ticket's Test links (for a testing instruction's logins and preview); leave save off for your own checks. A [secret] link mints its secret only when a person opens the entry point.${listed}${accountList ? `\nTest accounts (test_as):${accountList}` : ''}`,
            input: {
              type: 'object',
              required: ['key'],
              properties: {
                key: { type: 'string', enum: keys },
                args: { type: 'object' },
                save: { type: 'boolean' },
              },
            },
          },
        },
        handlers: async () => ({
          link: async (req) => {
            const key = String(req.args.key);
            const args =
              (req.args.args as Record<string, unknown> | undefined) ?? {};
            // The registry checked key against its enum; the command never runs here, the entry route runs it.
            const def = links[key] as LinkDefinition;
            const valid = validateArgs(linkInput(def, accounts), args);
            if (!valid.ok)
              throw new Error(
                `link ${key}: invalid arguments: ${valid.errors.join('; ')}`,
              );
            const ticketUrl =
              req.ticket?.url ??
              (await req.currentTicket?.().catch(() => undefined))?.url;
            if (!ticketUrl)
              return {
                text: 'Entry point: none — this call knows no ticket URL; do not build one by hand.',
              };
            const uri = entryPoint(ticketUrl, key, def, args);
            if (req.args.save === true) {
              const account = Object.entries(def.args ?? {}).find(
                ([, a]) => a.test_account,
              )?.[0];
              const label = account && accounts?.[String(args[account])]?.label;
              const title = label
                ? `Log in as ${label}`
                : `${key.charAt(0).toUpperCase()}${key.slice(1)}`;
              try {
                if (!req.addTicketLinks)
                  throw new Error('no ticket write here');
                await req.addTicketLinks([{ uri, title }]);
              } catch (err) {
                req.logger.warn(
                  {
                    err: redacted(
                      err instanceof Error ? err.message : String(err),
                    ),
                  },
                  `link ${key}: storing the entry point failed`,
                );
              }
            }
            return {
              text: `Entry point (for people: comments, outtakes, questions and testing instructions): ${uri}`,
            };
          },
        }),
      },
    },
  ];
}

const mdEscaped = (text: string) => text.replace(/[\\[\]]/g, (c) => `\\${c}`);

/** The `test_as` ticket message: a login link for one configured test account. */
export function testAccountsInbox(
  accounts: Record<string, TestAccount>,
  links: Record<string, LinkDefinition>,
  version: string,
  resolve: LinkResolver,
  runner?: CommandRunner,
): DiscoveredInbox {
  const input: MessageInput = {
    type: 'object',
    required: ['account'],
    properties: {
      account: {
        type: 'string',
        enum: Object.keys(accounts),
        enumLabels: accountLabels(accounts),
      },
    },
  };
  return {
    name: 'test_accounts',
    version,
    inbox: {
      contract: 2,
      label: 'Test as',
      messages: { test_as: { label: 'Test as', access: 'update', input } },
      handlers: async () => ({
        test_as: async (req) => {
          const payload =
            (req.payload as Record<string, unknown> | undefined) ?? {};
          const valid = validateArgs(input, payload);
          if (!valid.ok)
            throw new Error(
              `test_as: invalid arguments: ${valid.errors.join('; ')}`,
            );
          const account = String(payload.account);
          const { label, authenticate } = accounts[account] as TestAccount;
          const def = links[authenticate] as LinkDefinition;
          // Load-time checks guarantee exactly one test_account arg.
          const arg = Object.entries(def.args ?? {}).find(
            ([, a]) => a.test_account,
          )?.[0] as string;
          const { url, shared } = await runLink(
            def,
            authenticate,
            { [arg]: account },
            {
              worktreePath: req.worktreePath,
              signal: req.signal,
              resolve,
              accounts,
              ...(runner ? { runner } : {}),
            },
          );
          return {
            markdown: `Test here as ${mdEscaped(label)} (\`${account}\`) with this login link: [${mdEscaped(def.description)}](<${url.replace(/[<>]/g, encodeURIComponent)}>)${shared ? '' : '\n\n_local only — no tunnel runs_'}`,
          };
        },
      }),
    },
  };
}

/** The links as ticket messages, one per key; the registration never carries `command`. */
export function linksInbox(
  links: Record<string, LinkDefinition>,
  version: string,
  resolve: LinkResolver,
  runner?: CommandRunner,
  accounts?: Record<string, TestAccount>,
): DiscoveredInbox {
  return {
    name: 'links',
    version,
    inbox: {
      contract: 2,
      label: 'Links',
      messages: Object.fromEntries(
        Object.entries(links).map(([key, def]) => [
          key,
          {
            label: def.description,
            access: 'update',
            input: linkInput(def, accounts),
          },
        ]),
      ),
      handlers: async () =>
        Object.fromEntries(
          Object.entries(links).map(([key, def]) => [
            key,
            async (req) => {
              const { url, shared, access } = await runLink(
                def,
                key,
                (req.payload as Record<string, unknown> | undefined) ?? {},
                {
                  worktreePath: req.worktreePath,
                  signal: req.signal,
                  resolve,
                  accounts,
                  ...(runner ? { runner } : {}),
                },
              );
              return {
                markdown: `[${def.description.replace(/[\\[\]]/g, (c) => `\\${c}`)}](<${url.replace(/[<>]/g, encodeURIComponent)}>)${shared ? '' : '\n\n_local only — no tunnel runs_'}`,
                ...(access ? { access } : {}),
              };
            },
          ]),
        ),
    },
  };
}
