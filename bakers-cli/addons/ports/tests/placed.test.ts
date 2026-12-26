import { spawn, spawnSync } from 'node:child_process';
import { once } from 'node:events';
import {
  mkdirSync,
  mkdtempSync,
  realpathSync,
  rmdirSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterAll, describe, expect, it } from 'vitest';
import { discoverClaimedServices } from '../src/claims.js';
import { shouldKeepTunnelRecord } from '../src/index.js';
import { type PlacedRun, placedDeps } from '../src/placed.js';
import { serviceRules } from '../src/service-config.js';
import { portsDeps } from '../src/tools.js';

// Like the conductor's runner around `sbx exec`: `sh -c` with "$@", the
// wrapper's and the command's stderr interleaved unless `stdoutOnly`.
const run: PlacedRun = async (command, options = {}) => {
  const r = spawnSync('sh', ['-c', command, 'sh', ...(options.args ?? [])], {
    encoding: 'utf8',
  });
  const stderr = `sbx: warning\n${r.stderr}`;
  return {
    exitCode: r.status ?? 124,
    output: options.stdoutOnly ? r.stdout : stderr + r.stdout,
  };
};

describe('placedDeps', () => {
  const worktree = mkdtempSync(join(tmpdir(), 'bb-placed-'));
  const deps = placedDeps(run, worktree);
  afterAll(() => rmSync(worktree, { recursive: true, force: true }));

  it('hands every argument to the command intact, in the worktree by default', async () => {
    const r = await deps.run('printf', ['<%s>', 'a b', `"q'`, '$(id)']);
    expect(r).toMatchObject({ ok: true, stdout: `<a b><"q'><$(id)>` });
    expect((await deps.run('pwd', [])).stdout.trim()).toBe(worktree);
    expect((await deps.run('pwd', [], '/')).stdout.trim()).toBe('/');
  });

  it("keeps the command's and the runtime wrapper's stderr out of its stdout and reports a failure", async () => {
    const r = await deps.run('sh', ['-c', 'echo out; echo err >&2; exit 3']);
    expect(r).toMatchObject({ ok: false, stdout: 'out\n', exitCode: 3 });
  });

  it('reads a file, null when it is missing', async () => {
    const file = join(worktree, 'config yaml');
    writeFileSync(file, 'name: x\n');
    expect(await deps.readFile(file)).toBe('name: x\n');
    expect(await deps.readFile(join(worktree, 'missing'))).toBeNull();
  });

  const ANSWER = `if (q.url === '/moved') r.writeHead(302, { location: '/' }); r.end('hi');`;

  /** An HTTP server of the worktree on a free loopback port, `argv` after its script. */
  const serve = (cwd: string, ...argv: string[]) =>
    serveWith(ANSWER, cwd, ...argv);

  async function serveWith(handler: string, cwd: string, ...argv: string[]) {
    const server = spawn(
      process.execPath,
      [
        '-e',
        `const s = require('node:http').createServer((q, r) => { ${handler} }).listen(0, '127.0.0.1', () => console.log(s.address().port));`,
        ...argv,
      ],
      { cwd, stdio: ['ignore', 'pipe', 'inherit'] },
    );
    const port = Number(String((await once(server.stdout, 'data'))[0]));
    return { server, port, pid: server.pid as number };
  }

  /** `run` with `ss` answered for `server`: the CI image has none. */
  const withListener =
    ({ port, pid }: { port: number; pid: number }): PlacedRun =>
    async (command, options) =>
      options?.args?.[1] === 'ss'
        ? {
            exitCode: 0,
            output: `LISTEN 0 511 127.0.0.1:${port} 0.0.0.0:* users:(("node",pid=${pid},fd=18))\n`,
          }
        : run(command, options);

  const discover = (root: string, at: ReturnType<typeof placedDeps>) =>
    discoverClaimedServices(root, at, {
      ticket: 'BB-1',
      zone: '',
      probe: at.probe,
      rules: serviceRules(undefined),
    });

  it('finds a Storybook of the worktree where the run is placed, and probes it there', async () => {
    const root = realpathSync(worktree);
    const { server, port, pid } = await serve(root, 'storybook');
    try {
      const at = placedDeps(withListener({ port, pid }), root);

      expect(await at.processInfo(pid)).toMatchObject({
        path: root,
        deleted: false,
        cmdline: expect.stringMatching(/ storybook$/),
      });
      const url = `http://127.0.0.1:${port}`;
      const timeout = { timeoutMs: 2_000 };
      expect(await at.probe(url, timeout)).toEqual({
        ok: true,
        status: 200,
        body: 'hi',
      });
      expect(await at.probe(`${url}/moved`, timeout)).toBeNull();
      expect(await at.probe('http://127.0.0.1:1', timeout)).toBeNull();

      const found = await discover(root, at);
      expect(found.services).toMatchObject([
        { key: 'storybook', rules: [{ service: url }] },
      ]);
    } finally {
      server.kill();
    }
  });

  it('claims no process for a word in a multi-line argument, such as an agent prompt', async () => {
    const root = realpathSync(worktree);
    const { server, port, pid } = await serve(
      root,
      'agent',
      'Start the storybook\nand share it',
      '--print',
    );
    try {
      const at = placedDeps(withListener({ port, pid }), root);
      expect((await at.processInfo(pid))?.cmdline).toMatch(/ agent --print$/);
      const found = await discover(root, at);
      expect(found.services).toEqual([]);
      expect(found.unclaimed).toMatchObject([{ hostPort: port }]);
    } finally {
      server.kill();
    }
  });

  it('knows no process that is gone', async () => {
    expect(await deps.processInfo(2 ** 30)).toBeNull();
  });

  it('reports a process whose working directory was removed', async () => {
    const root = realpathSync(worktree);
    const gone = join(root, 'gone');
    mkdirSync(gone);
    const { server, pid } = await serve(gone);
    try {
      rmdirSync(gone);
      expect(await deps.processInfo(pid)).toMatchObject({
        path: gone,
        deleted: true,
      });
    } finally {
      server.kill();
    }
  });

  /** `withListener`, with every `failing` command ending like one that could not run. */
  const failingRun =
    (failing: string, listener: { port: number; pid: number }): PlacedRun =>
    async (command, options) =>
      options?.args?.[1] === failing
        ? { exitCode: 127, output: '' }
        : withListener(listener)(command, options);

  it('shares nothing it could not check for a Node inspector, and keeps the tunnel record', async () => {
    const root = realpathSync(worktree);
    const { server, port, pid } = await serve(root, 'storybook');
    try {
      const at = placedDeps(failingRun('node', { port, pid }), root);
      const found = await discover(root, at);
      expect(found.services).toEqual([]);
      expect(found.unclaimed).toMatchObject([{ hostPort: port }]);
      expect(found.diagnostics).toHaveLength(1);
      expect(shouldKeepTunnelRecord(found, 'storybook')).toBe(true);
    } finally {
      server.kill();
    }
  });

  it('claims a Storybook of a worktree whose own `node` does not run', async () => {
    const root = realpathSync(worktree);
    const bin = mkdtempSync(join(tmpdir(), 'bb-node-'));
    // Like a version manager that picks `node` by directory.
    writeFileSync(
      join(bin, 'node'),
      `#!/bin/sh\ncase "$(pwd -P)" in "${root}"*) exit 126;; esac\nexec "${process.execPath}" "$@"\n`,
      { mode: 0o755 },
    );
    const { server, port, pid } = await serve(root, 'storybook');
    try {
      const listed = withListener({ port, pid });
      const at = placedDeps(
        (command, options) =>
          listed(`PATH="${bin}:$PATH"; ${command}`, options),
        root,
      );
      const found = await discover(root, at);
      expect(found.services).toMatchObject([{ key: 'storybook' }]);
    } finally {
      server.kill();
      rmSync(bin, { recursive: true, force: true });
    }
  });

  it('shares no process whose inspector check got no answer in time', async () => {
    const root = realpathSync(worktree);
    const { server, port, pid } = await serveWith('', root, 'storybook');
    try {
      const at = placedDeps(withListener({ port, pid }), root);
      const found = await discover(root, at);
      expect(found.services).toEqual([]);
      expect(found.unclaimed).toMatchObject([{ hostPort: port }]);
      expect(shouldKeepTunnelRecord(found, 'storybook')).toBe(true);
    } finally {
      server.kill();
    }
  });

  it('lets an unrelated silent listener keep no dead tunnel record', async () => {
    const root = realpathSync(worktree);
    const { server, port, pid } = await serveWith('', root, 'other');
    try {
      const at = placedDeps(withListener({ port, pid }), root);
      const found = await discover(root, at);
      expect(found.unclaimed).toMatchObject([{ hostPort: port }]);
      expect(shouldKeepTunnelRecord(found, 'storybook')).toBe(false);
    } finally {
      server.kill();
    }
  });

  it('fails when a process could not be looked up, instead of calling it gone', async () => {
    const root = realpathSync(worktree);
    const { server, port, pid } = await serve(root, 'storybook');
    try {
      const at = placedDeps(failingRun('sh', { port, pid }), root);
      await expect(discover(root, at)).rejects.toThrow(`process ${pid}`);
    } finally {
      server.kill();
    }
  });

  it('fails instead of searching the host when the run cannot be placed', async () => {
    const stopped = placedDeps(async () => {
      throw new Error('sandbox is stopped');
    }, worktree);
    await expect(discover(worktree, stopped)).rejects.toThrow(
      'sandbox is stopped',
    );
    await expect(
      portsDeps(undefined).discover(worktree, 'BB-1', ''),
    ).rejects.toThrow('placed run');
  });
});
