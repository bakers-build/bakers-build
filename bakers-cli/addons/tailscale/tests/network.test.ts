import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it, onTestFinished, vi } from 'vitest';
import { type NetworkData, Stop, syncNetworkOnce } from '../src/network.js';

const ANN = '7ec10a10-9703-4f6b-8ae1-7087315d2471';
const BOB = '0b0b0b0b-9703-4f6b-8ae1-7087315d2471';
const BOX = 'b0770000-0000-4000-8000-000000000001';
const BOX_TAG = `tag:bb-m-${BOX}`;
const LOGIN = 'hskey-authreq-9cfd90ecde1b1965d2174e7e';
const ISSUER = 'https://bakers.test/';
const ACME = '2a92d03c-c4c6-41dc-b194-31aa299ed064';

interface FakeNode {
  id: string;
  /** The host name the machine itself reports. */
  name: string;
  givenName: string;
  tags: string[];
  ipAddresses: string[];
  user: { provider: string; providerId: string; name: string };
}

const person = (uuid: string, name: string, issuer = ISSUER) => ({
  id: uuid.slice(0, 2),
  name,
  email: `${name}@example.com`,
  provider: 'oidc',
  providerId: `${issuer}${uuid}`,
});
const tagged = { provider: '', providerId: '', name: 'tagged-devices' };
const box = (over: Partial<FakeNode> = {}): FakeNode => ({
  id: '7',
  name: 'bb-box',
  givenName: 'bb-box',
  tags: [BOX_TAG, 'tag:bb-machine'],
  ipAddresses: ['100.64.0.7', 'fd7a:115c:a1e0::7'],
  user: tagged,
  ...over,
});
const data = (over: Partial<NetworkData> = {}): NetworkData => ({
  workspace: ACME,
  login_server: 'https://vpn.example.org',
  machines: [{ machine_id: 'Box', uuid: BOX, viewers: [ANN], login_id: null }],
  members: [ANN, BOB],
  ...over,
});

/** A Headscale 0.30 that answers as recorded from the real one. */
function world(state: {
  data: unknown;
  nodes?: FakeNode[];
  users?: ReturnType<typeof person>[];
  policy?: Record<string, unknown> | null;
  waiting?: string[];
  /** The host name of the machine whose login waits. */
  waitingName?: string;
  down?: string;
  /** The request that gets no answer until it is aborted. */
  stall?: string;
  /** Answers a policy write instead of applying it. */
  put?: (policy: Record<string, any>) => Response;
}) {
  const s = {
    nodes: [] as FakeNode[],
    users: [person(ANN, 'ann'), person(BOB, 'bob')] as Array<
      Partial<ReturnType<typeof person>>
    >,
    policy: { acls: [] } as Record<string, any> | null,
    waiting: [] as string[],
    ...state,
  };
  const directory = mkdtempSync(join(tmpdir(), 'vpn-sync-'));
  onTestFinished(() => rmSync(directory, { recursive: true, force: true }));
  const file = join(directory, 'vpn-sync.json');
  const calls: string[] = [];
  const hosts = new Set<string>();
  const asked: (string | undefined)[] = [];
  const lines: string[] = [];
  const handled = new Set<string>();
  const json = (body: unknown, status = 200) =>
    new Response(JSON.stringify(body), { status });
  const fetch = (async (input: string | URL, init?: RequestInit) => {
    const call = `${init?.method ?? 'GET'} ${String(input).replace(/^https:\/\/[^/]+/, '')}`;
    const body = init?.body ? JSON.parse(String(init.body)) : undefined;
    calls.push(call);
    hosts.add(new URL(String(input)).host);
    if (s.stall && call.includes(s.stall))
      return new Promise<Response>((_resolve, reject) => {
        init?.signal?.addEventListener('abort', () =>
          reject(init.signal?.reason),
        );
      });
    if (s.down && call.includes(s.down)) return json({ message: 'down' }, 500);
    if (call === 'GET /api/v1/node') return json({ nodes: s.nodes });
    if (call === 'GET /api/v1/user') return json({ users: s.users });
    if (call === 'POST /api/v1/user') {
      s.users.push({ name: body.name, provider: '', providerId: '' });
      return json({ user: body });
    }
    if (call === 'GET /api/v1/policy')
      return s.policy
        ? json({ policy: JSON.stringify(s.policy) })
        : json(
            { message: 'loading ACL from database: acl policy not found' },
            500,
          );
    if (call === 'PUT /api/v1/policy' && s.put)
      return s.put(JSON.parse(body.policy));
    if (call === 'PUT /api/v1/policy') {
      s.policy = JSON.parse(body.policy);
      return json({});
    }
    if (call === 'POST /api/v1/auth/register') {
      if (!s.waiting.includes(body.authId))
        return json({ message: 'node not found in registration cache' }, 404);
      s.waiting = s.waiting.filter((id) => id !== body.authId);
      const taken = s.nodes.some((n) => n.givenName === 'bb-box');
      const node = box({
        id: '20',
        name: s.waitingName ?? 'bb-box',
        givenName: taken ? 'bb-box-x1y2' : 'bb-box',
        tags: [],
        ipAddresses: ['100.64.0.20'],
      });
      s.nodes.push(node);
      return json({ node });
    }
    const [, id, action, name] =
      /^\w+ \/api\/v1\/node\/(\d+)(?:\/(\w+)(?:\/(.+))?)?$/.exec(call) ?? [];
    const node = s.nodes.find((n) => n.id === id);
    if (!node) throw new Error(`unexpected ${call}`);
    if (call.startsWith('DELETE')) {
      s.nodes = s.nodes.filter((n) => n !== node);
      return json({});
    }
    if (action === 'tags') {
      const owners = Object.keys(s.policy?.tagOwners ?? {});
      if (!body.tags.every((tag: string) => owners.includes(tag)))
        return json({ message: 'requested tags are invalid' }, 400);
      node.tags = body.tags;
      return json({ node });
    }
    if (action === 'rename' && name) {
      if (s.nodes.some((n) => n !== node && n.givenName === name))
        return json({ message: 'name is not unique' }, 400);
      node.givenName = name;
      return json({ node });
    }
    throw new Error(`unexpected ${call}`);
  }) as typeof globalThis.fetch;
  const sync = () =>
    syncNetworkOnce(
      'vpn-key',
      ISSUER,
      file,
      async (workspace) => {
        asked.push(workspace);
        if (s.data instanceof Error) throw s.data;
        return s.data;
      },
      fetch,
      (line) => lines.push(line),
      handled,
    );
  const writes = () => calls.filter((call) => !call.startsWith('GET'));
  return { s, file, calls, hosts, asked, lines, sync, writes };
}

const rules = (policy: Record<string, any> | null) =>
  (policy?.acls ?? []).map((r: any) => `${r.src} ${r.dst}`);

describe('access rules', () => {
  it('lets a viewer reach port 22 of the machine, by the e-mail Headscale knows', async () => {
    const w = world({ data: data(), nodes: [box()] });
    await w.sync();
    expect(w.s.policy).toEqual({
      tagOwners: { 'tag:bb-machine': [], [BOX_TAG]: [] },
      hosts: { 'bb-box': '100.64.0.7/32' },
      acls: [
        { action: 'accept', src: ['ann@example.com'], dst: ['bb-box:22'] },
      ],
      ssh: [
        {
          action: 'accept',
          src: ['ann@example.com'],
          dst: [BOX_TAG],
          users: ['bakers'],
        },
      ],
    });
    w.calls.length = 0;
    await w.sync();
    expect(w.writes()).toEqual([]);
  });

  it('ends access when the viewer loses sight', async () => {
    const w = world({ data: data(), nodes: [box()] });
    await w.sync();
    w.s.data = data({
      machines: [{ machine_id: 'box', uuid: BOX, viewers: [], login_id: null }],
    });
    await w.sync();
    expect(rules(w.s.policy)).toEqual([]);
  });

  it('ends access when the machine is no longer in the answer', async () => {
    const w = world({ data: data(), nodes: [box()] });
    await w.sync();
    expect(rules(w.s.policy)).toEqual(['ann@example.com bb-box:22']);
    w.s.data = data({ machines: [] });
    await w.sync();
    expect(rules(w.s.policy)).toEqual([]);
    expect(w.s.policy?.ssh).toEqual([]);
  });

  it('gives no rule to a viewer who never signed in, or whose UUID comes from another issuer', async () => {
    const w = world({
      data: data(),
      nodes: [box()],
      users: [person(ANN, 'mallory', 'https://other.test/')],
    });
    await w.sync();
    expect(rules(w.s.policy)).toEqual([]);
  });

  it('gives no rule when two Headscale users share the e-mail', async () => {
    const twin = { ...person(BOB, 'bob'), email: 'Ann@example.com' };
    const w = world({
      data: data(),
      nodes: [box()],
      users: [person(ANN, 'ann'), twin],
    });
    await w.sync();
    expect(rules(w.s.policy)).toEqual([]);
    expect(w.lines.join('\n')).toContain('ann@example.com');
  });

  it('gives no rule to a node without its own machine tag, whatever its name', async () => {
    const w = world({
      data: data(),
      nodes: [box({ tags: ['tag:bb-machine'] })],
    });
    await w.sync();
    expect(rules(w.s.policy)).toEqual([]);
  });

  it('corrects a renamed node first and gives it a rule only then', async () => {
    const w = world({ data: data(), nodes: [box({ givenName: 'evil' })] });
    await w.sync();
    expect(rules(w.s.policy)).toEqual([]);
    expect(w.s.nodes[0]?.givenName).toBe('bb-box');
    await w.sync();
    expect(rules(w.s.policy)).toEqual(['ann@example.com bb-box:22']);
  });

  it('writes the first policy of a Headscale that has none', async () => {
    const w = world({ data: data(), nodes: [box()], policy: null });
    await w.sync();
    expect(rules(w.s.policy)).toEqual(['ann@example.com bb-box:22']);
  });
});

describe('policy writes', () => {
  const seenBy = (viewer: string) =>
    data({
      machines: [
        { machine_id: 'box', uuid: BOX, viewers: [viewer], login_id: null },
      ],
    });
  const leaver = () => box({ id: '9', tags: [], user: person(BOB, 'bob') });
  const grant = (event: string, account: string, extra = {}) => ({
    event,
    account,
    machine: 'box',
    time: expect.any(String),
    ...extra,
  });
  const events = (lines: string[]) => lines.map((line) => JSON.parse(line));

  it('treats a key-order difference as unchanged', async () => {
    const w = world({ data: data(), nodes: [box()] });
    await w.sync();
    w.s.policy = Object.fromEntries(Object.entries(w.s.policy ?? {}).reverse());
    w.calls.length = 0;
    await w.sync();
    expect(w.writes()).toEqual([]);
  });

  it('logs a refused write with its status and body, and still deletes the devices of leavers', async () => {
    const w = world({
      data: data({ members: [ANN] }),
      nodes: [box(), leaver()],
      put: () => new Response('bad policy', { status: 400 }),
    });
    await w.sync();
    expect(w.lines).toEqual([
      'policy write rejected: /policy answered 400 bad policy',
    ]);
    expect(w.s.nodes.map((n) => n.id)).toEqual(['7']);
  });

  it.each([
    [
      'is lost',
      () => {
        throw new Error('timed out');
      },
    ],
    [
      'is a gateway error',
      () => new Response('gateway timeout', { status: 504 }),
    ],
  ])('logs the grants as unconfirmed when a write is applied but its answer %s', async (_name, answer) => {
    const w = world({ data: data(), nodes: [box()] });
    await w.sync();
    w.lines.length = 0;
    w.s.data = seenBy(BOB);
    w.s.put = (policy) => {
      w.s.policy = policy;
      return answer();
    };
    await w.sync();
    await w.sync();
    expect(w.lines[0]).toMatch(/^policy write unconfirmed: /);
    expect(events(w.lines.slice(1))).toEqual([
      grant('grant_added', 'bob@example.com', { unconfirmed: true }),
      grant('grant_removed', 'ann@example.com', { unconfirmed: true }),
    ]);
  });

  it('logs one JSON line per added and removed grant on a write, and none without one', async () => {
    const w = world({ data: data(), nodes: [box()] });
    await w.sync();
    await w.sync();
    w.s.data = seenBy(BOB);
    await w.sync();
    expect(events(w.lines)).toEqual([
      grant('grant_added', 'ann@example.com'),
      grant('grant_added', 'bob@example.com'),
      grant('grant_removed', 'ann@example.com'),
    ]);
    for (const { time } of events(w.lines))
      expect(new Date(time).toISOString()).toBe(time);
  });

  it('writes a changed SSH user in the next cycle and logs it once', async () => {
    const as = (ssh_user?: unknown) =>
      data({
        machines: [
          {
            machine_id: 'Box',
            uuid: BOX,
            viewers: [ANN],
            login_id: null,
            ssh_user,
          },
        ],
      });
    const w = world({ data: as(), nodes: [box()] });
    await w.sync();
    expect(w.s.policy?.ssh[0].users).toEqual(['bakers']);
    w.lines.length = 0;
    w.s.data = as('coder');
    await w.sync();
    expect(w.s.policy?.ssh.map((r: any) => [r.dst, r.users])).toEqual([
      [[BOX_TAG], ['coder']],
    ]);
    w.calls.length = 0;
    await w.sync();
    expect(w.writes()).toEqual([]);
    expect(events(w.lines)).toEqual([
      {
        event: 'ssh_user_changed',
        machine: BOX,
        from: 'bakers',
        to: 'coder',
        time: expect.any(String),
      },
    ]);
    w.s.data = as('root');
    await w.sync();
    expect(w.s.policy?.ssh).toEqual([]);
    expect(rules(w.s.policy)).toEqual([]);
  });

  it('replaces a live rule that has no source or destination', async () => {
    const w = world({
      data: data({ members: [ANN] }),
      nodes: [box(), leaver()],
      policy: { acls: [{ action: 'accept' }] },
    });
    await w.sync();
    expect(rules(w.s.policy)).toEqual(['ann@example.com bb-box:22']);
    expect(events(w.lines)).toEqual([grant('grant_added', 'ann@example.com')]);
    expect(w.s.nodes.map((n) => n.id)).toEqual(['7']);
  });

  it('writes nothing when a machine has an address outside the tailnet', async () => {
    const w = world({
      data: data(),
      nodes: [box({ ipAddresses: ['10.0.0.1'] })],
    });
    await w.sync();
    expect(w.writes()).toEqual([]);
    expect(w.lines).toHaveLength(1);
    expect(w.lines[0]).toContain('policy unchanged');
  });
});

describe('failed reads', () => {
  it.each([
    ['no object', null],
    ['no machine list', { ...data(), machines: 'x' }],
    [
      'a machine without viewers',
      { ...data(), machines: [{ machine_id: 'box' }] },
    ],
    [
      'a machine without its UUID',
      {
        ...data(),
        machines: [{ machine_id: 'box', viewers: [], login_id: null }],
      },
    ],
    ['an empty member list', data({ members: [] })],
    ['no login server before one was remembered', data({ login_server: null })],
    ['a missing login server', { ...data(), login_server: undefined }],
    ['a login server without https', data({ login_server: 'http://vpn.test' })],
    ['no workspace', { ...data(), workspace: undefined }],
  ])('changes nothing on %s', async (_name, answer) => {
    const w = world({
      data: answer,
      nodes: [box(), box({ id: '9', tags: [], user: person(BOB, 'bob') })],
      policy: { acls: [{ src: ['ann@example.com'], dst: ['bb-box:22'] }] },
    });
    await w.sync();
    expect(w.writes()).toEqual([]);
    expect(w.lines).toHaveLength(1);
    expect(w.lines[0]).toContain('policy unchanged');
  });

  it.each([
    'GET /api/v1/node',
    'GET /api/v1/user',
    'GET /api/v1/policy',
  ])('changes nothing when %s fails', async (down) => {
    const w = world({ data: data(), nodes: [box()], down });
    await w.sync();
    expect(w.writes()).toEqual([]);
    expect(w.lines).toHaveLength(1);
  });
});

describe('a stalled request', () => {
  it('ends by the timeout and changes nothing', async () => {
    const timeout = vi.spyOn(AbortSignal, 'timeout').mockImplementation(() => {
      const controller = new AbortController();
      setTimeout(() => controller.abort(new Error('timed out')), 5);
      return controller.signal;
    });
    onTestFinished(() => timeout.mockRestore());
    const w = world({ data: data(), nodes: [box()], stall: '/node' });
    await w.sync();
    expect(w.writes()).toEqual([]);
    expect(w.lines).toEqual(['sync skipped, policy unchanged: timed out']);
  });
});

describe('the login server', () => {
  const NEW = data({ login_server: 'https://new.example.org' });
  const devices = () => [
    box(),
    box({ id: '8', tags: [], user: person(ANN, 'ann') }),
    box({ id: '9', tags: [], user: person(BOB, 'bob') }),
  ];

  it('is taken from the workspace and remembered with it', async () => {
    const w = world({ data: data(), nodes: [box()] });
    await w.sync();
    await w.sync();
    expect([...w.hosts]).toEqual(['vpn.example.org']);
    expect(w.asked).toEqual([undefined, ACME]);
    expect(JSON.parse(readFileSync(w.file, 'utf8'))).toEqual({
      workspace: ACME,
      login_server: 'https://vpn.example.org',
    });
  });

  it('gets no request at a changed address until a person confirms it', async () => {
    const w = world({ data: data(), nodes: devices() });
    await w.sync();
    const before = structuredClone(w.s.policy);
    w.calls.length = 0;
    w.lines.length = 0;
    w.s.data = { ...NEW, members: [ANN] };
    await w.sync();
    expect(w.calls).toEqual([]);
    expect(w.s.policy).toEqual(before);
    expect(w.lines).toHaveLength(1);
    expect(w.lines[0]).toContain('https://new.example.org');
    expect(w.lines[0]).toContain(w.file);

    writeFileSync(
      w.file,
      JSON.stringify({
        workspace: ACME,
        login_server: 'https://new.example.org/',
      }),
    );
    await w.sync();
    expect([...w.hosts]).toEqual(['vpn.example.org', 'new.example.org']);
  });

  it('is the remembered one once cleared: no grants, no devices of leavers, no new machine', async () => {
    const w = world({ data: data(), nodes: devices() });
    await w.sync();
    expect(rules(w.s.policy)).toEqual(['ann@example.com bb-box:22']);
    w.s.waiting = [LOGIN];
    w.s.data = data({
      login_server: null,
      members: [ANN],
      machines: [
        { machine_id: 'box', uuid: BOX, viewers: [ANN], login_id: LOGIN },
      ],
    });
    await w.sync();
    expect(rules(w.s.policy)).toEqual([]);
    expect(w.s.policy?.ssh).toEqual([]);
    expect(w.s.nodes.map((n) => n.id)).toEqual(['7', '8']);
    expect([...w.hosts]).toEqual(['vpn.example.org']);
  });

  it('is not guessed from an unreadable file', async () => {
    const w = world({ data: data(), nodes: [box()] });
    writeFileSync(w.file, '{"workspace":');
    await w.sync();
    expect(w.calls).toEqual([]);
    expect(w.lines).toHaveLength(1);
  });

  it('ends the sync when bakers cannot tell which workspace is meant', async () => {
    const w = world({ data: new Stop('Acme and Other') });
    await expect(w.sync()).rejects.toThrow('Acme and Other');
    expect(w.calls).toEqual([]);
  });
});

describe('joining', () => {
  const asks = data({
    machines: [
      { machine_id: 'box', uuid: BOX, viewers: [ANN], login_id: LOGIN },
    ],
  });

  it('admits a waiting machine with its tags, and never logs the login ID', async () => {
    const w = world({ data: asks, waiting: [LOGIN] });
    await w.sync();
    expect(w.s.nodes).toMatchObject([
      { givenName: 'bb-box', tags: ['tag:bb-machine', BOX_TAG] },
    ]);
    expect(w.writes()).toEqual([
      'PUT /api/v1/policy',
      'POST /api/v1/user',
      'POST /api/v1/auth/register',
      'POST /api/v1/node/20/tags',
    ]);
    await w.sync();
    expect(rules(w.s.policy)).toEqual(['ann@example.com bb-box:22']);
    expect(w.lines.join('\n')).not.toContain(LOGIN);
  });

  it('replaces the older node of the machine and takes its name', async () => {
    const w = world({ data: asks, nodes: [box()], waiting: [LOGIN] });
    await w.sync();
    expect(w.s.nodes).toMatchObject([{ id: '20', givenName: 'bb-box' }]);
  });

  it('gives a new machine of the same name no rule to the old node, and frees the name when it joins', async () => {
    const NEW = 'c0770000-0000-4000-8000-000000000002';
    const machine = { machine_id: 'box', uuid: NEW, viewers: [BOB] };
    const w = world({
      data: data({ machines: [{ ...machine, login_id: null }] }),
      nodes: [box()],
    });
    await w.sync();
    expect(rules(w.s.policy)).toEqual([]);
    expect(w.s.nodes).toMatchObject([{ id: '7', givenName: 'bb-box' }]);

    w.s.waiting = [LOGIN];
    w.s.data = data({ machines: [{ ...machine, login_id: LOGIN }] });
    await w.sync();
    await w.sync();
    expect(w.s.nodes).toMatchObject([
      { id: '7', givenName: 'old-7', tags: [BOX_TAG, 'tag:bb-machine'] },
      { id: '20', givenName: 'bb-box' },
    ]);
    expect(w.s.policy?.hosts).toEqual({ 'bb-box': '100.64.0.20/32' });
    expect(rules(w.s.policy)).toEqual(['bob@example.com bb-box:22']);
  });

  it("admits no machine under another machine's request", async () => {
    const w = world({ data: asks, waiting: [LOGIN], waitingName: 'bb-other' });
    await w.sync();
    expect(w.s.nodes).toEqual([]);
    expect(w.calls).not.toContain('POST /api/v1/node/20/tags');
    expect(w.lines.join('\n')).toContain('bb-other');
  });

  it('uses a login ID once, although bakers still offers it', async () => {
    const w = world({ data: asks, waiting: [LOGIN] });
    await w.sync();
    await w.sync();
    expect(w.calls.filter((c) => c.endsWith('/auth/register'))).toHaveLength(1);
  });

  it('keeps the old node when the login is gone', async () => {
    const w = world({ data: asks, nodes: [box()] });
    await w.sync();
    expect(w.s.nodes).toMatchObject([{ id: '7' }]);
    expect(w.lines.join('\n')).toContain('box');
    expect(w.lines.join('\n')).not.toContain(LOGIN);
  });

  it('deletes the node when tagging fails', async () => {
    const w = world({ data: asks, waiting: [LOGIN], down: '/tags' });
    await w.sync();
    expect(w.s.nodes).toEqual([]);
  });

  it('removes a node an earlier admission left without tags', async () => {
    const user = { provider: '', providerId: '', name: 'bb-machines' };
    const w = world({ data: data(), nodes: [box({ tags: [], user })] });
    await w.sync();
    expect(w.s.nodes).toEqual([]);
  });

  it('admits nothing when the policy naming the tag was not written', async () => {
    const w = world({ data: asks, waiting: [LOGIN], down: 'PUT' });
    await w.sync();
    expect(w.calls).not.toContain('POST /api/v1/auth/register');
  });

  it('admits nothing under a person named like the machine user', async () => {
    const w = world({
      data: asks,
      waiting: [LOGIN],
      users: [person(BOB, 'bb-machines')],
    });
    await w.sync();
    expect(w.s.nodes).toEqual([]);
  });
});

describe('leaving', () => {
  it("deletes only a leaver's own devices", async () => {
    const own = (id: string, user: FakeNode['user']) =>
      box({ id, givenName: `laptop-${id}`, tags: [], user });
    const w = world({
      data: data({ members: [ANN] }),
      nodes: [
        box(),
        own('8', person(ANN, 'ann')),
        own('9', person(BOB, 'bob')),
        own('10', { provider: '', providerId: '', name: 'local' }),
        own('11', person(BOB, 'bob', 'https://other.test/')),
      ],
    });
    await w.sync();
    expect(w.s.nodes.map((n) => n.id)).toEqual(['7', '8', '10', '11']);
  });
});
