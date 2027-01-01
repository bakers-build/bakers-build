import { spawn } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, it } from 'vitest';

const commit = 'a'.repeat(40);
const imageId = `sha256:${'b'.repeat(64)}`;
const script = new URL(
  '../../../../scripts/deploy/github-stack.mjs',
  import.meta.url,
).pathname;

it('syncs versioned configuration before pinning the tested commit, backs up from the pinned version, retries a failed sync, and fails closed on sync, backup or runtime mismatch', async () => {
  const calls: string[] = [];
  const syncRequests: unknown[] = [];
  let failingSyncs = 0;
  let stderr = '';
  let stdout = '';
  let backupFails = false;
  let wrongRuntime = false;
  const server = createServer(async (req, res) => {
    let text = '';
    for await (const chunk of req) text += chunk;
    const { type, params } = JSON.parse(text);
    calls.push(type);
    expect(req.headers['x-api-key']).toBe('fixture-key');
    let result: unknown;
    if (type === 'GetResourceSync')
      result = {
        config: {
          git_provider: 'github.com',
          repo: 'bakers-build/bakers-build',
          branch: 'next',
        },
      };
    else if (type === 'RunSync') {
      syncRequests.push(params);
      result = { id: `update${syncRequests.length}` };
    } else if (type === 'RunStackService') {
      expect(params).toEqual({
        stack: 'bakers-develop',
        service: 'site',
        command: ['backup'],
        no_tty: true,
        pull: true,
      });
      result = { id: 'backup1' };
    } else if (type === 'GetUpdate' && params.id === 'backup1') {
      result = {
        status: 'Complete',
        success: !backupFails,
        logs: [
          { stage: 'Interpolate', success: true, stdout: 'replaced a value' },
          {
            stage: 'Compose Run',
            success: !backupFails,
            stdout: backupFails ? '' : '[bakers] backup complete: /backups/x',
            stderr: backupFails ? '[bakers] the backup is incomplete' : '',
          },
        ],
      };
    } else if (type === 'GetUpdate') {
      const success = failingSyncs === 0;
      if (!success) failingSyncs--;
      result = {
        status: 'Complete',
        success,
        logs: [
          { stage: 'Clone Repo', success: true, stdout: 'cloned fine' },
          ...(success
            ? []
            : [
                {
                  stage: 'Task Error',
                  success: false,
                  stdout: '',
                  stderr: 'Resource is busy',
                },
              ]),
        ],
      };
    } else if (type === 'GetStack')
      result = {
        id: 'stack1',
        config: {
          git_provider: 'github.com',
          repo: 'bakers-build/bakers-build',
          branch: 'next',
          commit,
        },
        info: { deployed_hash: commit.slice(0, 8) },
      };
    else if (type === 'UpdateStack') {
      expect(params).toEqual({ id: 'stack1', config: { commit } });
      result = {};
    } else if (type === 'ListStackServices')
      result = ['php', 'nginx', 'docs'].map((service) => ({
        service,
        container: { image_id: wrongRuntime ? 'wrong' : imageId },
      }));
    else throw new Error(`Unexpected request ${type}`);
    res.setHeader('Content-Type', 'application/json');
    res.end(JSON.stringify(result));
  });
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
  const address = server.address();
  if (!address || typeof address === 'string')
    throw new Error('No server port');
  const dir = mkdtempSync(join(tmpdir(), 'github-stack-'));
  mkdirSync(join(dir, 'gate-reports'));
  writeFileSync(
    join(dir, 'gate-reports/registry.txt'),
    ['php', 'nginx', 'docs']
      .map(
        (image) =>
          `${image} ghcr.io/bakers-build/bakers-build/${image}@${imageId} ${imageId}\n`,
      )
      .join(''),
  );
  const run = (mode: string) =>
    new Promise<number | null>((resolve, reject) => {
      const child = spawn(
        process.execPath,
        [script, mode, 'bakers-develop', commit],
        {
          cwd: dir,
          env: {
            ...process.env,
            KOMODO_URL: `http://127.0.0.1:${address.port}`,
            KOMODO_API_KEY: 'fixture-key',
            KOMODO_API_SECRET: 'fixture-secret',
            SYNC_RETRY_SECONDS: '0',
          },
          stdio: ['ignore', 'pipe', 'pipe'],
        },
      );
      stderr = '';
      stdout = '';
      child.stdout.on('data', (chunk) => {
        stdout += chunk;
      });
      child.stderr.on('data', (chunk) => {
        stderr += chunk;
      });
      child.on('error', reject);
      child.on('close', resolve);
    });
  try {
    expect(await run('prepare')).toBe(0);
    expect(syncRequests[0]).toEqual({
      sync: 'bakers',
      resource_type: 'Stack',
      resources: ['bakers-develop'],
    });
    expect(calls.indexOf('RunSync')).toBeLessThan(calls.indexOf('UpdateStack'));
    expect(calls.indexOf('UpdateStack')).toBeLessThan(
      calls.indexOf('RunStackService'),
    );
    expect(stdout).toContain('[bakers] backup complete: /backups/x');
    expect(stdout).not.toContain('replaced a value');

    const count = (type: string) =>
      calls.filter((call) => call === type).length;
    calls.length = 0;
    failingSyncs = 1;
    expect(await run('prepare')).toBe(0);
    expect(count('RunSync')).toBe(2);
    expect(count('UpdateStack')).toBe(1);
    expect(stderr).toContain('update2');
    expect(stderr).toContain('Task Error: Resource is busy');
    expect(stderr).not.toContain('Clone Repo');
    expect(stderr).not.toContain('cloned fine');

    calls.length = 0;
    failingSyncs = Number.POSITIVE_INFINITY;
    expect(await run('prepare')).not.toBe(0);
    expect(count('RunSync')).toBe(3);
    expect(stderr.match(/Task Error: Resource is busy/g)).toHaveLength(3);
    expect(calls).not.toContain('UpdateStack');
    expect(calls).not.toContain('RunStackService');

    // The release job deploys only after prepare succeeded, so the old version keeps running.
    failingSyncs = 0;
    backupFails = true;
    expect(await run('prepare')).not.toBe(0);
    expect(stdout + stderr).toContain('[bakers] the backup is incomplete');

    calls.length = 0;
    expect(await run('verify')).toBe(0);
    expect(calls).not.toContain('RunStackService');
    wrongRuntime = true;
    expect(await run('verify')).not.toBe(0);
  } finally {
    await new Promise<void>((resolve, reject) =>
      server.close((error) => (error ? reject(error) : resolve())),
    );
    rmSync(dir, { recursive: true, force: true });
  }
});
