import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { describe, expect, it, vi } from 'vitest';
import {
  alive,
  defaultProcProbe,
  defaultRunProcessProbe,
  findRunProcesses,
  killRunProcesses,
  type ProcessIdentity,
  type ProcessProbe,
  type ProcProbe,
  processIdentity,
  type RunProcessProbe,
  signalVerifiedProcess,
  startTimeOf,
  stopOwned,
  verifyConductorProcess,
} from '../../src/core/proc.js';

/**
 * A pid is never signalled unverified.
 *
 * `last_pid` is the *last known* pid, not a liveness signal: the process may
 * have exited minutes ago and the number may since have been recycled by an
 * unrelated program — an editor, a database, another agent's shell. Signalling
 * it blind would eventually kill something that merely inherited the number.
 *
 * BB-450 D1: the proof is no longer the process's working directory (that
 * compared a process attribute against a config attribute and only coincided
 * over a herdr spawn). The proof is now process identity: the pid is alive,
 * its command line identifies a bakers-conductor foreground loop, it belongs to
 * the same OS user as the caller, and the record's `host_key` names this
 * machine.
 *
 * Every test here runs behind an injected probe. Nothing in this file may send
 * a real signal or read a real /proc — a test suite that kills processes on the
 * developer's machine is not a test suite.
 */
describe('signalVerifiedProcess', () => {
  const HOST = 'cw-dev-box';
  const CONDUCTOR_CMDLINE =
    'node /usr/local/bin/bakers runner start --foreground --no-update-check';

  it('signals a live pid whose command line identifies a bakers conductor, owned by this user, on this host', () => {
    const probe = fakeProbe({
      4242: { cmdline: CONDUCTOR_CMDLINE, uid: process.getuid?.() ?? 0 },
    });

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(true);
    expect(probe.sent).toEqual([[4242, 'SIGTERM']]);
  });

  it.each([
    'node /usr/local/bin/bakers runner start --foreground --no-update-check',
    'node /usr/local/bin/bakers --runner review runner start --foreground',
    'node /usr/local/bin/bakers conductor start --foreground --no-update-check',
  ])('signals a runner started by any CLI generation: %s', (cmdline) => {
    const probe = fakeProbe({
      4242: { cmdline, uid: process.getuid?.() ?? 0 },
    });

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(true);
    expect(probe.sent).toEqual([[4242, 'SIGTERM']]);
  });

  it('does NOT signal a process started with the removed oven alias', () => {
    const probe = fakeProbe({
      4242: {
        cmdline: 'node /usr/local/bin/bakers oven start --foreground',
        uid: process.getuid?.() ?? 0,
      },
    });

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(false);
    expect(probe.sent).toEqual([]);
  });

  it('does NOT signal when there is no pid on record', () => {
    const probe = fakeProbe({
      4242: { cmdline: CONDUCTOR_CMDLINE, uid: process.getuid?.() ?? 0 },
    });

    const outcome = signalVerifiedProcess({
      pid: undefined,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(false);
    expect(probe.sent).toEqual([]);
    if (!outcome.ok) {
      expect(outcome.reason).toBe('no-pid');
      expect(outcome.message).toContain('started in a way that records one');
    }
  });

  it("does NOT signal a conductor whose host_key is not this machine's, before any signal is attempted", () => {
    const probe = fakeProbe({
      4242: { cmdline: CONDUCTOR_CMDLINE, uid: process.getuid?.() ?? 0 },
    });

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: 'someone-elses-box',
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(false);
    expect(probe.sent).toEqual([]);
    if (!outcome.ok) {
      expect(outcome.reason).toBe('host-mismatch');
      expect(outcome.message).toContain('someone-elses-box');
      expect(outcome.message).toContain(HOST);
    }
  });

  it('refuses a record with no host_key at all — never a free pass', () => {
    const probe = fakeProbe({
      4242: { cmdline: CONDUCTOR_CMDLINE, uid: process.getuid?.() ?? 0 },
    });

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: undefined,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(false);
    if (!outcome.ok) expect(outcome.reason).toBe('host-mismatch');
  });

  it('does NOT signal when the process is simply gone', () => {
    const probe = fakeProbe({});

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(false);
    expect(probe.sent).toEqual([]);
    if (!outcome.ok) expect(outcome.reason).toBe('stale-pid');
  });

  it('does NOT signal a live pid whose command line is not a bakers conductor', () => {
    const probe = fakeProbe({
      4242: {
        cmdline: '/usr/bin/some-unrelated-daemon',
        uid: process.getuid?.() ?? 0,
      },
    });

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(false);
    expect(probe.sent).toEqual([]);
    if (!outcome.ok) {
      expect(outcome.reason).toBe('stale-pid');
      expect(outcome.message).toContain('recycled');
    }
  });

  it('does NOT signal a live conductor-shaped pid owned by another user', () => {
    const probe = fakeProbe({
      4242: {
        cmdline: CONDUCTOR_CMDLINE,
        uid: (process.getuid?.() ?? 0) + 1,
      },
    });

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(false);
    expect(probe.sent).toEqual([]);
    if (!outcome.ok) {
      expect(outcome.reason).toBe('stale-pid');
      expect(outcome.message).toContain('does not belong to this user');
    }
  });

  it('degrades with a clear message where process identity cannot be read at all', () => {
    const probe = fakeProbe(
      { 4242: { cmdline: CONDUCTOR_CMDLINE, uid: process.getuid?.() ?? 0 } },
      { supported: false },
    );

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(false);
    expect(probe.sent).toEqual([]);
    if (!outcome.ok) {
      expect(outcome.reason).toBe('unverifiable-platform');
      expect(outcome.message.toLowerCase()).toContain('verify');
    }
  });

  it('carries a failing signal back instead of throwing', () => {
    const probe = fakeProbe({
      4242: { cmdline: CONDUCTOR_CMDLINE, uid: process.getuid?.() ?? 0 },
    });
    probe.throwOnSend = new Error('EPERM: operation not permitted');

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGTERM',
      probe,
    });

    expect(outcome.ok).toBe(false);
    if (!outcome.ok) {
      expect(outcome.reason).toBe('signal-failed');
      expect(outcome.message).toContain('EPERM');
    }
  });

  it('sends whatever signal it is given, so a hard kill uses the same gate', () => {
    const probe = fakeProbe({
      4242: { cmdline: CONDUCTOR_CMDLINE, uid: process.getuid?.() ?? 0 },
    });

    const outcome = signalVerifiedProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      signal: 'SIGKILL',
      probe,
    });

    expect(outcome.ok).toBe(true);
    expect(probe.sent).toEqual([[4242, 'SIGKILL']]);
  });
});

/**
 * R13 (BB-473): `verifyConductorProcess` is the pre-signal half extracted
 * out of `signalVerifiedProcess` — same proof, no `probe.send` call. Proven
 * here as a read-only, no-signal check: it never touches `probe.send`
 * (`fakeProbe.sent` stays empty throughout), and its outcome mirrors
 * `signalVerifiedProcess`'s `reason` for every branch.
 */
describe('verifyConductorProcess', () => {
  const HOST = 'cw-dev-box';
  const CONDUCTOR_CMDLINE =
    'node /usr/local/bin/bakers runner start --foreground --no-update-check';

  it('never calls probe.send — it is read-only', () => {
    const probe = fakeProbe({
      4242: { cmdline: CONDUCTOR_CMDLINE, uid: process.getuid?.() ?? 0 },
    });

    const result = verifyConductorProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      probe,
    });

    expect(result).toEqual({ ok: true, pid: 4242 });
    expect(probe.sent).toEqual([]);
  });

  it('reports no-pid', () => {
    const probe = fakeProbe({});
    const outcome = verifyConductorProcess({
      pid: undefined,
      hostKey: HOST,
      thisHostKey: HOST,
      probe,
    });
    if (!outcome.ok) expect(outcome.reason).toBe('no-pid');
    else expect.fail('expected no-pid');
  });

  it('reports host-mismatch without ever probing the pid', () => {
    const probe = fakeProbe({
      4242: { cmdline: CONDUCTOR_CMDLINE, uid: process.getuid?.() ?? 0 },
    });
    const outcome = verifyConductorProcess({
      pid: 4242,
      hostKey: 'other-host',
      thisHostKey: HOST,
      probe,
    });
    if (!outcome.ok) expect(outcome.reason).toBe('host-mismatch');
    else expect.fail('expected host-mismatch');
  });

  it('reports unverifiable-platform', () => {
    const probe = fakeProbe({}, { supported: false });
    const outcome = verifyConductorProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      probe,
    });
    if (!outcome.ok) expect(outcome.reason).toBe('unverifiable-platform');
    else expect.fail('expected unverifiable-platform');
  });

  it('reports stale-pid for a dead pid', () => {
    const probe = fakeProbe({});
    const outcome = verifyConductorProcess({
      pid: 9999,
      hostKey: HOST,
      thisHostKey: HOST,
      probe,
    });
    if (!outcome.ok) expect(outcome.reason).toBe('stale-pid');
    else expect.fail('expected stale-pid');
  });

  it('reports stale-pid for a recycled pid running something else', () => {
    const probe = fakeProbe({
      4242: {
        cmdline: '/usr/bin/some-other-program',
        uid: process.getuid?.() ?? 0,
      },
    });
    const outcome = verifyConductorProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      probe,
    });
    if (!outcome.ok) expect(outcome.reason).toBe('stale-pid');
    else expect.fail('expected stale-pid');
  });

  it("reports stale-pid when the pid belongs to a different user's process", () => {
    const probe = fakeProbe({
      4242: { cmdline: CONDUCTOR_CMDLINE, uid: (process.getuid?.() ?? 0) + 1 },
    });
    const outcome = verifyConductorProcess({
      pid: 4242,
      hostKey: HOST,
      thisHostKey: HOST,
      probe,
    });
    if (!outcome.ok) expect(outcome.reason).toBe('stale-pid');
    else expect.fail('expected stale-pid');
  });
});

interface FakeProbe extends ProcProbe {
  sent: Array<[number, string]>;
  throwOnSend?: Error;
}

function fakeProbe(
  procs: Record<number, { cmdline: string; uid: number }>,
  opts: { supported?: boolean } = {},
): FakeProbe {
  return {
    supported: opts.supported ?? true,
    sent: [],
    cmdlineOf(pid: number) {
      return procs[pid]?.cmdline;
    },
    uidOf(pid: number) {
      return procs[pid]?.uid;
    },
    send(pid: number, signal: NodeJS.Signals) {
      if (this.throwOnSend) throw this.throwOnSend;
      (this as FakeProbe).sent.push([pid, signal]);
    },
  } as FakeProbe;
}

describe('findRunProcesses', () => {
  const uid = process.getuid?.() ?? 0;
  function probeOf(
    procs: Record<number, { uid?: number; env?: string[]; command?: string }>,
  ) {
    const send = vi.fn();
    const probe: RunProcessProbe = {
      supported: true,
      pids: () => Object.keys(procs).map(Number),
      environOf: (pid) => procs[pid]?.env,
      cmdlineOf: (pid) => procs[pid]?.command,
      uidOf: (pid) => procs[pid]?.uid ?? uid,
      send,
    };
    return { probe, send };
  }

  it('finds the processes of several runs and signals none', () => {
    const { probe, send } = probeOf({
      10: { env: ['BAKERS_RUN_UUID=run-1'] },
      20: { env: ['PATH=/bin', 'BAKERS_RUN_UUID=run-2'] },
      30: { env: ['BAKERS_RUN_UUID=run-3'], command: 'claude run-1' },
      40: { env: ['BAKERS_RUN_UUID=run-1'], uid: uid + 1 },
    });
    expect(findRunProcesses(['run-1', 'run-2'], [], probe)).toEqual({
      supported: true,
      pids: [10, 20],
    });
    expect(send).not.toHaveBeenCalled();
  });

  it('counts an unreadable process only when its command names a given ID', () => {
    const { probe } = probeOf({
      10: { command: 'claude --session-id session-1' },
      20: { command: 'sleep 60' },
      30: {},
      40: { command: 'claude --session-id session-1', uid: uid + 1 },
    });
    expect(findRunProcesses(['run-1'], ['session-1'], probe).pids).toEqual([
      10,
    ]);
    expect(findRunProcesses(['run-1'], [], probe).pids).toEqual([]);
  });

  it('says when the platform cannot tell', () => {
    const { probe } = probeOf({ 10: { env: ['BAKERS_RUN_UUID=run-1'] } });
    expect(
      findRunProcesses(['run-1'], [], { ...probe, supported: false }),
    ).toEqual({ supported: false, pids: [] });
  });
});

describe('killRunProcesses', () => {
  const RUN = '11111111-2222-3333-4444-555555555555';
  function fakeProbe(procs: Record<number, { uid: number; env: string[] }>) {
    const sent: [number, string][] = [];
    const alive = new Set(Object.keys(procs).map(Number));
    const probe: RunProcessProbe = {
      supported: true,
      pids: () => [...alive],
      environOf: (pid) => (alive.has(pid) ? procs[pid]?.env : undefined),
      uidOf: (pid) => procs[pid]?.uid,
      send(pid, signal) {
        sent.push([pid, signal]);
        // 20 ignores TERM; everything else exits on it.
        if (signal === 'SIGKILL' || pid !== 20) alive.delete(pid);
      },
    };
    return { probe, sent };
  }

  it('signals only same-uid processes carrying the run uuid, then kills survivors', async () => {
    const uid = process.getuid?.() ?? 0;
    const { probe, sent } = fakeProbe({
      10: { uid, env: [`BAKERS_RUN_UUID=${RUN}`, 'PATH=/bin'] },
      20: { uid, env: [`BAKERS_RUN_UUID=${RUN}`] },
      30: { uid, env: ['BAKERS_RUN_UUID=other'] },
      40: { uid: uid + 1, env: [`BAKERS_RUN_UUID=${RUN}`] },
      50: { uid, env: [`X_BAKERS_RUN_UUID=${RUN}`] },
    });
    const result = await killRunProcesses(RUN, probe, 0);
    expect(sent).toEqual([
      [10, 'SIGTERM'],
      [20, 'SIGTERM'],
      [20, 'SIGKILL'],
    ]);
    expect(result).toEqual({ supported: true, pids: [10, 20] });
  });

  it('is a no-op on an unsupported platform', async () => {
    const { probe, sent } = fakeProbe({});
    expect(
      await killRunProcesses(RUN, { ...probe, supported: false }, 0),
    ).toEqual({ supported: false, pids: [] });
    expect(sent).toEqual([]);
  });

  it.runIf(process.platform === 'linux')(
    'ends a detached real process of the run and spares another run',
    async () => {
      const start = (uuid: string) => {
        const child = spawn('sleep', ['60'], {
          detached: true,
          stdio: 'ignore',
          env: { ...process.env, BAKERS_RUN_UUID: uuid },
        });
        child.unref();
        return child.pid as number;
      };
      const ours = start(RUN);
      const theirs = start('99999999-2222-3333-4444-555555555555');
      try {
        await new Promise((r) => setTimeout(r, 200));
        await killRunProcesses(RUN);
        await new Promise((r) => setTimeout(r, 200));
        expect(existsSync(`/proc/${ours}`)).toBe(false);
        expect(existsSync(`/proc/${theirs}`)).toBe(true);
      } finally {
        for (const pid of [ours, theirs]) {
          try {
            process.kill(pid, 'SIGKILL');
          } catch {}
        }
      }
    },
  );
});

describe('defaultProcProbe on macOS', () => {
  const HOST = 'mac-box';
  const uid = process.getuid?.() ?? 501;
  const CONDUCTOR =
    'node /Users/me/bakers/bin/bakers conductor start --foreground --no-update-check';
  /** A fake `ps -ww -o uid= -o command= -p <pid>`: exits 1 for an unknown pid. */
  function fakePs(procs: Record<number, string>) {
    const calls: string[][] = [];
    const run = (file: string, args: string[]) => {
      calls.push([file, ...args]);
      const line = procs[Number(args.at(-1))];
      if (line === undefined) throw new Error('ps exited 1');
      return `${line}\n`;
    };
    return { run, calls };
  }
  const verify = (probe: ProcProbe) =>
    verifyConductorProcess({
      pid: 2547,
      hostKey: HOST,
      thisHostKey: HOST,
      probe,
    });

  it("verifies the checkout's live conductor by its ps line and uid", () => {
    const { run, calls } = fakePs({ 2547: `  ${uid} ${CONDUCTOR}` });
    expect(verify(defaultProcProbe('darwin', run))).toEqual({
      ok: true,
      pid: 2547,
    });
    expect(calls[0]).toEqual([
      'ps',
      '-ww',
      '-o',
      'uid=',
      '-o',
      'command=',
      '-p',
      '2547',
    ]);
  });

  it('signals the verified conductor', () => {
    const { run } = fakePs({ 2547: `${uid} ${CONDUCTOR}` });
    const sent: unknown[] = [];
    const probe = {
      ...defaultProcProbe('darwin', run),
      send: (pid: number, signal: NodeJS.Signals) => sent.push([pid, signal]),
    };
    expect(
      signalVerifiedProcess({
        pid: 2547,
        hostKey: HOST,
        thisHostKey: HOST,
        signal: 'SIGTERM',
        probe,
      }).ok,
    ).toBe(true);
    expect(sent).toEqual([[2547, 'SIGTERM']]);
  });

  it.each([
    ['a non-conductor command', `${uid} /Applications/Editor.app/editor`],
    ["another user's conductor", `${uid + 1} ${CONDUCTOR}`],
    ['an unparsable line', 'garbage'],
  ])('refuses %s as stale-pid', (_name, line) => {
    const { run } = fakePs({ 2547: line });
    expect(verify(defaultProcProbe('darwin', run))).toMatchObject({
      ok: false,
      reason: 'stale-pid',
    });
  });

  it('refuses a pid ps cannot find', () => {
    const { run } = fakePs({});
    expect(verify(defaultProcProbe('darwin', run))).toMatchObject({
      ok: false,
      reason: 'stale-pid',
    });
  });

  it('keeps refusing every pid on other platforms with the same message', () => {
    const { run, calls } = fakePs({ 2547: `${uid} ${CONDUCTOR}` });
    expect(verify(defaultProcProbe('win32', run))).toEqual({
      ok: false,
      reason: 'unverifiable-platform',
      message:
        'cannot verify on this platform that pid 2547 is a bakers runner; refusing to signal an unverified pid',
    });
    expect(calls).toEqual([]);
  });

  it('keeps run-process cleanup Linux-only: it reads /proc', () => {
    expect(defaultRunProcessProbe('darwin').supported).toBe(false);
    expect(defaultRunProcessProbe('linux').supported).toBe(true);
  });
});

describe('stopOwned', () => {
  const OURS = ['node', 'launch.mjs', '/plans/a'];
  const waits = { graceMs: 60, killMs: 60 };
  const isOwned = ({ argv }: ProcessIdentity) => argv[2] === '/plans/a';
  const errno = (code: string) => Object.assign(new Error(code), { code });

  /** One pid 7 whose argv a signal may change; `undefined` is a gone process. */
  function fake(
    argv: string[] | undefined,
    on: Partial<Record<string, () => string[] | undefined>> = {},
  ) {
    const sent: unknown[] = [];
    let now = argv;
    const probe: ProcessProbe = {
      identityOf: () =>
        now && { argv: now, exe: '', uid: 1, startTime: 1, bootId: 'b' },
      send: (_pid, signal) => {
        sent.push(signal);
        const next = on[String(signal)];
        if (next) now = next();
      },
    };
    return { probe, sent };
  }

  it('sends nothing to a process that is already gone', async () => {
    const { probe, sent } = fake(undefined);
    expect(await stopOwned(7, isOwned, waits, probe)).toBe('gone');
    expect(sent).toEqual([]);
  });

  it('sends nothing to a process that is not ours', async () => {
    const { probe, sent } = fake(['vim']);
    expect(await stopOwned(7, isOwned, waits, probe)).toBe('not-owned');
    expect(sent).toEqual([]);
  });

  it('stops a process that ends on SIGTERM without a SIGKILL', async () => {
    const { probe, sent } = fake(OURS, { SIGTERM: () => undefined });
    expect(await stopOwned(7, isOwned, waits, probe)).toBe('stopped');
    expect(sent).toEqual(['SIGTERM']);
  });

  it('kills a process that outlives the grace', async () => {
    const { probe, sent } = fake(OURS, { SIGKILL: () => undefined });
    expect(await stopOwned(7, isOwned, waits, probe)).toBe('stopped');
    expect(sent).toEqual(['SIGTERM', 'SIGKILL']);
  });

  it('never kills a pid that was recycled during the grace', async () => {
    const { probe, sent } = fake(OURS, { SIGTERM: () => ['vim'] });
    expect(await stopOwned(7, isOwned, waits, probe)).toBe('stopped');
    expect(sent).toEqual(['SIGTERM']);
  });

  it('reports a process that survives SIGKILL', async () => {
    const { probe, sent } = fake(OURS);
    expect(await stopOwned(7, isOwned, waits, probe)).toBe('running');
    expect(sent).toEqual(['SIGTERM', 'SIGKILL']);
  });

  it('without killMs only asks: a survivor is reported, never killed', async () => {
    const { probe, sent } = fake(OURS);
    expect(await stopOwned(7, isOwned, { graceMs: 60 }, probe)).toBe('running');
    expect(sent).toEqual(['SIGTERM']);
  });

  it('without graceMs kills at once', async () => {
    const { probe, sent } = fake(OURS, { SIGKILL: () => undefined });
    expect(await stopOwned(7, isOwned, { killMs: 60 }, probe)).toBe('stopped');
    expect(sent).toEqual(['SIGKILL']);
  });

  it('with a zero grace signals and does not wait', async () => {
    const { probe, sent } = fake(OURS);
    const started = Date.now();
    expect(await stopOwned(7, isOwned, { graceMs: 0 }, probe)).toBe('running');
    expect(Date.now() - started).toBeLessThan(50);
    expect(sent).toEqual(['SIGTERM']);
  });

  it('an abort ends the waiting and the escalation, never the first signal', async () => {
    const { probe, sent } = fake(OURS);
    const started = Date.now();
    expect(
      await stopOwned(
        7,
        isOwned,
        { graceMs: 5000, killMs: 5000, signal: AbortSignal.timeout(20) },
        probe,
      ),
    ).toBe('running');
    expect(
      await stopOwned(
        7,
        isOwned,
        { graceMs: 5000, signal: AbortSignal.abort() },
        probe,
      ),
    ).toBe('running');
    expect(Date.now() - started).toBeLessThan(2000);
    expect(sent).toEqual(['SIGTERM', 'SIGTERM']);
  });

  it('counts a process that ends just before the signal as stopped', async () => {
    const { probe } = fake(OURS);
    let looks = 0;
    const racing: ProcessProbe = {
      identityOf: (pid) => (looks++ ? undefined : probe.identityOf(pid)),
      send: () => {
        throw errno('ESRCH');
      },
    };
    expect(await stopOwned(7, isOwned, waits, racing)).toBe('stopped');
  });

  it('throws when the identity cannot be read, and when a signal is refused', async () => {
    const { probe, sent } = fake(OURS);
    const unreadable: ProcessProbe = {
      ...probe,
      identityOf: () => {
        throw errno('EACCES');
      },
    };
    await expect(stopOwned(7, isOwned, waits, unreadable)).rejects.toThrow(
      'EACCES',
    );
    expect(sent).toEqual([]);
    const refused: ProcessProbe = {
      ...probe,
      send: () => {
        throw errno('EPERM');
      },
    };
    await expect(stopOwned(7, isOwned, waits, refused)).rejects.toThrow(
      'EPERM',
    );
  });
});

describe('alive', () => {
  const answering = (code?: string): ProcessProbe => ({
    identityOf: () => undefined,
    send: () => {
      if (code) throw Object.assign(new Error(code), { code });
    },
  });

  it.each([
    ['a process that takes the signal', undefined, true],
    ["another user's process (EPERM)", 'EPERM', true],
    ['a gone process (ESRCH)', 'ESRCH', false],
  ])('%s', (_what, code, expected) => {
    expect(alive(7, answering(code))).toBe(expected);
  });

  // 0 and negative numbers would address process groups.
  it.each([0, -1, 1.5, Number.NaN])('pid %s is never alive', (pid) => {
    expect(alive(pid, answering())).toBe(false);
  });
});

describe('process identity', () => {
  it('reads the start time as the 22nd stat field, whatever the name holds', () => {
    const rest =
      'S 1 1234 1234 0 -1 4194560 100 0 0 0 1 2 0 0 20 0 1 0 123456 0 0 17 2';
    expect(startTimeOf(`1234 (cloudflared) ${rest}`)).toBe(123456);
    expect(startTimeOf(`1234 (my (weird) cmd) ${rest}`)).toBe(123456);
    expect(startTimeOf('garbage')).toBeNull();
  });

  it.runIf(process.platform === 'linux')(
    'describes this very process, and no process as undefined',
    () => {
      const own = processIdentity(process.pid);
      expect(own?.uid).toBe(process.getuid?.());
      expect(own?.argv.length).toBeGreaterThan(0);
      expect(own?.startTime).toBeGreaterThan(0);
      expect(own?.bootId).toMatch(/^\d+$/);
      // Above the kernel's largest pid.
      expect(processIdentity(2 ** 22 + 1)).toBeUndefined();
    },
  );
});
