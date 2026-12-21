import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import type { Device, Policy, Visibility } from '../src/policy.js';
import { type Env, syncOnce } from '../src/sync.js';

const box: Device = {
  id: '7',
  name: 'bb-box',
  user: 'bot@example.com',
  addresses: ['100.64.0.7'],
  tags: ['tag:bb-machine'],
};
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
  policy: unknown;
  down?: string;
  deleteFails?: boolean;
}) {
  const env: Env = {
    VISIBILITY_FILE: join(
      mkdtempSync(join(tmpdir(), 'tailnet-sync-')),
      'machine-visibility.json',
    ),
    VPN_API_URL: 'https://vpn.test',
    VPN_API_KEY: 'vpn-key',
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
  machines: [{ machine_id: 'box', viewers }],
  blocked: [],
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
      [sees(['ann@example.com']), outside],
    ] as const) {
      const w = world({ visibility, devices: [device], policy: empty });
      await syncOnce(w.env, w.fetch, w.log);
      expect(writes(w.calls)).toBe(0);
      expect(w.lines).toHaveLength(1);
    }
  });

  it('still revokes grants and deletes blocked nodes when one viewer has an odd e-mail', async () => {
    const laptop: Device = {
      id: '8',
      name: 'laptop',
      user: 'eve@example.com',
      addresses: ['100.64.0.8'],
    };
    const w = world({
      visibility: {
        ...sees(['admin@localhost']),
        blocked: ['eve@example.com'],
      },
      devices: [box, laptop],
      policy: granted,
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.state.policy).toEqual(empty);
    expect(w.calls).toContain('DELETE /api/v2/device/8');
  });

  it('logs a rejected write with its status and body', async () => {
    const w = world({
      visibility: sees(['ann@example.com']),
      devices: [box],
      policy: empty,
      down: 'POST /api/v2/tailnet/-/acl',
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.lines).toEqual(['policy write rejected: 500 down']);
  });

  it('deletes only the untagged nodes of blocked accounts, and logs a failed delete', async () => {
    const nodes: Device[] = [
      box,
      {
        id: '8',
        name: 'laptop',
        user: 'Eve@example.com',
        addresses: ['100.64.0.8'],
      },
      {
        id: '9',
        name: 'bb-evebox',
        user: 'eve@example.com',
        addresses: ['100.64.0.9'],
        tags: ['tag:bb-machine'],
      },
      {
        id: '10',
        name: 'phone',
        user: 'ann@example.com',
        addresses: ['100.64.0.10'],
      },
    ];
    const w = world({
      visibility: { ...sees([]), blocked: ['eve@example.com'] },
      devices: nodes,
      policy: empty,
    });
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.calls.filter((call) => call.startsWith('DELETE'))).toEqual([
      'DELETE /api/v2/device/8',
    ]);

    w.state.deleteFails = true;
    await syncOnce(w.env, w.fetch, w.log);
    expect(w.lines).toEqual([
      'node delete failed for Eve@example.com (8): 500',
    ]);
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
});
