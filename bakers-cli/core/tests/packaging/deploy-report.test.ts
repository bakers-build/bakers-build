import { spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { expect, it } from 'vitest';

const commit = 'a'.repeat(40);
const script = new URL(
  '../../../../scripts/deploy/deploy-report.mjs',
  import.meta.url,
).pathname;

// One local server plays Komodo and the deployed site.
async function report({
  siteStatus = 'Exited (0) 5 seconds ago',
  deployedHash = commit.slice(0, 7),
  updateSucceeds = true,
}) {
  const calls: string[] = [];
  const requests: Record<string, unknown> = {};
  const server = createServer(async (req, res) => {
    let text = '';
    for await (const chunk of req) text += chunk;
    if (req.method === 'GET') {
      calls.push('smoke');
      if (req.url === '/mcp')
        res.writeHead(401, { 'www-authenticate': 'Bearer realm="mcp_server"' });
      res.end();
      return;
    }
    const { type, params } = JSON.parse(text);
    calls.push(type);
    requests[type] = params;
    const results: Record<string, unknown> = {
      GetStackLog: { command: 'logs', stdout: '[bakers] start\n', stderr: '' },
      ListStackServices: [
        { service: 'site', container: { status: siteStatus } },
      ],
      GetStack: { info: { deployed_hash: deployedHash } },
      RunStackService: { id: 'update1' },
      GetUpdate: {
        status: 'Complete',
        success: updateSucceeds,
        logs: [
          {
            stage: 'Compose Run',
            success: updateSucceeds,
            stdout: `[bakers] update output for ${params.id}\n`,
            stderr: '',
          },
        ],
      },
    };
    res.end(JSON.stringify(results[type]));
  });
  await new Promise<void>((resolve) => server.listen(0, '127.0.0.1', resolve));
  const address = server.address();
  if (!address || typeof address === 'string')
    throw new Error('No server port');
  const url = `http://127.0.0.1:${address.port}`;
  const child = spawn(process.execPath, [script, 'bakers-develop', url], {
    env: {
      ...process.env,
      KOMODO_URL: url,
      KOMODO_API_KEY: 'fixture-key',
      KOMODO_API_SECRET: 'fixture-secret',
      CI_COMMIT_SHA: commit,
      SMOKE_WAIT_SECONDS: '0',
    },
  });
  let out = '';
  for (const stream of [child.stdout, child.stderr])
    stream.on('data', (chunk) => {
      out += chunk;
    });
  const code = await new Promise((resolve) => child.on('close', resolve));
  await new Promise((resolve) => server.close(resolve));
  return { code, out, calls, requests };
}

it('updates the site after a successful start, prints the output, then smoke-checks', async () => {
  const { code, out, calls, requests } = await report({});
  expect(requests.GetStackLog).toMatchObject({ services: ['site'] });
  expect(requests.RunStackService).toEqual({
    stack: 'bakers-develop',
    service: 'site',
    command: ['update'],
    no_tty: true,
    pull: false,
  });
  expect(out).toContain('[bakers] update output for update1');
  expect(calls.indexOf('RunStackService')).toBeGreaterThan(
    calls.indexOf('ListStackServices'),
  );
  expect(calls.indexOf('RunStackService')).toBeLessThan(calls.indexOf('smoke'));
  expect(code, out).toBe(0);
});

it('never updates when the new version did not start', async () => {
  for (const state of [
    { siteStatus: 'Exited (1) 5 seconds ago' },
    // The deploy failed before the shutdown: the old version's containers still look fine.
    { deployedHash: 'bbbbbbb' },
    { deployedHash: '' },
  ]) {
    const { code, calls } = await report(state);
    expect(calls).not.toContain('RunStackService');
    expect(code).toBe(1);
  }
});

it('fails the job on a failed update and shows why', async () => {
  const { code, out } = await report({ updateSucceeds: false });
  expect(out).toContain('[bakers] update output for update1');
  expect(code).toBe(1);
});
