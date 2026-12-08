// Project links (`hooks.links`): a command on the host prints a URL for this
// worktree, such as a one-time login. The caller picks the key and the args,
// never the command; args reach it as env variables, never as shell text.

import { type MessageInput, validateArgs } from '@bakers-build/message';
import type { LinkDefinition } from '../types.js';
import type { HookListener } from './executor.js';
import type { DiscoveredInbox } from './message.js';
import {
  type DiscoveredTools,
  envFor,
  type ProvisionOptions,
  shell,
} from './tools.js';

export const LINK_TIMEOUT_MS = 25_000;

/** Rewrites a local URL to a shared one (a tunnel); undefined keeps it local. */
export type ResolveLink = (ctx: {
  url: string;
  worktreePath: string;
}) => Promise<{ url: string; shared: true } | undefined>;

export interface LinkContext {
  worktreePath: string;
  signal: AbortSignal;
  resolve: ResolveLink;
  isolates?: ProvisionOptions['isolates'];
  hostCommand?: ProvisionOptions['hostCommand'];
}

/** The link's args as a message input: enum values with their labels, else free text. */
export function linkInput(def: LinkDefinition): MessageInput {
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
          ...(arg.enum
            ? { enum: Object.keys(arg.enum), enumLabels: arg.enum }
            : { maxLength: 2048 }),
          ...(arg.pattern ? { pattern: arg.pattern } : {}),
        },
      ]),
    ),
  };
}

/** The addons' `resolve_link` listeners in addon order: the first result wins, a failing one is logged and skipped. */
export function resolveLinkWith(
  listeners: readonly HookListener[],
  warn: (message: string) => void = console.warn,
): ResolveLink {
  return async (ctx) => {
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
): Promise<{ url: string; shared: boolean }> {
  const valid = validateArgs(linkInput(def), args);
  if (!valid.ok)
    throw new Error(
      `link ${key}: invalid arguments: ${valid.errors.join('; ')}`,
    );
  const env = envFor(ctx.worktreePath, ctx.isolates);
  // Every declared arg is set, so an absent one cannot inherit a stale value.
  const vars = Object.keys(def.args ?? {}).map(
    (name) =>
      [`BAKERS_LINK_${name.toUpperCase()}`, String(args[name] ?? '')] as const,
  );
  for (const [name, value] of vars) env[name] = value;
  // A runtime wrapper forwards only "$@", so there the args travel as positional parameters, never shell text.
  const wrapped = ctx.hostCommand?.(
    ctx.worktreePath,
    `${vars.map(([name], i) => `export ${name}="\${${i + 1}}"; `).join('')}${def.command}`,
  );
  const { exitCode, output } = await shell(
    wrapped ?? def.command,
    ctx.worktreePath,
    ctx.signal,
    LINK_TIMEOUT_MS,
    env,
    wrapped ? vars.map(([, value]) => value) : [],
  );
  if (exitCode !== 0)
    throw new Error(`link ${key}: exit ${exitCode}\n${redacted(output)}`);
  // shortcut: stdout and stderr arrive interleaved, so a URL on stderr counts too; split them if a command prints one there.
  const url = lastUrl(output);
  if (!url)
    throw new Error(`link ${key}: no URL in the output\n${redacted(output)}`);
  return (
    (await ctx.resolve({ url, worktreePath: ctx.worktreePath })) ?? {
      url,
      shared: false,
    }
  );
}

/** The core `link(key, args?)` tool, offered only when the project has links. */
export function linkTools(
  links: Record<string, LinkDefinition>,
  resolve: ResolveLink,
  options: Pick<ProvisionOptions, 'isolates' | 'hostCommand'> = {},
): DiscoveredTools[] {
  const keys = Object.keys(links);
  if (keys.length === 0) return [];
  const listed = Object.entries(links)
    .map(([key, def]) => {
      const args = Object.entries(def.args ?? {}).map(
        ([name, arg]) =>
          `${name}${arg.optional ? '?' : ''}${
            arg.enum
              ? ` (${Object.entries(arg.enum)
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
  return [
    {
      name: 'conductor',
      version: '1',
      tools: {
        contract: 1,
        tools: {
          link: {
            description: `Get a URL from one of the project's configured links (${keys.join(', ')}) for this worktree; the command may start the environment first and gets up to 25 seconds. Returns the URL, marked local only when no tunnel runs. A [secret] URL grants access: use it, never copy it into comments, outtakes or ticket links.${listed}`,
            input: {
              type: 'object',
              required: ['key'],
              properties: {
                key: { type: 'string', enum: keys },
                args: { type: 'object' },
              },
            },
          },
        },
        handlers: async () => ({
          link: async (req) => {
            const key = String(req.args.key);
            const { url, shared } = await runLink(
              links[key] as LinkDefinition,
              key,
              (req.args.args as Record<string, unknown> | undefined) ?? {},
              {
                worktreePath: req.worktreePath,
                signal: req.signal,
                resolve,
                ...options,
              },
            );
            return {
              text: shared ? url : `${url} (local only — no tunnel runs)`,
            };
          },
        }),
      },
    },
  ];
}

/** The links as ticket messages, one per key; the registration never carries `command`. */
export function linksInbox(
  links: Record<string, LinkDefinition>,
  version: string,
  resolve: ResolveLink,
  options: Pick<ProvisionOptions, 'isolates' | 'hostCommand'> = {},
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
          { label: def.description, access: 'update', input: linkInput(def) },
        ]),
      ),
      handlers: async () =>
        Object.fromEntries(
          Object.entries(links).map(([key, def]) => [
            key,
            async (req) => {
              const { url, shared } = await runLink(
                def,
                key,
                (req.payload as Record<string, unknown> | undefined) ?? {},
                {
                  worktreePath: req.worktreePath,
                  signal: req.signal,
                  resolve,
                  ...options,
                },
              );
              return {
                markdown: `[${def.description.replace(/[\\[\]]/g, (c) => `\\${c}`)}](<${url.replace(/[<>]/g, encodeURIComponent)}>)${shared ? '' : '\n\n_local only — no tunnel runs_'}`,
              };
            },
          ]),
        ),
    },
  };
}
