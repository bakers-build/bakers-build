import { EventEmitter } from 'node:events';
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

function harness(opts: { stalePid?: number; staleCmdline?: string } = {}) {
  let clock = 0;
  let nextPid = 100;
  const timers: { at: number; fn: () => void; id: number }[] = [];
  const children: FakeChild[] = [];
  const files = new Map<string, string>();
  const killed: string[] = [];
  if (opts.stalePid) files.set('/d/frpc.pid', String(opts.stalePid));
  const deps: SuperviseDeps = {
    spawn: (binary, args) => {
      expect(binary).toBe('/bin/frpc');
      expect(args).toEqual(['-c', '/d/frpc.json']);
      const child = new FakeChild(nextPid++);
      children.push(child);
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
    cmdline: (pid) => (pid === opts.stalePid ? opts.staleCmdline : undefined),
    kill: (pid, signal) => void killed.push(`${pid}:${signal}`),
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
      logger: { info() {}, warn() {}, error() {} },
      deps,
    });
  return { children, files, killed, advance, sup };
}

describe('superviseFrpc', () => {
  it('starts frpc and records its pid', () => {
    const h = harness();
    h.sup();
    expect(h.children).toHaveLength(1);
    expect(h.files.get('/d/frpc.pid')).toBe('100');
  });

  it('restarts an exited frpc with a doubling backoff capped at 30 s', () => {
    const h = harness();
    h.sup();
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

  it('resets the backoff after 10 minutes up', () => {
    const h = harness();
    h.sup();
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
    const s = h.sup();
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
    const s = h.sup();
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
    const s = h.sup();
    const stopped = s.stop();
    h.children[0]?.emit('error', new Error('kill ESRCH'));
    await stopped;
  });

  it('stop during a backoff wait starts nothing', async () => {
    const h = harness();
    const s = h.sup();
    h.children[0]?.exit();
    await s.stop();
    h.advance(60_000);
    expect(h.children).toHaveLength(1);
  });

  it("kills a crashed runner's frpc only when its cmdline names our config", () => {
    const ours = harness({
      stalePid: 42,
      staleCmdline: '/bin/frpc\0-c\0/d/frpc.json\0',
    });
    ours.sup();
    expect(ours.killed).toEqual(['42:SIGKILL']);

    const reused = harness({
      stalePid: 42,
      staleCmdline: '/usr/bin/vim\0notes\0',
    });
    reused.sup();
    expect(reused.killed).toEqual([]);
  });
});
