import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { tunnelStatus } from '../src/status.js';

// Lines as frpc 0.72.1 writes them (captured against a real frps).
const START =
  '2026-12-18 23:41:42.316 [I] [client/service.go:369] try to connect to server...';
const SUCCESS =
  '2026-12-18 23:41:42.323 [I] [client/service.go:389] [a627f5b20d99bb17] login to server success, get run id [a627f5b20d99bb17]';
const REFUSED =
  '2026-12-18 23:41:42.324 [W] [client/service.go:380] connect to server error: unknown or revoked token';
const DIAL =
  '2026-12-18 23:41:42.316 [W] [client/service.go:380] connect to server error: dial tcp 127.0.0.1:17009: connect: connection refused';

function dir(pid: number | undefined, log: string[]): string {
  const d = mkdtempSync(join(tmpdir(), 'frp-status-'));
  if (pid !== undefined) writeFileSync(join(d, 'frpc.pid'), String(pid));
  writeFileSync(join(d, 'frpc.log'), `${log.join('\n')}\n`);
  return d;
}

const alive = () => true;
const dead = () => false;

describe('tunnelStatus', () => {
  it('ok when frpc runs and its last login succeeded', async () => {
    expect(
      await tunnelStatus(dir(1, [START, REFUSED, SUCCESS]), alive),
    ).toEqual({
      kind: 'ok',
    });
  });

  it('refused with the server reason', async () => {
    expect(
      await tunnelStatus(dir(1, [SUCCESS, START, REFUSED]), alive),
    ).toEqual({
      kind: 'refused',
      reason: 'unknown or revoked token',
    });
  });

  it('unreachable on a dial error', async () => {
    expect(await tunnelStatus(dir(1, [START, DIAL]), alive)).toEqual({
      kind: 'unreachable',
      reason: 'dial tcp 127.0.0.1:17009: connect: connection refused',
    });
  });

  it('starting before any login result', async () => {
    expect(await tunnelStatus(dir(1, [START]), alive)).toEqual({
      kind: 'starting',
    });
  });

  it('dead when the recorded frpc is gone', async () => {
    expect(await tunnelStatus(dir(1, [SUCCESS]), dead)).toEqual({
      kind: 'dead',
    });
  });

  it('stopped without a pid file (the runner is not running)', async () => {
    expect(await tunnelStatus(dir(undefined, [SUCCESS]), alive)).toEqual({
      kind: 'stopped',
    });
  });
});
