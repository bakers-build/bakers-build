import { EventEmitter } from 'node:events';
import type { ProcessProbe } from '@bakers-build/core';
import { describe, expect, it } from 'vitest';
import { type SuperviseDeps, superviseFrpc } from '../src/supervise.js';

class FakeChild extends EventEmitter {
  signals: string[] = [];
  constructor(readonly pid: number) {
    super();
  }
  kill(signal: string) {
    this.signals.push(signal);
    return true;
  }
  exit() {
    this.emit('exit', 0, null);
  }
}

function harness(
  opts: {
    stalePid?: number;
    staleCmdline?: string;
    /** What a signal to the leftover does; default: it dies. */
    onKill?: () => void;
  } = {},
) {
  let clock = 0;
  let nextPid = 100;
  const timers: { at: number; fn: () => void; id: number }[] = [];
  const children: FakeChild[] = [];
  const files = new Map<string, string>();
  const events: string[] = [];
  const warnings: string[] = [];
  let staleCmdline = opts.staleCmdline;
  const probe: ProcessProbe = {
    identityOf: (pid) =>
      pid === opts.stalePid && staleCmdline !== undefined
        ? {
            argv: [staleCmdline],
            exe: '',
            uid: 1,
            startTime: null,
            bootId: '',
          }
        : undefined,
    send: (pid, signal) => {
      events.push(`${pid}:${signal}`);
      if (opts.onKill) opts.onKill();
      else staleCmdline = undefined;
    },
  };
  if (opts.stalePid) files.set('/d/frpc.pid', String(opts.stalePid));
  const deps: SuperviseDeps = {
    spawn: (binary, args) => {
      expect(binary).toBe('/bin/frpc');
      expect(args).toEqual(['-c', '/d/frpc.json']);
      const child = new FakeChild(nextPid++);
      children.push(child);
      events.push('spawn');
      return child;
    },
    now: () => clock,
    setTimer: (fn, ms) => {
      const id = timers.length + 1;
      timers.push({ at: clock + ms, fn, id });
      return id;
    },
    clearTimer: (id) => {
      const i = timers.findIndex((t) => t.id === id);
      if (i >= 0) timers.splice(i, 1);
    },
    readFile: (path) => files.get(path),
    writeFile: (path, data) => void files.set(path, data),
    removeFile: (path) => void files.delete(path),
    probe,
  };
  /** Advance the clock, firing due timers in order. */
  const advance = (ms: number) => {
    const until = clock + ms;
    for (;;) {
      timers.sort((a, b) => a.at - b.at);
      const due = timers[0];
      if (!due || due.at > until) break;
      timers.shift();
      clock = due.at;
      due.fn();
    }
    clock = until;
  };
  const sup = () =>
    superviseFrpc({
      binary: '/bin/frpc',
      config: '/d/frpc.json',
      dir: '/d',
      logger: {
        info() {},
        warn: (_obj, msg) => void warnings.push(String(msg)),
      },
      deps,
    });
  return { children, files, events, warnings, advance, sup };
}

describe('superviseFrpc', () => {
  it('starts frpc and records its pid', async () => {
    const h = harness();
    await h.sup();
    expect(h.children).toHaveLength(1);
    expect(h.files.get('/d/frpc.pid')).toBe('100');
  });

  it('restarts an exited frpc with a doubling backoff capped at 30 s', async () => {
    const h = harness();
    await h.sup();
    const waits: number[] = [];
    for (let i = 0; i < 7; i++) {
      h.children.at(-1)?.exit();
      const before = h.children.length;
      let waited = 0;
      while (h.children.length === before) {
        h.advance(500);
        waited += 500;
      }
      waits.push(waited);
    }
    expect(waits).toEqual([1000, 2000, 4000, 8000, 16000, 30000, 30000]);
    expect(h.files.get('/d/frpc.pid')).toBe(String(h.children.at(-1)?.pid));
  });

  it('resets the backoff after 10 minutes up', async () => {
    const h = harness();
    await h.sup();
    h.children.at(-1)?.exit();
    h.advance(1000);
    h.children.at(-1)?.exit();
    h.advance(2000);
    h.advance(10 * 60_000);
    h.children.at(-1)?.exit();
    h.advance(999);
    expect(h.children).toHaveLength(3);
    h.advance(1);
    expect(h.children).toHaveLength(4);
  });

  it('stop sends SIGTERM, then SIGKILL after 5 s, and restarts nothing', async () => {
    const h = harness();
    const s = await h.sup();
    const child = h.children[0] as FakeChild;
    const stopped = s.stop();
    expect(child.signals).toEqual(['SIGTERM']);
    h.advance(5000);
    expect(child.signals).toEqual(['SIGTERM', 'SIGKILL']);
    child.exit();
    await stopped;
    h.advance(60_000);
    expect(h.children).toHaveLength(1);
    expect(h.files.has('/d/frpc.pid')).toBe(false);
  });

  it('a child that fails to launch is retried like an exit, and stop does not hang', async () => {
    const h = harness();
    const s = await h.sup();
    h.children[0]?.emit('error', new Error('spawn EACCES'));
    h.advance(1000);
    expect(h.children).toHaveLength(2);
    h.children[1]?.emit('error', new Error('spawn EACCES'));
    await s.stop();
    h.advance(60_000);
    expect(h.children).toHaveLength(2);
  });

  it('stop resolves when the running child fails instead of exiting', async () => {
    const h = harness();
    const s = await h.sup();
    const stopped = s.stop();
    h.children[0]?.emit('error', new Error('kill ESRCH'));
    await stopped;
  });

  it('stop during a backoff wait starts nothing', async () => {
    const h = harness();
    const s = await h.sup();
    h.children[0]?.exit();
    await s.stop();
    h.advance(60_000);
    expect(h.children).toHaveLength(1);
  });

  const LEFTOVER = { stalePid: 42, staleCmdline: '/bin/frpc -c /d/frpc.json' };

  it("kills a crashed runner's frpc at once, before the new one starts", async () => {
    const h = harness(LEFTOVER);
    await h.sup();
    expect(h.events).toEqual(['42:SIGKILL', 'spawn']);
    expect(h.warnings).toEqual([]);
  });

  it('leaves a reused pid alone', async () => {
    const h = harness({ stalePid: 42, staleCmdline: '/usr/bin/vim notes' });
    await h.sup();
    expect(h.events).toEqual(['spawn']);
  });

  it.each([
    [
      'refuses the signal',
      () => {
        throw new Error('EPERM');
      },
    ],
    ['survives it', () => {}],
  ])('warns and still starts frpc when the leftover %s', async (_how, onKill) => {
    const h = harness({ ...LEFTOVER, onKill });
    await h.sup();
    expect(h.events).toEqual(['42:SIGKILL', 'spawn']);
    expect(h.warnings).toEqual([
      expect.stringContaining('leftover frpc (pid 42)'),
    ]);
  });
});
