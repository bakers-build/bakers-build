import { spawn, spawnSync } from 'node:child_process';
import { readFileSync, renameSync, rmSync, statSync } from 'node:fs';
import { createServer, request } from 'node:http';
import { pipeline } from 'node:stream';

const planPath = process.argv[2];
const plan = JSON.parse(readFileSync(planPath, 'utf8'));
rmSync(planPath, { force: true });
// The pane's terminal and locale variables: no secrets, needed for colour and redraw.
const TERMINAL =
  /^(TERM|COLORTERM|TERM_PROGRAM|TERM_PROGRAM_VERSION|LANG|LANGUAGE|LC_[A-Z_]+|NO_COLOR|FORCE_COLOR)$/;
const pick = (keep) =>
  Object.fromEntries(
    Object.entries(process.env).filter(
      ([key, value]) => value !== undefined && keep(key),
    ),
  );
const quote = (value) => `'${value.replaceAll("'", "'\\''")}'`;

// The guest's run env; the VM's start script sources and removes the file.
const guest = pick((key) => plan.guestKeys.includes(key) || TERMINAL.test(key));
// The run token stays here; the relay below puts it into each request.
if ('BAKERS_CONDUCTOR_TOKEN' in guest)
  guest.BAKERS_CONDUCTOR_TOKEN = 'msb-relay';
// The msb client needs the terminal and its state directory; a running VM already has its secrets.
const client = {
  ...pick((key) => TERMINAL.test(key)),
  MSB_HOME: plan.msbHome,
  PATH: plan.hostPath,
};

// On stdin, so no value is in an argv or on the host's disk.
const put = spawnSync('msb', plan.putEnv, {
  env: client,
  input: Object.entries(guest)
    .map(([key, value]) => `${key}=${quote(value)}\n`)
    .join(''),
  stdio: ['pipe', 'inherit', 'inherit'],
});
if (put.status !== 0) {
  console.error(
    `runtime-microsandbox: could not hand the run its env${put.error ? `: ${put.error.message}` : ''}`,
  );
  process.exit(1);
}

// The VM reaches the tool server only through this socket (`msb create --vsock`).
let relay;
let own;
const inode = () => statSync(plan.tools.socket, { throwIfNoEntry: false })?.ino;
if (plan.tools) {
  const authorization = `Bearer ${process.env.BAKERS_CONDUCTOR_TOKEN}`;
  relay = createServer((req, res) => {
    // Node throws on a request that announces a trailer without a chunked body.
    const { trailer: _trailer, ...headers } = req.headers;
    const upstream = request(
      {
        host: '127.0.0.1',
        port: plan.tools.port,
        method: req.method,
        path: req.url,
        headers: { ...headers, authorization },
        // A connection per request: a kept one may be closed just as the next request starts.
        agent: false,
      },
      (answer) => {
        res.writeHead(answer.statusCode, answer.headers);
        // An answer may stay silent for long; its headers must not wait for the first piece.
        res.flushHeaders();
        pipeline(answer, res, () => {});
      },
    );
    upstream.on('error', () => {
      if (res.headersSent) res.destroy();
      else res.writeHead(502).end('the runner tool server does not answer');
    });
    res.on('close', () => upstream.destroy());
    req.pipe(upstream);
  });
  // Node removes the path it listened on when it ends. Moved into place, the socket is safe from
  // that: by then it may be the one of the VM's next run.
  const listening = `${plan.tools.socket}.${process.pid}`;
  rmSync(listening, { force: true });
  await new Promise((done) => relay.listen(listening, done));
  renameSync(listening, plan.tools.socket);
  own = inode();
}

const done = () => {
  if (!relay) return;
  relay.close();
  // A process the run left behind must not hold the launcher, nor use the token any longer.
  relay.closeAllConnections();
  if (inode() === own) rmSync(plan.tools.socket, { force: true });
};
const child = spawn('msb', plan.argv, { env: client, stdio: 'inherit' });
for (const signal of ['SIGTERM', 'SIGHUP', 'SIGINT'])
  process.on(signal, () => child.kill(signal));
child.on('error', (err) => {
  console.error(`runtime-microsandbox: ${err.message}`);
  process.exitCode = 1;
  done();
});
child.on('exit', (code, signal) => {
  process.exitCode = code ?? (signal ? 1 : 0);
  done();
});
