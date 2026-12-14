import { describe, expect, it } from 'vitest';
import herdrExecutor from '../src/index.js';
import { herdrServerPreflight } from '../src/server-preflight.js';

const FIX = 'start it with `herdr`';
const printing = (stdout: string) => async () => stdout;
const failing = (message: string) => async () => {
  throw new Error(message);
};

describe('herdr server preflight', () => {
  it('passes when herdr reports a running server', async () => {
    expect(await herdrServerPreflight(printing('status: running\n'))).toEqual({
      ok: true,
    });
  });

  it('asks `herdr status server`', async () => {
    const calls: string[][] = [];
    await herdrServerPreflight(async (args) => {
      calls.push(args);
      return 'status: running';
    });
    expect(calls).toEqual([['status', 'server']]);
  });

  it('is unavailable when the server is not running', async () => {
    expect(
      await herdrServerPreflight(printing('status: not running\n')),
    ).toEqual({ ok: false, cause: 'herdr server is not running', fix: FIX });
  });

  it.each([
    ['a non-zero exit', 'exec failed: herdr (exit 1): boom\nsocket refused'],
    ['herdr missing from PATH', 'spawn herdr ENOENT'],
    ['a timeout', 'The operation was aborted due to timeout'],
  ])('is unavailable when the probe fails with %s', async (_, message) => {
    const last = message.split('\n').pop();
    expect(await herdrServerPreflight(failing(message))).toEqual({
      ok: false,
      cause: `herdr status server failed: ${last}`,
      fix: FIX,
    });
  });

  it('is unavailable when the output carries no status', async () => {
    expect(await herdrServerPreflight(printing('garbage'))).toEqual({
      ok: false,
      cause: 'herdr status server printed no status',
      fix: FIX,
    });
  });

  it('is the herdr executor plugin preflight', () => {
    expect(herdrExecutor().preflight).toBeTypeOf('function');
  });
});
