import { readdirSync, readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { SITE_TOOLS, siteToolProxy } from '../../src/core/site-tools.js';

const toolsMd = new URL(
  '../../../../.claude/skills/bakers-build/skills/bb-workflow/references/tools.md',
  import.meta.url,
);

describe('site tool allowlist', () => {
  it('serves every ticket tool the skills call in a run', () => {
    const references = new URL('./', toolsMd);
    const operations = readdirSync(references, { recursive: true })
      .filter((path) => path.endsWith('.md'))
      .map((path) => readFileSync(new URL(path, references), 'utf8'))
      .join('\n');
    const named = new Set(operations.match(/bakers_[a-z][a-z_]+/g));
    expect(named.size).toBeGreaterThan(5);
    expect([...named].filter((t) => !SITE_TOOLS.includes(t))).toEqual([]);
  });

  it('loads a tool that is not listed yet before falling back to the CLI', () => {
    const transport = readFileSync(toolsMd, 'utf8');
    const load = transport.indexOf('tool search');
    const cli = transport.indexOf('bakers tools <tool>');
    expect(load).toBeGreaterThanOrEqual(0);
    expect(cli).toBeGreaterThan(load);
    expect(transport).toContain('Conductor denial: load/retry MCP');
    expect(transport).toContain('that command alone was denied');
    expect(transport).toContain('Prefer listed MCP');
    expect(transport).toContain('Only if not loadable');
  });
});

describe('worklog tools', () => {
  const WORKLOG = ['bakers_worklog_list', 'bakers_worklog_propose'];
  const site = () => {
    const calls: Array<{ name: string; args: Record<string, unknown> }> = [];
    return {
      calls,
      async list() {
        return ['bakers_ticket_read', ...WORKLOG].map((name) => ({
          name: `tool_api__${name}`,
          inputSchema: { type: 'object' },
        }));
      },
      async call(name: string, args: Record<string, unknown>) {
        calls.push({ name, args });
        return { content: [{ type: 'text', text: '{}' }] };
      },
      async close() {},
    };
  };
  const binding = (recipe?: string) => ({
    worktreePath: '/work/bb-1',
    ticket: {
      uuid: 't-1',
      identifier: 'BB-1',
      projectId: 'project-a',
      ...(recipe ? { recipe } : {}),
    },
  });

  it('are listed and forwarded unchanged for a run whose ticket has recipe prepare-time', async () => {
    const client = site();
    const proxy = siteToolProxy(client);
    const run = binding('prepare-time');
    expect((await proxy.list(run)).map((t) => t.name)).toEqual([
      'bakers_ticket_read',
      ...WORKLOG,
    ]);
    // time is the employee's in every project; the site decides what they may enter
    const entries = { project: 'project-b', entries: [{ ticket: 'XX-9' }] };
    await proxy.call('bakers_worklog_propose', entries, run);
    await proxy.call('bakers_worklog_list', { from: '2026-11-23' }, run);
    expect(client.calls).toEqual([
      { name: 'tool_api__bakers_worklog_propose', args: entries },
      { name: 'tool_api__bakers_worklog_list', args: { from: '2026-11-23' } },
    ]);
  });

  it.each([
    undefined,
    'superpowers',
  ])('are hidden and refused for a run whose ticket has recipe %s', async (recipe) => {
    const client = site();
    const proxy = siteToolProxy(client);
    const run = binding(recipe);
    expect((await proxy.list(run)).map((t) => t.name)).toEqual([
      'bakers_ticket_read',
    ]);
    for (const name of WORKLOG)
      await expect(proxy.call(name, {}, run)).rejects.toThrow(
        `${name}: only a run whose ticket has recipe prepare-time may call it`,
      );
    expect(client.calls).toEqual([]);
  });
});
