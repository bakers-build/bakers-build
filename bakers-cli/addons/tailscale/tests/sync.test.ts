import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it, onTestFinished, vi } from 'vitest';
import type { Device, Policy, Visibility } from '../src/policy.js';
import { type Env, type Node, syncLoop, syncOnce } from '../src/sync.js';

const box: Device = {
  id: '7',
  name: 'bb-box',
  user: 'bot@example.com',
  addresses: ['100.64.0.7'],
  tags: ['tag:bb-machine'],
};
const ANN = '12';
const EVE = '4';
/** An untagged device, with the e-mail Headscale kept from the account's last sign-in. */
const laptop = (id: string, account: string, email: string): Node => ({
  id,
  name: `laptop-${id}`,
  givenName: `laptop-${id}`,
  ipAddresses: [`100.64.0.${id}`],
  user: {
    name: email,
    email,
    provider: 'oidc',
    providerId: `https://bakers.test/${account}`,
  },
});
const empty: Policy = {
  tagOwners: { 'tag:bb-machine': [] },
  hosts: {},
  acls: [],
  ssh: [],
};
const granted: Policy = {
  tagOwners: { 'tag:bb-machine': [] },
  hosts: { 'bb-box': '100.64.0.7/32' },
  acls: [{ action: 'accept', src: ['ann@example.com'], dst: ['bb-box:22'] }],
  ssh: [
    {
      action: 'accept',
      src: ['ann@example.com'],
      dst: ['tag:bb-machine'],
      users: ['bakers'],
    },
  ],
};

/**
 * The visibility file bakers writes, plus a fake Tailscale API. `down` makes
 * one endpoint answer 500, or with 'visibility file' leaves the file missing.
 */
function world(state: {
  visibility: Visibility;
  devices: Device[];
  nodes?: Node[];
  policy: unknown;
  down?: string;
  deleteFails?: boolean;
}) {
  const directory = mkdtempSync(join(tmpdir(), 'tailnet-sync-'));
  onTestFinished(() => rmSync(directory, { recursive: true, force: true }));
  const env: Env = {
    VISIBILITY_FILE: join(directory, 'machine-visibility.json'),
    VPN_API_URL: 'https://vpn.test',
    VPN_API_KEY: 'vpn-key',
    VPN_DOMAIN: 'vpn.example.org',
  };
  const publish = () => {
    if (state.down !== 'visibility file')
      writeFileSync(env.VISIBILITY_FILE, JSON.stringify(state.visibility));
  };
  publish();
  const calls: string[] = [];
  const fetch = (async (input: string | URL, init?: RequestInit) => {
    const url = String(input);
    const method = init?.method ?? 'GET';
    const call = `${method} ${url.replace(/^https:\/\/[^/]+/, '')}`;
    calls.push(call);
    const json = (body: unknown) =>
      new Response(JSON.stringify(body), { status: 200 });
    if (state.down && call.includes(state.down))
      return new Response('down', { status: 500 });
    if (call === 'GET /api/v2/tailnet/-/devices')
      return json({ devices: state.devices });
    if (call === 'GET /api/v1/node') return json({ nodes: state.nodes ?? [] });
    if (call === 'GET /api/v2/tailnet/-/acl') return json(state.policy);
    if (call === 'POST /api/v2/tailnet/-/acl') {
      state.policy = JSON.parse(String(init?.body));
      return json({});
    }
    if (method === 'DELETE')
      return state.deleteFails
        ? new Response('nope', { status: 500 })
        : json({});
    throw new Error(`unexpected ${call}`);
  }) as typeof globalThis.fetch;
  const lines: string[] = [];
  return {
    env,
    publish,
    fetch,
    calls,
    lines,
    log: (line: string) => lines.push(line),
    state,
  };
}

const sees = (viewers: string[]): Visibility => ({
  machines: [
    { machine_id: 'box', login_server: 'https://vpn.example.org', viewers },
  ],
  accounts: [{ id: ANN, mail: 'ann@example.com' }],
});
const writes = (calls: string[]) =>
  calls.filter((call) => call === 'POST /api/v2/tailnet/-/acl').length;

describe('syncOnce', () => {
  it('writes a changed policy once, and an unchanged one never', async () => {
    const w = world({
      visibility: sees(['ann@example.com']),
      devices: [box],
      policy: empty,
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(writes(w.calls)).toBe(1);
    expect(w.state.policy).toEqual(granted);

    w.calls.length = 0;
    await syncOnce(w.env, w.fetch, w.log);
    expect(writes(w.calls)).toBe(0);
  });

  it('treats a key-order difference as unchanged', async () => {
    const reordered = {
      ssh: granted.ssh,
      acls: granted.acls,
      hosts: granted.hosts,
      tagOwners: granted.tagOwners,
    };
    const w = world({
      visibility: sees(['ann@example.com']),
      devices: [box],
      policy: reordered,
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(writes(w.calls)).toBe(0);
  });

  it.each([
    ['the visibility file', 'visibility file'],
    ['the device list', '/devices'],
    ['the node list', '/v1/node'],
    ['the policy read', 'GET /api/v2/tailnet/-/acl'],
  ])('writes nothing and logs one line when %s fails or is missing, then converges once it is back', async (_name, down) => {
    const w = world({
      visibility: sees(['ann@example.com']),
      devices: [box],
      policy: empty,
      down,
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(writes(w.calls)).toBe(0);
    expect(w.lines).toHaveLength(1);
    expect(w.state.policy).toEqual(empty);

    delete w.state.down;
    w.publish();
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.state.policy).toEqual(granted);
  });

  it('writes nothing when the visibility file has an unexpected shape or the guard refuses', async () => {
    const outside: Device = { ...box, addresses: ['10.0.0.1'] };
    for (const [visibility, device] of [
      [{ machines: 'x' } as unknown as Visibility, box],
      [{ ...sees(['ann@example.com']), accounts: [] }, box],
      [sees(['ann@example.com']), outside],
    ] as const) {
      const w = world({ visibility, devices: [device], policy: empty });
      await syncOnce(w.env, w.fetch, w.log);
      expect(writes(w.calls)).toBe(0);
      expect(w.lines).toHaveLength(1);
    }
  });

  it("still revokes grants and deletes a blocked account's device when one viewer has an odd e-mail", async () => {
    const w = world({
      visibility: sees(['admin@localhost']),
      devices: [box],
      nodes: [laptop('8', EVE, 'eve@example.com')],
      policy: granted,
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.state.policy).toEqual(empty);
    expect(w.calls).toContain('DELETE /api/v1/node/8');
  });

  /** The world's API, except that a policy write ends in `post`. */
  const posting =
    (w: ReturnType<typeof world>, post: () => Promise<Response>) =>
    async (input: string | URL | Request, init?: RequestInit) =>
      init?.method === 'POST' ? post() : w.fetch(input, init);

  it('logs a refused write with its status and body, and still deletes blocked nodes', async () => {
    const w = world({
      visibility: sees(['ann@example.com']),
      devices: [box],
      nodes: [laptop('8', EVE, 'eve@example.com')],
      policy: empty,
    });
    const refuse = async () => new Response('bad policy', { status: 400 });
    await syncOnce(w.env, posting(w, refuse), w.log);
    expect(w.lines).toEqual([
      'policy write rejected: /v2/tailnet/-/acl answered 400 bad policy',
      expect.stringContaining('device 8 of eve@example.com removed'),
    ]);
    expect(w.calls).toContain('DELETE /api/v1/node/8');
  });

  it.each([
    [
      'is lost',
      async () => {
        throw new Error('timed out');
      },
    ],
    [
      'is a gateway error',
      async () => new Response('gateway timeout', { status: 504 }),
    ],
  ])('logs the grants as unconfirmed when a write is applied but its answer %s', async (_name, answer) => {
    const w = world({
      visibility: sees(['bob@example.com']),
      devices: [box],
      policy: granted,
    });
    const apply = async () => {
      w.state.policy = {
        ...granted,
        acls: [{ ...granted.acls[0], src: ['bob@example.com'] }],
        ssh: [{ ...granted.ssh[0], src: ['bob@example.com'] }],
      };
      return answer();
    };
    await syncOnce(w.env, posting(w, apply), w.log);
    await syncOnce(w.env, posting(w, apply), w.log);
    expect(w.lines[0]).toMatch(/^policy write unconfirmed: /);
    expect(w.lines.slice(1).map((line) => JSON.parse(line))).toEqual([
      {
        event: 'grant_added',
        account: 'bob@example.com',
        machine: 'box',
        time: expect.any(String),
        unconfirmed: true,
      },
      {
        event: 'grant_removed',
        account: 'ann@example.com',
        machine: 'box',
        time: expect.any(String),
        unconfirmed: true,
      },
    ]);
  });

  it('deletes the devices of accounts that are not active, and logs a failed delete', async () => {
    const local = { name: 'local', email: 'local@example.com' };
    const w = world({
      visibility: sees([]),
      devices: [box],
      nodes: [
        laptop('8', EVE, 'eve@example.com'),
        { ...laptop('9', EVE, 'eve@example.com'), tags: ['tag:bb-machine'] },
        laptop('10', ANN, 'Ann@example.com'),
        { ...laptop('11', EVE, 'local@example.com'), user: local },
      ],
      policy: empty,
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.calls.filter((call) => call.startsWith('DELETE'))).toEqual([
      'DELETE /api/v1/node/8',
    ]);

    w.state.deleteFails = true;
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.lines).toEqual([
      'device 8 of eve@example.com removed: its account is not active or has another e-mail',
      'node delete failed for eve@example.com (8): /v1/node/8 answered 500 nope',
    ]);
  });

  it.each([
    [
      'its account changed the e-mail and was then blocked',
      sees([]),
      laptop('8', EVE, 'eve@example.com'),
    ],
    [
      'another account took its e-mail',
      sees(['ann@example.com']),
      laptop('8', EVE, 'ann@example.com'),
    ],
    [
      'its account has another e-mail now, so a rule for the old one could mean someone else',
      sees(['ann@example.com']),
      laptop('8', ANN, 'ann-before@example.com'),
    ],
  ])('deletes a device when %s', async (_name, visibility, node) => {
    const w = world({
      visibility,
      devices: [box],
      nodes: [node],
      policy: empty,
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.calls).toContain('DELETE /api/v1/node/8');
  });

  it('logs one JSON line per added and removed grant on a write, and none without one', async () => {
    const w = world({
      visibility: sees(['ann@example.com']),
      devices: [box],
      policy: empty,
    });
    await syncOnce(w.env, w.fetch, w.log);
    await syncOnce(w.env, w.fetch, w.log);
    w.state.visibility = sees(['bob@example.com']);
    w.publish();
    await syncOnce(w.env, w.fetch, w.log);
    const events = w.lines.map(
      (line) => JSON.parse(line) as Record<string, string>,
    );
    expect(
      events.map(({ event, account, machine }) => [event, account, machine]),
    ).toEqual([
      ['grant_added', 'ann@example.com', 'box'],
      ['grant_added', 'bob@example.com', 'box'],
      ['grant_removed', 'ann@example.com', 'box'],
    ]);
    for (const { time } of events)
      expect(new Date(time ?? '').toISOString()).toBe(time);
  });

  it('writes nothing when the device answer has no device list', async () => {
    const w = world({
      visibility: sees(['ann@example.com']),
      devices: undefined as unknown as Device[],
      policy: granted,
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(writes(w.calls)).toBe(0);
    expect(w.lines).toHaveLength(1);
  });

  it('still audits and deletes nodes when a live rule has no source or destination', async () => {
    const w = world({
      visibility: sees(['ann@example.com']),
      devices: [box],
      nodes: [laptop('8', EVE, 'eve@example.com')],
      policy: { acls: [{ action: 'accept' }] },
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.state.policy).toEqual(granted);
    expect(w.lines).toEqual([
      expect.stringContaining('"grant_added"'),
      expect.stringContaining('device 8 of eve@example.com removed'),
    ]);
    expect(w.calls).toContain('DELETE /api/v1/node/8');
  });
});

describe('syncLoop', () => {
  it('never restores revoked access when an earlier cycle stalls', async () => {
    const w = world({
      visibility: sees(['ann@example.com']),
      devices: [box],
      policy: empty,
    });
    // The API never answers the first device request, so only a timeout ends it.
    const timeout = vi.spyOn(AbortSignal, 'timeout').mockImplementation(() => {
      const controller = new AbortController();
      setTimeout(() => controller.abort(new Error('timed out')), 5);
      return controller.signal;
    });
    let stalled = false;
    const fetch = ((input: string, init?: RequestInit) => {
      if (stalled || !input.endsWith('/devices')) return w.fetch(input, init);
      stalled = true;
      return new Promise((_resolve, reject) => {
        init?.signal?.addEventListener('abort', () =>
          reject(init.signal?.reason),
        );
      });
    }) as typeof globalThis.fetch;
    let pauses = 0;
    const pause = async () => {
      pauses += 1;
      if (pauses === 1) {
        expect(w.lines).toEqual(['sync skipped, policy unchanged: timed out']);
        w.state.visibility = sees([]);
        w.publish();
      }
      if (pauses === 2) throw new Error('stop');
    };
    try {
      await expect(syncLoop(w.env, fetch, w.log, pause)).rejects.toThrow(
        'stop',
      );
    } finally {
      timeout.mockRestore();
    }
    expect(w.state.policy).toEqual(empty);
  });
});
