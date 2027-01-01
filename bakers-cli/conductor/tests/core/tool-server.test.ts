import {
  mkdirSync,
  mkdtempSync,
  readFileSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StreamableHTTPClientTransport } from '@modelcontextprotocol/sdk/client/streamableHttp.js';
import { afterEach, describe, expect, it } from 'vitest';
import { ovenTools } from '../../src/commands/oven-tools.js';
import {
  startToolGateway,
  type ToolGateway,
} from '../../src/core/tool-gateway.js';
import {
  startToolServer,
  type ToolServer,
} from '../../src/core/tool-server.js';
import { commandRunner } from '../../src/plugins/commands.js';
import { loadTools } from '../../src/plugins/tools.js';

async function registry() {
  return loadTools([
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
          where: async (req) => ({ text: req.worktreePath }),
          boom: async () => {
            throw new Error('it broke');
          },
        }),
      },
    },
  ]);
}

let server: ToolServer | undefined;
afterEach(async () => {
  await server?.stop();
  server = undefined;
});

async function connect(url: string, token: string): Promise<Client> {
  const client = new Client({ name: 'test', version: '1.0.0' });
  await client.connect(
    new StreamableHTTPClientTransport(new URL(url), {
      requestInit: { headers: { authorization: `Bearer ${token}` } },
    }),
  );
  return client;
}

describe('conductor tool server', () => {
  it('also listens on the extra hosts, on the same port', async () => {
    server = await startToolServer({
      registry: await registry(),
      hosts: ['127.0.0.2'],
    });
    const token = server.issueRunToken('run-1', { worktreePath: '/work/bb-1' });
    const client = await connect(
      server.url.replace('127.0.0.1', '127.0.0.2'),
      token,
    );
    const result = await client.callTool({ name: 'where', arguments: {} });
    expect(result.content).toEqual([{ type: 'text', text: '/work/bb-1' }]);
    await client.close();
  });

  it("serves the addon tools bound to the run token's worktree", async () => {
    server = await startToolServer({ registry: await registry() });
    const token = server.issueRunToken('run-1', { worktreePath: '/work/bb-1' });
    const client = await connect(server.url, token);
    const { tools } = await client.listTools();
    expect(tools.map((t) => t.name)).toEqual(['where', 'boom']);
    const result = await client.callTool({ name: 'where', arguments: {} });
    expect(result.content).toEqual([{ type: 'text', text: '/work/bb-1' }]);
    await client.close();
  });

  it('lists a run only the tools offered where its environment runs', async () => {
    const tagged = await loadTools(
      [
        {
          name: 'env',
          version: '1',
          tools: {
            contract: 1,
            tools: {
              inside: { description: 'In the run', environment: 'run' },
              outside: { description: 'On the host', environment: 'host' },
            },
            handlers: async () => ({
              inside: async () => ({ text: 'in' }),
              outside: async () => ({ text: 'out' }),
            }),
          },
        },
      ],
      undefined,
      commandRunner({
        runtime: { isolates: true, boundary: 'microvm', environment: 'run' },
      }),
    );
    server = await startToolServer({ registry: tagged });
    const token = server.issueRunToken('run-1', { worktreePath: '/work/bb-1' });
    const client = await connect(server.url, token);
    const { tools } = await client.listTools();
    expect(tools.map((t) => t.name)).toEqual(['inside']);
    await client.close();
  });

  it("gives a run call a reader of its ticket's current server copy, never persisted", async () => {
    const home = mkdtempSync(join(tmpdir(), 'bb-tool-current-'));
    const reads: string[] = [];
    server = await startToolServer({
      registry: await loadTools([
        {
          name: 'demo',
          version: '1.0.0',
          tools: {
            contract: 1,
            tools: { current: { description: 'Current ticket' } },
            handlers: async () => ({
              current: async (req) => ({
                text: req.currentTicket
                  ? JSON.stringify(await req.currentTicket())
                  : 'none',
              }),
            }),
          },
        },
      ]),
      endpointFile: join(home, 'c1.json'),
      workspaceRoot: '/work',
      readTicket: async ({ identifier, uuid }) => {
        reads.push(uuid ?? identifier);
        return { identifier, uuid: uuid ?? 'by-id', targetBranch: 'main' };
      },
    });
    const run = await connect(
      server.url,
      server.issueRunToken('run-1', {
        worktreePath: '/work/bb-9',
        ticket: { identifier: 'BB-9', uuid: 't-9', targetBranch: 'next' },
      }),
    );
    const result = await run.callTool({ name: 'current', arguments: {} });
    expect(result.content).toEqual([
      {
        type: 'text',
        text: JSON.stringify({
          identifier: 'BB-9',
          uuid: 't-9',
          targetBranch: 'main',
        }),
      },
    ]);
    const byId = JSON.stringify({
      identifier: 'BB-1',
      uuid: 'by-id',
      targetBranch: 'main',
    });
    const noUuid = await connect(
      server.url,
      server.issueRunToken('run-2', {
        worktreePath: '/work/bb-1',
        ticket: { identifier: 'BB-1' },
      }),
    );
    expect(
      (await noUuid.callTool({ name: 'current', arguments: {} })).content,
    ).toEqual([{ type: 'text', text: byId }]);
    const endpoint = JSON.parse(readFileSync(join(home, 'c1.json'), 'utf8'));
    const operator = (body: object) =>
      fetch(`${endpoint.url}/call`, {
        method: 'POST',
        headers: {
          authorization: `Bearer ${endpoint.operatorToken}`,
          'content-type': 'application/json',
        },
        body: JSON.stringify({
          tool: 'current',
          worktree: '/work/bb-1',
          ...body,
        }),
      }).then((r) => r.json());
    expect(await operator({ ticket: 'BB-1' })).toEqual({ text: byId });
    expect(await operator({})).toEqual({ text: 'none' });
    expect(reads).toEqual(['t-9', 'BB-1', 'BB-1']);
    expect(readFileSync(join(home, 'c1.tools.json'), 'utf8')).not.toContain(
      'currentTicket',
    );
    await run.close();
    await noUuid.close();
  });

  it('refuses a worktree argument and reports handler errors as isError', async () => {
    server = await startToolServer({ registry: await registry() });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', { worktreePath: '/work/bb-1' }),
    );
    const wrong = await client.callTool({
      name: 'where',
      arguments: { worktree: '/work/other' },
    });
    expect(wrong.isError).toBe(true);
    const boom = await client.callTool({ name: 'boom', arguments: {} });
    expect(boom).toMatchObject({
      isError: true,
      content: [{ type: 'text', text: 'it broke' }],
    });
    await client.close();
  });

  it('answers 401 for an unknown or revoked run token', async () => {
    server = await startToolServer({ registry: await registry() });
    const token = server.issueRunToken('run-1', { worktreePath: '/work/bb-1' });
    server.revokeRunToken('run-1');
    const res = await fetch(server.url, {
      method: 'POST',
      headers: {
        authorization: `Bearer ${token}`,
        'content-type': 'application/json',
        accept: 'application/json, text/event-stream',
      },
      body: '{}',
    });
    expect(res.status).toBe(401);
    expect(await res.text()).toMatch(/unknown run token/);
  });

  it('lets only the operator token name a worktree, under the workspace root', async () => {
    const home = mkdtempSync(join(tmpdir(), 'bb-tool-server-'));
    const endpointFile = join(home, 'conductors', 'c1.json');
    server = await startToolServer({
      registry: await registry(),
      endpointFile,
      workspaceRoot: '/work',
    });
    const endpoint = JSON.parse(readFileSync(endpointFile, 'utf8'));
    expect(endpoint).toMatchObject({
      url: server.url,
      workspaceRoot: '/work',
      pid: process.pid,
    });
    expect(statSync(endpointFile).mode & 0o777).toBe(0o600);

    const call = (token: string, worktree: string) =>
      fetch(`${endpoint.url}/call`, {
        method: 'POST',
        headers: {
          authorization: `Bearer ${token}`,
          'content-type': 'application/json',
        },
        body: JSON.stringify({ tool: 'where', args: {}, worktree }),
      });
    const ok = await call(endpoint.operatorToken, '/work/bb-2');
    expect(await ok.json()).toEqual({ text: '/work/bb-2' });
    const outside = await call(endpoint.operatorToken, '/etc');
    expect(outside.status).toBe(403);
    const asRun = await call(
      server.issueRunToken('run-1', { worktreePath: '/work/bb-1' }),
      '/work/bb-2',
    );
    expect(asRun.status).toBe(401);

    await server.stop();
    server = undefined;
    expect(() => statSync(endpointFile)).toThrow();
  });
});

describe('conductor tool server across a restart', () => {
  const gateways: ToolGateway[] = [];
  afterEach(async () => {
    for (const gw of gateways.splice(0)) await gw.close();
  });
  const restartable = async () => {
    const home = mkdtempSync(join(tmpdir(), 'bb-tool-restart-'));
    const endpointFile = join(home, 'conductors', 'c1.json');
    const warnings: string[] = [];
    const logger = {
      debug() {},
      info() {},
      warn: (_: unknown, msg: string) => void warnings.push(msg),
      error() {},
    };
    // The detached gateway, in this process: it outlives every tool server stop.
    const spawnGateway = async (
      port: number,
      hosts: string[],
      socketPath: string,
    ) => {
      gateways.push(await startToolGateway({ port, hosts, socketPath }));
    };
    const start = async (openRuns?: string[]) =>
      startToolServer({
        registry: await registry(),
        endpointFile,
        logger,
        spawnGateway,
        ...(openRuns ? { openRuns } : {}),
      });
    const stateFile = join(home, 'conductors', 'c1.tools.json');
    return { stateFile, start, warnings, home };
  };
  const status = async (url: string, token: string) =>
    (
      await fetch(url, {
        method: 'POST',
        headers: {
          authorization: `Bearer ${token}`,
          'content-type': 'application/json',
          accept: 'application/json, text/event-stream',
        },
        body: '{}',
      })
    ).status;

  it('keeps the URL and a run token working after a restart', async () => {
    const { start } = await restartable();
    server = await start();
    const { url } = server;
    const token = server.issueRunToken('run-a', { worktreePath: '/work/bb-1' });
    await server.stop();

    server = await start();
    expect(server.url).toBe(url);
    const client = await connect(url, token);
    const result = await client.callTool({ name: 'where', arguments: {} });
    expect(result.content).toEqual([{ type: 'text', text: '/work/bb-1' }]);
    await client.close();
  });

  it('keeps a run revoked before the restart revoked', async () => {
    const { start } = await restartable();
    server = await start();
    const token = server.issueRunToken('run-a', { worktreePath: '/work/bb-1' });
    server.revokeRunToken('run-a');
    await server.stop();

    server = await start();
    expect(await status(server.url, token)).toBe(401);
  });

  it('revokes a pre-restart run by its UUID after the restart', async () => {
    const { start, stateFile } = await restartable();
    server = await start();
    const token = server.issueRunToken('run-a', { worktreePath: '/work/bb-1' });
    await server.stop();

    server = await start();
    server.revokeRunToken('run-a');
    expect(await status(server.url, token)).toBe(401);
    expect(JSON.parse(readFileSync(stateFile, 'utf8')).runs).toEqual({});
  });

  it('drops the grants of runs that closed while it was down', async () => {
    const { start } = await restartable();
    server = await start();
    const closed = server.issueRunToken('run-a', {
      worktreePath: '/work/bb-1',
    });
    const open = server.issueRunToken('run-b', { worktreePath: '/work/bb-2' });
    await server.stop();

    server = await start(['run-b']);
    expect(await status(server.url, closed)).toBe(401);
    const client = await connect(server.url, open);
    const result = await client.callTool({ name: 'where', arguments: {} });
    expect(result.content).toEqual([{ type: 'text', text: '/work/bb-2' }]);
    await client.close();
  });

  it('starts empty on a state file of the wrong shape', async () => {
    const { start, stateFile } = await restartable();
    mkdirSync(dirname(stateFile), { recursive: true });
    writeFileSync(stateFile, 'null');
    server = await start();
    expect(await status(server.url, 'anything')).toBe(401);
  });

  it('keeps its state 0600 in a 0700 directory, without the raw token', async () => {
    const { start, stateFile } = await restartable();
    server = await start();
    const token = server.issueRunToken('run-a', { worktreePath: '/work/bb-1' });
    expect(statSync(stateFile).mode & 0o777).toBe(0o600);
    expect(statSync(dirname(stateFile)).mode & 0o777).toBe(0o700);
    expect(readFileSync(stateFile, 'utf8')).not.toContain(token);
  });

  it('keeps the gateway port and answers a call made while the runner was down', async () => {
    const { start, warnings } = await restartable();
    server = await start();
    const { url } = server;
    const token = server.issueRunToken('run-a', { worktreePath: '/work/bb-1' });
    const client = await connect(url, token);
    await server.stop();

    const pending = client.callTool({ name: 'where', arguments: {} });
    await new Promise((r) => setTimeout(r, 200));
    server = await start(['run-a']);
    expect(server.url).toBe(url);
    expect((await pending).content).toEqual([
      { type: 'text', text: '/work/bb-1' },
    ]);
    expect(warnings).toEqual([]);
    await client.close();
  });

  it('serves `bakers runner tools` through the gateway after a restart', async () => {
    const { start } = await restartable();
    server = await start();
    const token = server.issueRunToken('run-a', { worktreePath: '/work/bb-1' });
    const env = {
      BAKERS_CONDUCTOR_URL: server.url,
      BAKERS_CONDUCTOR_TOKEN: token,
    };
    await server.stop();
    server = await start(['run-a']);

    const out: string[] = [];
    const code = await ovenTools('where', {}, env, {
      out: (l) => void out.push(l),
      err: () => {},
    });
    expect({ code, out }).toEqual({ code: 0, out: ['/work/bb-1'] });
  });

  it('listens on a 0600 socket, never on a TCP port of its own', async () => {
    const { start, home } = await restartable();
    server = await start();
    const socket = join(home, 'conductors', 'c1.sock');
    expect(statSync(socket).isSocket()).toBe(true);
    expect(statSync(socket).mode & 0o777).toBe(0o600);
    expect(gateways).toHaveLength(1);
    expect(new URL(server.url).port).toBe(String(gateways[0]?.port));
  });

  it('names the runs that lost their tools when the gateway had to start anew', async () => {
    const { start, warnings } = await restartable();
    server = await start();
    server.issueRunToken('run-a', { worktreePath: '/work/bb-1' });
    await server.stop();
    for (const gw of gateways.splice(0)) await gw.close();

    server = await start(['run-a']);
    expect(warnings).toEqual([
      'tool gateway started anew; runs started before it lost their bakers MCP tools until restarted, `bakers runner tools` still works: run-a',
    ]);
  });

  it('falls back to another port with a warning when its port is taken', async () => {
    const { start, warnings } = await restartable();
    server = await start();
    const { port } = new URL(server.url);
    await server.stop();
    for (const gw of gateways.splice(0)) await gw.close();
    const blocker = createServer();
    await new Promise<void>((done) =>
      blocker.listen(Number(port), '127.0.0.1', done),
    );
    try {
      server = await start();
      expect(new URL(server.url).port).not.toBe(port);
      expect(warnings).toEqual([
        'tool server port taken, falling back to a random port',
      ]);
    } finally {
      blocker.close();
    }
  });
});

const PROJECT_A = 'aaaaaaaa-0000-4000-8000-000000000001';
const PROJECT_B = 'bbbbbbbb-0000-4000-8000-000000000002';
const WORKSPACE_A = 'cccccccc-0000-4000-8000-000000000003';
/** The UUID of BB-1. */
const EPIC = 'eeeeeeee-0000-4000-8000-000000000005';

/** The runners of project A and B. */
const RUNNER_A = 'dddddddd-0000-4000-8000-00000000000a';
const RUNNER_B = 'dddddddd-0000-4000-8000-00000000000b';
/** The thread a run holds; the others are plain, labelled, with a worktree or foreign. */
const SELF = 'ffffffff-0000-4000-8000-000000000001';
const THREADS: Record<string, object> = {
  [SELF]: { project: PROJECT_A, labels: [], branch: null },
  plain: { project: PROJECT_A, labels: [], branch: null },
  labelled: { project: PROJECT_A, labels: ['agent:yolo'], branch: null },
  worktree: { project: PROJECT_A, labels: [], branch: 'thread/0123456789ab' },
  foreign: { project: PROJECT_B, labels: [], branch: null },
};
const THREAD_READS = ['bakers_thread_list', 'bakers_thread_read'];
const THREAD_TOOLS = [
  ...THREAD_READS,
  ...['create', 'start', 'end', 'resume', 'update', 'delete'].map(
    (t) => `bakers_thread_${t}`,
  ),
];

/** A stand-in for the site's `/mcp`: three tickets in two projects. */
function fakeSite(failLists = 0) {
  const calls: Array<{ name: string; args: Record<string, unknown> }> = [];
  const projectOf: Record<string, string> = {
    'BB-1': PROJECT_A,
    'bb-1': PROJECT_A,
    [EPIC]: PROJECT_A,
    'BB-2': PROJECT_A,
    'XX-9': PROJECT_B,
    // what a run creates in project XX, see bakers_ticket_create
    'XX-10': PROJECT_B,
    'uuid-new': PROJECT_B,
  };
  // One ticket by its identifier in any case and by its UUID.
  const idOf = (ref: unknown) =>
    ['BB-1', 'bb-1', EPIC].includes(String(ref)) ? EPIC : `uuid-of-${ref}`;
  const keyOf: Record<string, string> = { BB: PROJECT_A, XX: PROJECT_B };
  const schema = (prop: string) => ({
    type: 'object',
    properties: { [prop]: { type: 'string' } },
  });
  return {
    calls,
    async list() {
      if (failLists-- > 0) throw new Error('site down');
      return [
        { name: 'tool_api__bakers_ticket_read', inputSchema: schema('ticket') },
        { name: 'tool_api__bakers_run_cancel', inputSchema: schema('ticket') },
        {
          name: 'tool_api__bakers_comment_read',
          inputSchema: schema('ticket'),
        },
        {
          name: 'tool_api__bakers_ticket_search',
          inputSchema: schema('query'),
        },
        {
          name: 'tool_api__bakers_ticket_update',
          inputSchema: schema('ticket'),
        },
        {
          name: 'tool_api__bakers_ticket_create',
          inputSchema: schema('title'),
        },
        {
          name: 'tool_api__bakers_label_list',
          inputSchema: schema('workspace'),
        },
        {
          name: 'tool_api__bakers_project_read',
          inputSchema: schema('project'),
        },
        {
          name: 'tool_api__bakers_ticket_list',
          inputSchema: schema('project'),
        },
        {
          name: 'tool_api__bakers_conductor_list',
          inputSchema: schema('project'),
        },
        {
          name: 'tool_api__bakers_project_create',
          inputSchema: schema('name'),
        },
      ];
    },
    async call(name: string, args: Record<string, unknown>) {
      calls.push({ name, args });
      const json = (v: unknown) => ({
        content: [{ type: 'text', text: JSON.stringify(v) }],
      });
      if (name === 'tool_api__bakers_ticket_read') {
        const project = projectOf[String(args.ticket)];
        if (!project) throw new Error(`Ticket ${args.ticket} does not exist.`);
        return json({
          id: idOf(args.ticket),
          identifier: args.ticket,
          project,
        });
      }
      if (name === 'tool_api__bakers_thread_read') {
        // The site finds a UUID in any case and returns it as stored.
        const uuid = String(args.thread).toLowerCase();
        if (!THREADS[uuid]) throw new Error(`Thread ${uuid} does not exist.`);
        return json({ uuid, ...THREADS[uuid] });
      }
      if (name === 'tool_api__bakers_conductor_list')
        return json({
          conductors: [
            { uuid: args.project === PROJECT_A ? RUNNER_A : RUNNER_B },
          ],
        });
      if (name === 'tool_api__bakers_project_read') {
        const uuid = keyOf[String(args.project)] ?? args.project;
        return json({ uuid, key: 'K' });
      }
      if (name === 'tool_api__bakers_ticket_create') {
        if (args.project === 'NOPE')
          throw new Error('Not allowed to create in NOPE.');
        const project = keyOf[String(args.project)] ?? args.project;
        return json({ id: 'uuid-new', identifier: 'XX-10', project });
      }
      return json({ ok: name, args });
    },
    async close() {},
  };
}

const runBinding = (projectId?: string) => ({
  worktreePath: '/work/bb-1',
  ticket: {
    uuid: 't-1',
    identifier: 'BB-1',
    ...(projectId ? { projectId, workspaceId: WORKSPACE_A } : {}),
  },
});

describe('site tools on the bakers server', () => {
  it("lists the addon tools plus the allowlisted site tools under their plain name, with the site's schema", async () => {
    server = await startToolServer({
      registry: await registry(),
      siteTools: fakeSite(),
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    expect(client.getServerVersion()?.name).toBe('bakers');
    const { tools } = await client.listTools();
    expect(tools.map((t) => t.name)).toEqual([
      'where',
      'boom',
      'bakers_ticket_read',
      'bakers_run_cancel',
      'bakers_comment_read',
      'bakers_ticket_search',
      'bakers_ticket_update',
      'bakers_ticket_create',
      'bakers_label_list',
      'bakers_project_read',
      'bakers_ticket_list',
      'bakers_conductor_list',
    ]);
    expect(
      tools.find((t) => t.name === 'bakers_ticket_read')?.inputSchema,
    ).toEqual({ type: 'object', properties: { ticket: { type: 'string' } } });
    await client.close();
  });

  it('switches no runner off or on, but sets its autostart', async () => {
    const site = fakeSite();
    server = await startToolServer({
      registry: await registry(),
      siteTools: {
        ...site,
        list: async () => [
          ...(await site.list()),
          { name: 'tool_api__bakers_conductor_update', inputSchema: {} },
        ],
      },
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    const call = (args: Record<string, unknown>) =>
      client.callTool({
        name: 'bakers_conductor_update',
        arguments: { conductor: RUNNER_B, ...args },
      });
    for (const args of [
      { active: false },
      { active: true },
      { active: false, autostart: true },
    ])
      expect(await call(args)).toMatchObject({
        isError: true,
        content: [
          { text: expect.stringMatching(/may not disable or enable a runner/) },
        ],
      });
    expect(site.calls).toEqual([]);
    expect((await call({ autostart: true })).isError).toBeFalsy();
    await client.close();
  });

  it('cancels own-project tickets, signals writes and refuses machine-wide or foreign cancellation', async () => {
    const site = fakeSite();
    const writes: unknown[] = [];
    const binding = runBinding(PROJECT_A);
    server = await startToolServer({
      registry: await registry(),
      siteTools: site,
      onSiteWrite: (b) => writes.push(b),
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', binding),
    );
    for (const args of [
      { ticket: 'XX-9', reason: 'Stop' },
      { machine_id: 'machine-1', reason: 'Stop' },
      { ticket: '', reason: 'Stop' },
      { ticket: 'BB-1', machine_id: 'machine-1', reason: 'Stop' },
    ]) {
      const result = await client.callTool({
        name: 'bakers_run_cancel',
        arguments: args,
      });
      expect(result.isError).toBe(true);
    }
    expect(
      site.calls.filter((c) => c.name === 'tool_api__bakers_run_cancel'),
    ).toEqual([]);
    expect(writes).toEqual([]);
    const args = { ticket: 'BB-1', reason: 'Stop this run' };
    const result = await client.callTool({
      name: 'bakers_run_cancel',
      arguments: args,
    });
    expect(result.isError).toBeFalsy();
    expect(site.calls.at(-1)).toEqual({
      name: 'tool_api__bakers_run_cancel',
      args,
    });
    expect(writes).toEqual([binding]);
    await client.close();
  });

  it('serves the addon tools alone while the site is down, and the site tools once it answers', async () => {
    const warnings: string[] = [];
    const quiet = () => {};
    server = await startToolServer({
      registry: await registry(),
      siteTools: fakeSite(1),
      logger: {
        debug: quiet,
        info: quiet,
        error: quiet,
        warn: (_obj: object, msg?: string) => warnings.push(msg ?? ''),
      },
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    const down = await client.listTools();
    expect(down.tools.map((t) => t.name)).toEqual(['where', 'boom']);
    expect(warnings).toEqual([
      'site tools unreachable; serving addon tools only',
    ]);
    const up = await client.listTools();
    expect(up.tools.map((t) => t.name)).toContain('bakers_ticket_read');
    await client.close();
  });

  it("refuses every argument outside the run ticket's project and sends that call nowhere", async () => {
    const site = fakeSite();
    server = await startToolServer({
      registry: await registry(),
      siteTools: site,
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    const refused = async (name: string, args: Record<string, unknown>) => {
      const result = await client.callTool({ name, arguments: args });
      expect(result.isError).toBe(true);
      return (result.content as Array<{ text: string }>)[0]?.text;
    };
    expect(
      await refused('bakers_ticket_create', {
        title: 't',
        project: PROJECT_A,
        parent: 'XX-9',
      }),
    ).toMatch(/^bakers_ticket_create: parent XX-9 belongs to project/);
    expect(
      await refused('bakers_ticket_update', {
        ticket: 'BB-2',
        referenced_tickets_add: ['BB-1', 'XX-9'],
      }),
    ).toMatch(/^bakers_ticket_update: referenced_tickets_add XX-9 belongs/);
    expect(
      await refused('bakers_ticket_update', {
        ticket: 'BB-2',
        blocked_by_add: ['BB-1', 'XX-9'],
      }),
    ).toMatch(/^bakers_ticket_update: blocked_by_add XX-9 belongs/);
    expect(
      await refused('bakers_ticket_create', {
        title: 't',
        project: PROJECT_A,
        blocked_by: ['XX-9'],
      }),
    ).toMatch(/^bakers_ticket_create: blocked_by XX-9 belongs to project/);
    // an empty project reads as "every project" on the site
    expect(await refused('bakers_project_read', { project: '' })).toBe(
      `bakers_project_read: an empty project would mean every project; this run may only touch project ${PROJECT_A}`,
    );
    expect(await refused('bakers_ticket_read', { ticket: 'NOPE-1' })).toMatch(
      /Ticket NOPE-1 does not exist/,
    );
    expect(
      site.calls.filter(
        (c) =>
          c.name !== 'tool_api__bakers_ticket_read' &&
          c.name !== 'tool_api__bakers_project_read',
      ),
    ).toEqual([]);
    await client.close();

    const unbound = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding()),
    );
    const result = await unbound.callTool({
      name: 'bakers_ticket_read',
      arguments: { ticket: 'BB-1' },
    });
    expect(result).toMatchObject({
      isError: true,
      content: [
        {
          text: "bakers_ticket_read: this run's ticket has no project, so it may call no site tool",
        },
      ],
    });
    await unbound.close();
  });

  it('forwards reads, searches and lookups of another project or workspace unchanged', async () => {
    const site = fakeSite();
    server = await startToolServer({
      registry: await registry(),
      siteTools: site,
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    const reads: Array<[string, Record<string, unknown>]> = [
      ['bakers_ticket_read', { ticket: 'XX-9' }],
      ['bakers_comment_read', { ticket: 'XX-9' }],
      ['bakers_ticket_search', { query: 'x', project: 'XX' }],
      ['bakers_ticket_list', { project: PROJECT_B }],
      ['bakers_project_read', { project: 'XX' }],
      ['bakers_conductor_list', { project: PROJECT_B }],
      ['bakers_label_list', { workspace: 'other-workspace' }],
    ];
    for (const [name, args] of reads) {
      const result = await client.callTool({ name, arguments: args });
      expect(result.isError, name).toBeFalsy();
    }
    expect(site.calls).toEqual(
      reads.map(([name, args]) => ({ name: `tool_api__${name}`, args })),
    );
    // the site decides access; its refusal reaches the run unchanged
    const denied = await client.callTool({
      name: 'bakers_ticket_read',
      arguments: { ticket: 'NOPE-1' },
    });
    expect(denied).toMatchObject({
      isError: true,
      content: [
        { text: expect.stringMatching(/Ticket NOPE-1 does not exist/) },
      ],
    });
    await client.close();
  });

  it('creates a ticket in another project and lets the run label, assign and link it', async () => {
    const site = fakeSite();
    const writes: unknown[] = [];
    const binding = runBinding(PROJECT_A);
    server = await startToolServer({
      registry: await registry(),
      siteTools: site,
      onSiteWrite: (b) => writes.push(b),
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', binding),
    );
    const forwarded = async (name: string, args: Record<string, unknown>) => {
      const result = await client.callTool({ name, arguments: args });
      expect(result.isError, `${name} ${JSON.stringify(args)}`).toBeFalsy();
      expect(site.calls.at(-1)).toEqual({ name: `tool_api__${name}`, args });
    };
    await forwarded('bakers_ticket_create', {
      title: 'Fix the library',
      workflow: 'bb_work',
      project: 'XX',
      assignee: 'u1',
    });
    // the site's create takes no labels or conductor, so the run updates its new ticket
    await forwarded('bakers_ticket_update', {
      ticket: 'XX-10',
      labels_add: ['auto'],
      conductor: 'c1',
    });
    await forwarded('bakers_ticket_update', {
      ticket: 'uuid-new',
      assignee: 'u2',
    });
    await forwarded('bakers_ticket_update', {
      ticket: 'BB-1',
      links_add: [{ uri: 'https://app.example/ticket/xx-10' }],
    });
    expect(writes).toEqual([binding, binding, binding, binding]);
    await client.close();
  });

  it('refuses a cross-project parent or blocker on create before forwarding', async () => {
    const site = fakeSite();
    server = await startToolServer({
      registry: await registry(),
      siteTools: site,
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    const call = (name: string, args: Record<string, unknown>) =>
      client.callTool({ name, arguments: args }) as Promise<{
        isError?: boolean;
        content: Array<{ text: string }>;
      }>;
    const home = new RegExp(
      `belongs to project ${PROJECT_A}, this run may only touch project ${PROJECT_B}`,
    );
    for (const extra of [{ parent: 'BB-1' }, { blocked_by: ['BB-1'] }]) {
      const result = await call('bakers_ticket_create', {
        title: 't',
        project: 'XX',
        ...extra,
      });
      expect(result.isError).toBe(true);
      expect(result.content[0]?.text).toMatch(home);
    }
    expect(
      site.calls.filter((c) => c.name === 'tool_api__bakers_ticket_create'),
    ).toEqual([]);
    const sameProject = await call('bakers_ticket_create', {
      title: 't',
      project: 'XX',
      blocked_by: ['XX-9'],
    });
    expect(sameProject.isError).toBeFalsy();

    // a refused create remembers nothing, and another run cannot update what this run created
    const other = await connect(
      server.url,
      server.issueRunToken('run-2', runBinding(PROJECT_A)),
    );
    const denied = await other.callTool({
      name: 'bakers_ticket_create',
      arguments: { title: 't', project: 'NOPE' },
    });
    expect(denied).toMatchObject({
      isError: true,
      content: [{ text: expect.stringMatching(/Not allowed to create/) }],
    });
    const update = await other.callTool({
      name: 'bakers_ticket_update',
      arguments: { ticket: 'XX-10', labels_add: ['auto'] },
    });
    expect(update.isError).toBe(true);
    await other.close();
    await client.close();
  });

  it('keeps every write on an existing ticket of another project refused', async () => {
    const site = fakeSite();
    server = await startToolServer({
      registry: await registry(),
      siteTools: site,
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    const created = await client.callTool({
      name: 'bakers_ticket_create',
      arguments: { title: 't', project: 'XX' },
    });
    expect(created.isError).toBeFalsy();
    const before = site.calls.length;
    const writes: Array<[string, Record<string, unknown>]> = [
      ['bakers_ticket_update', { ticket: 'XX-9', labels_add: ['auto'] }],
      ['bakers_ticket_classify', { ticket: 'XX-9', type: 'bug' }],
      ['bakers_ticket_transition', { ticket: 'XX-9', state: 'done' }],
      ['bakers_comment_create', { ticket: 'XX-9', type: 'comment', body: 'x' }],
      ['bakers_metric_write', { ticket: 'XX-9', metric: 'm', value: 1 }],
      ['bakers_run_cancel', { ticket: 'XX-9', reason: 'Stop' }],
      ['bakers_ticket_update', { ticket: 'BB-1', blocked_by_add: ['XX-9'] }],
      [
        'bakers_ticket_update',
        { ticket: 'BB-1', referenced_tickets_add: ['XX-9'] },
      ],
      // only an update reaches a ticket the run created
      ['bakers_ticket_transition', { ticket: 'XX-10', state: 'done' }],
      [
        'bakers_comment_create',
        { ticket: 'XX-10', type: 'comment', body: 'x' },
      ],
    ];
    for (const [name, args] of writes) {
      const result = await client.callTool({ name, arguments: args });
      expect(result, `${name} ${JSON.stringify(args)}`).toMatchObject({
        isError: true,
        content: [
          {
            text: expect.stringMatching(
              new RegExp(
                `XX-(9|10) belongs to project ${PROJECT_B}, this run may only touch project ${PROJECT_A}`,
              ),
            ),
          },
        ],
      });
    }
    expect(
      site.calls
        .slice(before)
        .filter((c) => c.name !== 'tool_api__bakers_ticket_read'),
    ).toEqual([]);
    await client.close();
  });

  it("fills in the run's project and workspace and forwards own-project calls once, returning the site's result", async () => {
    const site = fakeSite();
    server = await startToolServer({
      registry: await registry(),
      siteTools: site,
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    const search = await client.callTool({
      name: 'bakers_ticket_search',
      arguments: { query: 'x' },
    });
    expect(search.isError).toBeFalsy();
    await client.callTool({ name: 'bakers_label_list', arguments: {} });
    await client.callTool({
      name: 'bakers_ticket_search',
      arguments: { query: 'y', project: '' },
    });
    await client.callTool({
      name: 'bakers_label_list',
      arguments: { workspace: '' },
    });
    const read = await client.callTool({
      name: 'bakers_ticket_read',
      arguments: { ticket: 'BB-1' },
    });
    expect(read.content).toEqual([
      {
        type: 'text',
        text: JSON.stringify({
          id: EPIC,
          identifier: 'BB-1',
          project: PROJECT_A,
        }),
      },
    ]);
    await client.callTool({
      name: 'bakers_project_read',
      arguments: { project: 'BB' },
    });
    expect(site.calls).toEqual([
      {
        name: 'tool_api__bakers_ticket_search',
        args: { query: 'x', project: PROJECT_A },
      },
      {
        name: 'tool_api__bakers_label_list',
        args: { workspace: WORKSPACE_A },
      },
      {
        name: 'tool_api__bakers_ticket_search',
        args: { query: 'y', project: PROJECT_A },
      },
      {
        name: 'tool_api__bakers_label_list',
        args: { workspace: WORKSPACE_A },
      },
      { name: 'tool_api__bakers_ticket_read', args: { ticket: 'BB-1' } },
      { name: 'tool_api__bakers_project_read', args: { project: 'BB' } },
    ]);
    await client.close();
  });

  it("tells the conductor about a run's successful ticket writes only", async () => {
    const writes: unknown[] = [];
    const binding = runBinding(PROJECT_A);
    server = await startToolServer({
      registry: await registry(),
      siteTools: fakeSite(),
      onSiteWrite: (b) => writes.push(b),
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', binding),
    );
    await client.callTool({
      name: 'bakers_ticket_read',
      arguments: { ticket: 'BB-1' },
    });
    const refused = await client.callTool({
      name: 'bakers_ticket_update',
      arguments: { ticket: 'NOPE-1' },
    });
    expect(refused.isError).toBe(true);
    expect(writes).toEqual([]);
    const updated = await client.callTool({
      name: 'bakers_ticket_update',
      arguments: { ticket: 'BB-1' },
    });
    expect(updated.isError).toBeFalsy();
    expect(writes).toEqual([binding]);
    await client.close();
  });

  it('still reports a ticket write as done when the write hook throws', async () => {
    server = await startToolServer({
      registry: await registry(),
      siteTools: fakeSite(),
      onSiteWrite: () => {
        throw new Error('hook exploded');
      },
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    const updated = await client.callTool({
      name: 'bakers_ticket_update',
      arguments: { ticket: 'BB-1' },
    });
    expect(updated.isError).toBeFalsy();
    await client.close();
  });
});

describe('entry links on the bakers server', () => {
  const ENTRY = 'https://app.example/bb/ticket/bb-1/link/login?user=lead';

  it('refuses an agent write that adds an entry link and forwards other links and removals', async () => {
    const site = fakeSite();
    server = await startToolServer({
      registry: await registry(),
      siteTools: site,
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', runBinding(PROJECT_A)),
    );
    for (const [name, args] of [
      ['bakers_ticket_update', { ticket: 'BB-1', links_add: [{ uri: ENTRY }] }],
      [
        'bakers_ticket_transition',
        {
          ticket: 'BB-1',
          links: [{ uri: 'https://x.test/a' }, { uri: ENTRY }],
        },
      ],
    ] as const) {
      const result = await client.callTool({ name, arguments: args });
      expect(result.isError).toBe(true);
      expect(JSON.stringify(result.content)).toContain('save: true');
    }
    expect(site.calls.filter((c) => /update|transition/.test(c.name))).toEqual(
      [],
    );
    for (const args of [
      { ticket: 'BB-1', links_add: [{ uri: 'https://github.test/pr/1' }] },
      { ticket: 'BB-1', links_remove: [ENTRY] },
    ]) {
      const result = await client.callTool({
        name: 'bakers_ticket_update',
        arguments: args,
      });
      expect(result.isError).toBeFalsy();
    }
    await client.close();
  });

  it("gives a run tool a per-call hook that adds links to the run's own ticket and signals the write", async () => {
    const site = fakeSite();
    const writes: unknown[] = [];
    const binding = runBinding(PROJECT_A);
    const tools = await loadTools([
      {
        name: 'demo',
        version: '1.0.0',
        tools: {
          contract: 1,
          tools: { store: { description: 'Stores' } },
          handlers: async () => ({
            store: async (req) => {
              await req.addTicketLinks?.([{ uri: ENTRY, title: 'Log in' }]);
              return { text: req.addTicketLinks ? 'stored' : 'no hook' };
            },
          }),
        },
      },
    ]);
    server = await startToolServer({
      registry: tools,
      siteTools: site,
      onSiteWrite: (b) => writes.push(b),
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', binding),
    );
    const result = await client.callTool({ name: 'store', arguments: {} });
    expect(result.content).toEqual([{ type: 'text', text: 'stored' }]);
    expect(site.calls).toEqual([
      {
        name: 'tool_api__bakers_ticket_update',
        args: { ticket: 't-1', links_add: [{ uri: ENTRY, title: 'Log in' }] },
      },
    ]);
    expect(writes).toEqual([binding]);
    await client.close();
  });
});

describe('a thread on the bakers server', () => {
  const binding = {
    worktreePath: '/checkout',
    project: { id: PROJECT_A, workspaceId: WORKSPACE_A },
  };
  const open = async (
    site = fakeSite(),
    ticket?: { uuid: string; epic: boolean },
    thread?: { uuid: string; isolated: boolean },
  ) => {
    const bound = {
      ...binding,
      project: {
        ...binding.project,
        ...(ticket ? { ticket } : {}),
        ...(thread ? { thread } : {}),
      },
    };
    server = await startToolServer({
      registry: await registry(),
      siteTools: {
        ...site,
        list: async () => [
          ...(await site.list()),
          { name: 'tool_api__bakers_conductor_update', inputSchema: {} },
          ...THREAD_TOOLS.map((t) => ({
            name: `tool_api__${t}`,
            inputSchema: { type: 'object' },
          })),
        ],
      },
    });
    return {
      site,
      client: await connect(server.url, server.issueRunToken('run-1', bound)),
      sent: (tool: string) =>
        site.calls
          .filter((c) => c.name === `tool_api__${tool}`)
          .map((c) => c.args),
    };
  };

  it('files a new ticket below its epic unless the call names a parent or none', async () => {
    const { client, sent } = await open(fakeSite(), { uuid: EPIC, epic: true });
    for (const parent of [undefined, null, 'BB-2', ''])
      await client.callTool({
        name: 'bakers_ticket_create',
        arguments: {
          title: 'New',
          ...(parent === undefined ? {} : { parent }),
        },
      });
    expect(sent('bakers_ticket_create').map((a) => a.parent)).toEqual([
      EPIC,
      EPIC,
      'BB-2',
      '',
    ]);
    await client.close();
  });

  it('fills in no parent at another ticket', async () => {
    const { client, sent } = await open(fakeSite(), {
      uuid: EPIC,
      epic: false,
    });
    await client.callTool({
      name: 'bakers_ticket_create',
      arguments: { title: 'New' },
    });
    expect(sent('bakers_ticket_create')).toEqual([
      { title: 'New', project: PROJECT_A },
    ]);
    await client.close();
  });

  it("refuses to change its own ticket's state, however the call names it", async () => {
    const { client, sent } = await open(fakeSite(), {
      uuid: EPIC,
      epic: false,
    });
    const move = (args: Record<string, unknown>) =>
      client.callTool({ name: 'bakers_ticket_transition', arguments: args });
    for (const ticket of ['BB-1', 'bb-1', EPIC])
      expect(await move({ ticket, state: 'done' }), ticket).toMatchObject({
        isError: true,
        content: [{ text: expect.stringMatching(/thread.*state/) }],
      });
    // Not readable, so nobody knows which ticket it is.
    expect(await move({ ticket: 'BB-404', state: 'done' })).toMatchObject({
      isError: true,
    });
    expect(sent('bakers_ticket_transition')).toEqual([]);

    const allowed = [
      { ticket: 'BB-1', links: [{ uri: 'https://example.com' }] },
      { ticket: 'BB-2', state: 'done' },
    ];
    for (const args of allowed) expect((await move(args)).isError).toBeFalsy();
    expect(sent('bakers_ticket_transition')).toEqual(allowed);
    await client.close();
  });

  it('may change the state of any ticket of its project when it is about none', async () => {
    const { client, sent } = await open();
    await client.callTool({
      name: 'bakers_ticket_transition',
      arguments: { ticket: 'BB-1', state: 'done' },
    });
    expect(sent('bakers_ticket_transition')).toHaveLength(1);
    await client.close();
  });

  it('gets the site tools and no addon tool', async () => {
    const { client } = await open();
    const { tools } = await client.listTools();
    const names = tools.map((t) => t.name);
    expect(names).toContain('bakers_ticket_create');
    expect(names.filter((n) => !n.startsWith('bakers_'))).toEqual([]);
    expect(names).not.toContain('bakers_conductor_update');
    const refused = await client.callTool({ name: 'where', arguments: {} });
    expect(refused).toMatchObject({
      isError: true,
      content: [{ text: expect.stringMatching(/where needs a ticket/) }],
    });
    await client.close();
  });

  it('writes in its own project only, except for the tickets it creates', async () => {
    const { client, site, sent } = await open();
    const call = (name: string, args: Record<string, unknown>) =>
      client.callTool({ name, arguments: args });
    expect(
      (await call('bakers_ticket_create', { title: 'New' })).isError,
    ).toBeFalsy();
    expect(site.calls).toEqual([
      {
        name: 'tool_api__bakers_ticket_create',
        args: { title: 'New', project: PROJECT_A },
      },
    ]);
    const refused = async (name: string, args: Record<string, unknown>) => {
      const before = sent(name).length;
      const label = `${name} ${JSON.stringify(args)}`;
      expect((await call(name, args)).isError, label).toBe(true);
      expect(sent(name), label).toHaveLength(before);
    };
    // Nobody created XX-10 yet.
    await refused('bakers_ticket_update', { ticket: 'XX-10', title: 'x' });
    const elsewhere = { title: 'New', project: 'XX' };
    await refused('bakers_ticket_create', { ...elsewhere, parent: 'BB-1' });
    await refused('bakers_ticket_create', {
      ...elsewhere,
      blocked_by: ['BB-1'],
    });
    const created = { ...elsewhere, parent: 'XX-9' };
    expect((await call('bakers_ticket_create', created)).isError).toBeFalsy();
    expect(sent('bakers_ticket_create').at(-1)).toEqual(created);
    const update = { ticket: 'XX-10', labels_add: ['auto'] };
    expect((await call('bakers_ticket_update', update)).isError).toBeFalsy();
    await refused('bakers_ticket_update', { ticket: 'XX-9', title: 'x' });
    await refused('bakers_comment_create', { ticket: 'XX-9', body: 'x' });
    await refused('bakers_ticket_transition', {
      ticket: 'XX-10',
      state: 'done',
    });
    await refused('bakers_conductor_update', {
      conductor: 'c',
      autostart: true,
    });
    await client.close();
  });

  it('makes its epic no parent of a ticket in another project', async () => {
    const { client, sent } = await open(fakeSite(), { uuid: EPIC, epic: true });
    for (const project of ['XX', 'BB'])
      await client.callTool({
        name: 'bakers_ticket_create',
        arguments: { title: 'New', project },
      });
    expect(sent('bakers_ticket_create')).toEqual([
      { title: 'New', project: 'XX' },
      { title: 'New', project: 'BB', parent: EPIC },
    ]);
    await client.close();
  });

  const self = { uuid: SELF, isolated: false };
  const threadCalls: Record<string, Record<string, unknown>> = {
    bakers_thread_list: {},
    bakers_thread_read: { thread: 'plain' },
    bakers_thread_create: { conductor: RUNNER_A, title: 'New', context: 'a' },
    bakers_thread_start: { thread: 'plain' },
    bakers_thread_end: { thread: 'plain' },
    bakers_thread_resume: { thread: 'plain' },
    bakers_thread_update: { thread: 'plain', title: 'x', context: 'y' },
    bakers_thread_delete: { thread: 'plain' },
  };

  it.each([
    [
      'a thread',
      { ...binding, project: { ...binding.project, thread: self } },
      THREAD_TOOLS,
    ],
    [
      'an isolated thread',
      {
        ...binding,
        project: { ...binding.project, thread: { ...self, isolated: true } },
      },
      THREAD_TOOLS.filter((t) => !/create|start|resume/.test(t)),
    ],
    ['a thread from before the update', binding, THREAD_READS],
    ['a ticket run', runBinding(PROJECT_A), THREAD_READS],
  ] as const)('lists and serves %s the same thread tools', async (_who, bound, served) => {
    const site = fakeSite();
    server = await startToolServer({
      registry: await registry(),
      siteTools: {
        ...site,
        list: async () =>
          THREAD_TOOLS.map((t) => ({
            name: `tool_api__${t}`,
            inputSchema: { type: 'object' },
          })),
      },
    });
    const client = await connect(
      server.url,
      server.issueRunToken('run-1', bound),
    );
    const { tools } = await client.listTools();
    expect(
      tools.map((t) => t.name).filter((n) => n.startsWith('bakers_thread_')),
    ).toEqual(served);
    for (const [name, args] of Object.entries(threadCalls)) {
      const { isError } = await client.callTool({ name, arguments: args });
      expect(!isError, name).toBe(served.includes(name));
      expect(
        site.calls.some((c) => c.name === `tool_api__${name}`),
        name,
      ).toBe(served.includes(name) || name === 'bakers_thread_read');
    }
    await client.close();
  });

  it('gains no rights through the threads it opens or changes', async () => {
    const { client, sent } = await open(fakeSite(), undefined, self);
    const create = { conductor: RUNNER_A, title: 'New' };
    for (const [tool, args, reason] of [
      ['create', { ...create, worktree: true }, /worktree/],
      ['create', { ...create, worktree: 'true' }, /worktree/],
      ['create', { ...create, labels: ['agent:yolo'] }, /label/],
      ['create', { ...create, labels: 'agent:yolo' }, /label/],
      [
        'create',
        { ...create, conductor: RUNNER_B },
        /no enabled runner of project/,
      ],
      ['create', { title: 'New' }, /runner/],
      ['create', { ...create, ticket: 'XX-9' }, /project/],
      ['start', { thread: 'plain', labels: ['agent:yolo'] }, /label/],
      ['start', { thread: 'labelled' }, /label/],
      ['start', { thread: 'worktree' }, /worktree/],
      ['resume', { thread: 'labelled' }, /label/],
      ['resume', { thread: 'worktree' }, /worktree/],
      ['update', { thread: 'labelled', context: 'x' }, /label/],
      ['update', { thread: 'worktree', context: '' }, /worktree/],
      ['update', { thread: 'labelled', ticket: 'BB-1' }, /label/],
      ['update', { thread: 'worktree', ticket: 'BB-1' }, /worktree/],
      ['update', { thread: 'plain', ticket: 'XX-9' }, /project/],
      ['end', { thread: SELF }, /itself/],
      ['delete', { thread: SELF.toUpperCase() }, /itself/],
      ['update', { thread: SELF, context: 'x' }, /itself/],
      ...['start', 'end', 'resume', 'delete'].map(
        (t) => [t, { thread: 'foreign' }, /project/] as const,
      ),
      ['update', { thread: 'foreign', title: 'x' }, /project/],
      ['end', {}, /thread/i],
    ] as const) {
      const name = `bakers_thread_${tool}`;
      const label = `${name} ${JSON.stringify(args)}`;
      expect(
        await client.callTool({ name, arguments: args }),
        label,
      ).toMatchObject({
        isError: true,
        content: [{ text: expect.stringMatching(reason) }],
      });
      expect(sent(name), label).toEqual([]);
    }
    await client.close();
  });

  it('renames any thread of its project, itself too, and passes harmless values on', async () => {
    const { client, sent } = await open(fakeSite(), undefined, self);
    const allowed = [
      ['update', { thread: SELF, title: 'x' }],
      ['update', { thread: 'worktree', title: 'x' }],
      ['end', { thread: 'labelled' }],
      ['delete', { thread: 'worktree' }],
      [
        'create',
        {
          conductor: RUNNER_A,
          title: 'N',
          worktree: false,
          labels: [],
          ticket: 'BB-1',
        },
      ],
    ] as const;
    for (const [tool, args] of allowed) {
      const name = `bakers_thread_${tool}`;
      expect(
        (await client.callTool({ name, arguments: args })).isError,
        `${name} ${JSON.stringify(args)}`,
      ).toBeFalsy();
      expect(sent(name).at(-1)).toEqual(args);
    }
    await client.close();
  });

  it('shows no thread of another project', async () => {
    const { client, sent } = await open(fakeSite(), undefined, self);
    const call = (name: string, args: Record<string, unknown>) =>
      client.callTool({ name, arguments: args });
    expect(
      await call('bakers_thread_read', { thread: 'foreign' }),
    ).toMatchObject({
      isError: true,
      content: [{ text: expect.stringMatching(/another project/) }],
    });
    for (const args of [{ project: 'XX' }, { ticket: 'XX-9' }])
      expect((await call('bakers_thread_list', args)).isError).toBe(true);
    expect(sent('bakers_thread_list')).toEqual([]);
    await call('bakers_thread_list', { ticket: 'BB-1' });
    expect(sent('bakers_thread_list')).toEqual([
      { ticket: 'BB-1', project: PROJECT_A },
    ]);
    await client.close();
  });
});
