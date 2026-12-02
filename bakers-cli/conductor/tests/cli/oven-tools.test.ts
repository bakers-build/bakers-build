import { mkdtempSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ovenTools } from '../../src/commands/oven-tools.js';
import {
  startToolServer,
  type ToolServer,
} from '../../src/core/tool-server.js';
import { loadTools } from '../../src/plugins/tools.js';

const registry = () =>
  loadTools([
    {
      name: 'demo',
      version: '1.0.0',
      tools: {
        contract: 1,
        tools: {
          where: {
            description: 'Where am I',
            input: {
              type: 'object',
              properties: { note: { type: 'string' } },
            },
          },
          boom: { description: 'Fails' },
        },
        handlers: async () => ({
          where: async (req) => ({
            text: `${req.worktreePath} ${String(req.args.note ?? '')}`.trim(),
          }),
          boom: async () => {
            throw new Error('it broke');
          },
        }),
      },
    },
  ]);

let server: ToolServer | undefined;
afterEach(async () => {
  vi.useRealTimers();
  await server?.stop();
  server = undefined;
});

async function run(
  name: string | undefined,
  opts: { data?: string; schema?: boolean } = {},
  env?: NodeJS.ProcessEnv,
) {
  server ??= await startToolServer({ registry: await registry() });
  const token = server.issueRunToken('run-1', { worktreePath: '/work/bb-1' });
  const out: string[] = [];
  const err: string[] = [];
  const code = await ovenTools(
    name,
    opts,
    env ?? { BAKERS_CONDUCTOR_URL: server.url, BAKERS_CONDUCTOR_TOKEN: token },
    { out: (l) => out.push(l), err: (l) => err.push(l) },
  );
  const all = [...out, ...err].join('\n');
  expect(all).not.toContain(token);
  return { code, out: out.join('\n'), err: err.join('\n') };
}

describe('bakers conductor tools', () => {
  it("lists the conductor's tools for this run", async () => {
    const { code, out } = await run(undefined);
    expect(code).toBe(0);
    expect(out).toBe('where\tWhere am I\nboom\tFails');
  });

  it("prints a tool's input schema", async () => {
    const { code, out } = await run('where', { schema: true });
    expect(code).toBe(0);
    expect(JSON.parse(out)).toMatchObject({
      type: 'object',
      properties: { note: { type: 'string' } },
    });
  });

  it("calls a tool bound to the run token's worktree, with --data inline or from a file", async () => {
    expect(await run('where', { data: '{"note":"hi"}' })).toMatchObject({
      code: 0,
      out: '/work/bb-1 hi',
    });
    const file = join(mkdtempSync(join(tmpdir(), 'bb-oven-tools-')), 'a.json');
    writeFileSync(file, '{"note":"file"}');
    expect(await run('where', { data: `@${file}` })).toMatchObject({
      code: 0,
      out: '/work/bb-1 file',
    });
  });

  it('waits past the 60 s MCP default for a slow tool', async () => {
    let answer: (v: { text: string }) => void = () => {};
    let started: () => void = () => {};
    const called = new Promise<void>((r) => (started = r));
    server = await startToolServer({
      registry: await loadTools([
        {
          name: 'demo',
          version: '1.0.0',
          tools: {
            contract: 1,
            tools: { slow: { description: 'Slow' } },
            handlers: async () => ({
              slow: () => {
                started();
                return new Promise((r) => (answer = r));
              },
            }),
          },
        },
      ]),
    });
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    const done = run('slow');
    await called;
    await vi.advanceTimersByTimeAsync(61_000);
    answer({ text: 'finished' });
    expect(await done).toEqual({ code: 0, out: 'finished', err: '' });
  });

  it('exits 1 with the message when the tool reports an error', async () => {
    expect(await run('boom')).toMatchObject({ code: 1, err: 'it broke' });
  });

  it('exits 4 outside a run, for an unknown tool and for invalid --data', async () => {
    const outside = await run(undefined, {}, {});
    expect(outside.code).toBe(4);
    expect(outside.err).toMatch(/no conductor tools in this shell/);
    expect((await run('nope')).code).toBe(4);
    expect((await run('where', { data: '[1]' })).code).toBe(4);
    expect((await run('where', { data: '{' })).code).toBe(4);
  });

  it('exits 3 when the run token is rejected', async () => {
    server = await startToolServer({ registry: await registry() });
    const { code, err } = await run(
      undefined,
      {},
      {
        BAKERS_CONDUCTOR_URL: server.url,
        BAKERS_CONDUCTOR_TOKEN: 'stale-token',
      },
    );
    expect(code).toBe(3);
    expect(err).not.toContain('stale-token');
  });

  it('exits 3 when the server forbids the token', async () => {
    const forbidding = createServer((_req, res) =>
      res.writeHead(403).end('no'),
    );
    await new Promise<void>((r) => forbidding.listen(0, '127.0.0.1', r));
    const { port } = forbidding.address() as AddressInfo;
    try {
      const { code, err } = await run(
        undefined,
        {},
        {
          BAKERS_CONDUCTOR_URL: `http://127.0.0.1:${port}`,
          BAKERS_CONDUCTOR_TOKEN: 'tok-403',
        },
      );
      expect(code).toBe(3);
      expect(err).not.toContain('tok-403');
    } finally {
      forbidding.close();
    }
  });

  it('exits 4 for a malformed URL, sending nothing', async () => {
    const { code, err } = await run(
      undefined,
      {},
      {
        BAKERS_CONDUCTOR_URL: 'not a url',
        BAKERS_CONDUCTOR_TOKEN: 'tok-bad-url',
      },
    );
    expect(code).toBe(4);
    expect(err).not.toContain('tok-bad-url');
  });

  it('exits 5 when nothing listens at the URL', async () => {
    const probe = createServer();
    await new Promise<void>((r) => probe.listen(0, '127.0.0.1', r));
    const { port } = probe.address() as AddressInfo;
    await new Promise((r) => probe.close(r));
    const { code, err } = await run(
      undefined,
      {},
      {
        BAKERS_CONDUCTOR_URL: `http://127.0.0.1:${port}`,
        BAKERS_CONDUCTOR_TOKEN: 'tok-closed',
      },
    );
    expect(code).toBe(5);
    expect(err).not.toContain('tok-closed');
  });
});
