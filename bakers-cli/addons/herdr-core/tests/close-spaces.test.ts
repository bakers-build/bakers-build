import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  realpathSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { HerdrCoreExecutor } from '../src/index.js';

interface Request {
  id: number;
  method: string;
  params: Record<string, unknown>;
}

/** One `terminal.list` row; `cwd` is where its program is now, null once finished. */
const terminal = (
  address: string,
  cwd: string | null,
  labels: Record<string, string> = {},
  startedIn = '/elsewhere',
) => ({
  address,
  name: null,
  state: cwd === null ? 'finished' : 'live',
  cwd: startedIn,
  foreground: cwd === null ? null : { pid: 1, name: 'sh', argv: ['sh'], cwd },
  labels,
});

const pane = (address: string) => ({
  id: `p-${address}`,
  type: 'block',
  content: { terminal: address },
});

const space = (id: string, ...addresses: string[]) => ({
  id,
  name: '',
  folder: '',
  tabs: [
    {
      id: `${id}-tab`,
      name: '',
      root: {
        id: `${id}-tab`,
        type: 'row',
        children: addresses.map(pane),
      },
    },
  ],
});

/**
 * A herdr-core behind `hc connect --json`: one versioned `herdr-app` document
 * and its terminals. `failures` maps a method to the error kind it answers,
 * `beforeSet` runs ahead of each write, as another client would.
 */
function fakeCore(opts: {
  value?: unknown;
  terminals?: Array<ReturnType<typeof terminal>>;
  failures?: Record<string, string>;
  failKill?: Record<string, string>;
  beforeSet?: (core: { value: unknown; version: number }) => void;
}) {
  const core = { value: opts.value ?? null, version: opts.value ? 7 : 0 };
  const requests: Request[] = [];
  const commands: string[][] = [];
  const answer = ({ method, params }: Request): object => {
    const fail = (kind: string) => ({
      error: { code: -32000, message: `${method} says no`, data: { kind } },
    });
    const failure = opts.failures?.[method];
    if (failure) return fail(failure);
    if (method === 'doc.get')
      return { result: { value: core.value, version: core.version } };
    if (method === 'terminal.list')
      return { result: { terminals: opts.terminals ?? [] } };
    if (method === 'doc.set') {
      opts.beforeSet?.(core);
      if (params.version !== core.version) return fail('conflict');
      core.value = params.value;
      core.version++;
      return { result: { version: core.version } };
    }
    if (method === 'terminal.kill') {
      const kind = opts.failKill?.[params.terminal as string];
      return kind ? fail(kind) : { result: {} };
    }
    return fail('unknown_method');
  };
  const hc = async (args: string[], input?: string): Promise<string> => {
    commands.push(args);
    const request = JSON.parse(input ?? '') as Request;
    requests.push(request);
    return `${JSON.stringify({ jsonrpc: '2.0', id: request.id, ...answer(request) })}\n`;
  };
  const executor = new HerdrCoreExecutor({}, hc);
  return {
    core,
    commands,
    methods: () => requests.map((r) => r.method),
    killed: () =>
      requests
        .filter((r) => r.method === 'terminal.kill')
        .map((r) => r.params.terminal)
        .sort(),
    spaceIds: () =>
      (core.value as { spaces: Array<{ id: string }> }).spaces.map((s) => s.id),
    close: (path: string) => executor.beforeWorktreeRemoval(path),
  };
}

let root: string;
let wt: string;

beforeEach(() => {
  root = realpathSync(mkdtempSync(join(tmpdir(), 'bakers-close-spaces-')));
  wt = join(root, 'wt');
  mkdirSync(join(wt, 'web'), { recursive: true });
  mkdirSync(join(root, 'wt-2'));
});

afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllEnvs();
  rmSync(root, { recursive: true, force: true });
});

describe('HerdrCoreExecutor.beforeWorktreeRemoval', () => {
  it('closes the space in the worktree, then ends its terminals', async () => {
    const hc = fakeCore({
      value: { spaces: [space('a', 't1', 't2'), space('b', 't3')] },
      terminals: [
        terminal('t1', wt),
        terminal('t2', '/elsewhere'),
        terminal('t3', root),
      ],
    });
    await hc.close(wt);

    expect(hc.spaceIds()).toEqual(['b']);
    expect(hc.killed()).toEqual(['t1', 't2']);
    expect(hc.methods().slice(0, 3)).toEqual([
      'doc.get',
      'terminal.list',
      'doc.set',
    ]);
  });

  it.each([
    ['below it', () => [wt, join(wt, 'web')]],
    ['written with a trailing slash', () => [`${wt}/`, `${wt}/`]],
    [
      'recorded through a symlink',
      () => {
        symlinkSync(wt, join(root, 'link'));
        return [join(root, 'link'), wt];
      },
    ],
    [
      'reached through a symlink',
      () => {
        symlinkSync(wt, join(root, 'link'));
        return [wt, join(root, 'link', 'web')];
      },
    ],
    [
      'written with ~',
      () => {
        vi.stubEnv('HOME', root);
        expect(homedir()).toBe(root);
        return [wt, '~/wt'];
      },
    ],
    ['already gone', () => [join(root, 'gone'), join(root, 'gone', 'web')]],
  ])('closes a space whose folder is the worktree, %s', async (_, paths) => {
    const [worktree, folder] = paths() as [string, string];
    const hc = fakeCore({
      value: { spaces: [space('a', 't1')] },
      terminals: [terminal('t1', folder)],
    });
    await hc.close(worktree);
    expect(hc.spaceIds()).toEqual([]);
    expect(hc.killed()).toEqual(['t1']);
  });

  it('goes by the first live terminal, else by where the first finished one started', async () => {
    const hc = fakeCore({
      value: {
        spaces: [
          space('live', 't1', 't2'),
          space('finished', 't3'),
          space('moved-away', 't4', 't5'),
        ],
      },
      terminals: [
        terminal('t1', null, {}, root),
        terminal('t2', wt),
        terminal('t3', null, {}, wt),
        terminal('t4', root, {}, wt),
        terminal('t5', wt),
      ],
    });
    await hc.close(wt);
    expect(hc.spaceIds()).toEqual(['moved-away']);
  });

  it.each([
    ['not listed', () => []],
    ['listed at the same path', () => [terminal('mac/t1', wt)]],
  ])('keeps a space whose first terminal is on another machine, %s', async (_, remote) => {
    const hc = fakeCore({
      value: { spaces: [space('a', 'mac/t1', 't2', 't5')] },
      terminals: [...remote(), terminal('t2', wt), terminal('t5', root)],
    });
    await hc.close(wt);
    expect(hc.methods()).not.toContain('doc.set');
    expect(hc.killed()).toEqual([]);
  });

  it('closes the spaces of six worktrees removed at the same time', async () => {
    const names = ['1', '2', '3', '4', '5', '6'];
    const hc = fakeCore({
      value: { spaces: names.map((n) => space(n, `t${n}`)) },
      terminals: names.map((n) => terminal(`t${n}`, join(root, n))),
    });
    await Promise.all(names.map((n) => hc.close(join(root, n))));
    expect(hc.spaceIds()).toEqual([]);
    expect(hc.killed()).toEqual(['t1', 't2', 't3', 't4', 't5', 't6']);
  });

  it('still closes the next worktree after a failed close', async () => {
    const hc = fakeCore({
      value: { spaces: [space('a', 't1'), space('b', 't2')] },
      terminals: [terminal('t1', wt), terminal('t2', join(root, 'wt-2'))],
      failKill: { t1: 'unavailable' },
    });
    const closes = await Promise.allSettled([
      hc.close(wt),
      hc.close(join(root, 'wt-2')),
    ]);
    expect(closes.map((c) => c.status)).toEqual(['rejected', 'fulfilled']);
    expect(hc.spaceIds()).toEqual([]);
  });

  it('closes a space of finished terminals without ending any', async () => {
    const hc = fakeCore({
      value: { spaces: [space('a', 't1')] },
      terminals: [terminal('t1', null, {}, wt)],
    });
    await hc.close(wt);
    expect(hc.spaceIds()).toEqual([]);
    expect(hc.killed()).toEqual([]);
  });

  it('keeps every other space, and a field it does not know', async () => {
    const others = [
      space('checkout', 't2'),
      space('sibling', 't3'),
      space('remote', 'mac/t1'),
      space('empty'),
    ];
    const hc = fakeCore({
      value: {
        theme: 'dark',
        spaces: [space('a', 't1'), ...others.map((s) => ({ ...s, color: 1 }))],
      },
      terminals: [
        terminal('t1', wt),
        terminal('t2', root),
        terminal('t3', join(root, 'wt-2')),
      ],
    });
    await hc.close(wt);
    expect(hc.core.value).toEqual({
      theme: 'dark',
      spaces: others.map((s) => ({ ...s, color: 1 })),
    });
    expect(hc.killed()).toEqual(['t1']);
  });

  it('ends floating and labelled terminals too, but none shown elsewhere or on another machine', async () => {
    const closing = space('a', 't1', 'mac/t9');
    const hc = fakeCore({
      value: {
        spaces: [
          {
            ...closing,
            tabs: [
              {
                // As a core that sorts keys stores it: the float is not the first terminal.
                floating: [{ pane: pane('t2') }],
                id: 'tab',
                root: {
                  ...closing.tabs[0]?.root,
                  floating: [{ id: 'f', content: { terminal: 't3' } }],
                },
              },
            ],
          },
          space('b', 't4'),
        ],
      },
      terminals: [
        terminal('t1', wt),
        terminal('t2', root),
        terminal('t3', root),
        terminal('t4', root, { 'herdr.space': 'a' }),
        terminal('t5', root, { 'herdr.space': 'a' }),
        terminal('t6', wt, { 'herdr.space': 'b' }),
        terminal('t7', wt),
      ],
    });
    await hc.close(wt);
    expect(hc.spaceIds()).toEqual(['b']);
    expect(hc.killed()).toEqual(['t1', 't2', 't3', 't5']);
  });

  it('ends only what a space without an id shows', async () => {
    const hc = fakeCore({
      value: { spaces: [{ tabs: [{ root: pane('t1') }] }] },
      terminals: [terminal('t1', wt), terminal('t2', root)],
    });
    await hc.close(wt);
    expect(hc.killed()).toEqual(['t1']);
  });

  it.each([
    ['no document', {}],
    ['no matching space', { value: { spaces: [space('a', 't1')] } }],
    ['an hc without documents', { failures: { 'doc.get': 'unknown_method' } }],
  ])('writes and ends nothing with %s', async (_, opts) => {
    const hc = fakeCore({ terminals: [terminal('t1', root)], ...opts });
    await expect(hc.close(wt)).resolves.toBeUndefined();
    expect(hc.methods()).not.toContain('doc.set');
    expect(hc.killed()).toEqual([]);
  });

  it('asks only hc, never the desktop app', async () => {
    const hc = fakeCore({
      value: { spaces: [space('a', 't1')] },
      terminals: [terminal('t1', wt)],
    });
    await hc.close(wt);
    expect(new Set(hc.commands.map((c) => c.join(' ')))).toEqual(
      new Set(['connect --json']),
    );
    expect(existsSync(wt)).toBe(true);
  });

  it('ends nothing when the write fails', async () => {
    const hc = fakeCore({
      value: { spaces: [space('a', 't1')] },
      terminals: [terminal('t1', wt)],
      failures: { 'doc.set': 'internal' },
    });
    await expect(hc.close(wt)).rejects.toThrow(/doc\.set.*internal/);
    expect(hc.killed()).toEqual([]);
  });

  it('reads the spaces again when another client wrote first', async () => {
    let writes = 0;
    const hc = fakeCore({
      value: { spaces: [space('a', 't1')] },
      terminals: [terminal('t1', wt), terminal('t2', root)],
      beforeSet: (core) => {
        if (writes++) return;
        core.version++;
        core.value = { spaces: [space('a', 't1'), space('new', 't2')] };
      },
    });
    await hc.close(wt);
    expect(hc.spaceIds()).toEqual(['new']);
    expect(hc.killed()).toEqual(['t1']);
  });

  it('gives up at the third conflict and ends nothing', async () => {
    const hc = fakeCore({
      value: { spaces: [space('a', 't1')] },
      terminals: [terminal('t1', wt)],
      failures: { 'doc.set': 'conflict' },
    });
    await expect(hc.close(wt)).rejects.toThrow(/conflict/);
    expect(hc.methods().filter((m) => m === 'doc.set')).toHaveLength(3);
    expect(hc.killed()).toEqual([]);
  });

  it('ends the other terminals when one fails, and names that one', async () => {
    const hc = fakeCore({
      value: { spaces: [space('a', 't1', 't2', 't3')] },
      terminals: ['t1', 't2', 't3'].map((t) => terminal(t, wt)),
      failKill: { t1: 'unavailable', t2: 'not_found' },
    });
    const closed = hc.close(wt);
    await expect(closed).rejects.toThrow(/t1 .*unavailable/);
    await expect(closed).rejects.not.toThrow(/t2/);
    expect(hc.killed()).toEqual(['t1', 't2', 't3']);
  });

  it('cuts off an hc that hangs', async () => {
    const bin = join(root, 'bin');
    mkdirSync(bin);
    writeFileSync(join(bin, 'hc'), '#!/bin/sh\nexec sleep 60\n');
    chmodSync(join(bin, 'hc'), 0o755);
    vi.stubEnv('PATH', `${bin}:${process.env.PATH}`);
    const timeout = AbortSignal.timeout.bind(AbortSignal);
    const limit = vi
      .spyOn(AbortSignal, 'timeout')
      .mockImplementation(() => timeout(50));

    await expect(
      new HerdrCoreExecutor({}).beforeWorktreeRemoval(wt),
    ).rejects.toThrow(/longer than 30 s/);
    expect(limit).toHaveBeenCalledWith(30_000);
  });
});
