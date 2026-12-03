import { spawn } from 'node:child_process';
import { readFileSync, rmSync, writeFileSync } from 'node:fs';
import { connect, createServer } from 'node:net';

const planPath = process.argv[2];
const plan = JSON.parse(readFileSync(planPath, 'utf8'));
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

// The guest's run env: a 0600 file in the run home that the VM's start script sources and removes.
const guest = pick((key) => plan.guestKeys.includes(key) || TERMINAL.test(key));
writeFileSync(
  plan.envFile,
  Object.entries(guest)
    .map(([key, value]) => `${key}=${quote(value)}\n`)
    .join(''),
  { mode: 0o600 },
);
// The msb client: its own keys (MSB_HOME, the credentials msb holds back as secrets) and the terminal.
const client = {
  ...pick((key) => plan.clientKeys.includes(key) || TERMINAL.test(key)),
  PATH: plan.hostPath,
};

// The VM reaches the tool server only through this socket (`msb run --vsock`).
let relay;
if (plan.tools) {
  rmSync(plan.tools.socket, { force: true });
  relay = createServer((socket) => {
    const upstream = connect(plan.tools.port, '127.0.0.1');
    socket.pipe(upstream).pipe(socket);
    for (const end of [socket, upstream])
      end.on('error', () => {
        socket.destroy();
        upstream.destroy();
      });
  });
  await new Promise((done) => relay.listen(plan.tools.socket, done));
}

writeFileSync(`${planPath}.pid`, String(process.pid), { mode: 0o600 });
const done = () => {
  relay?.close();
  for (const path of [`${planPath}.pid`, plan.envFile, plan.tools?.socket])
    if (path) rmSync(path, { force: true });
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
