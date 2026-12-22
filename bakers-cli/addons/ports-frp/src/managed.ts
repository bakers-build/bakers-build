// The managed frp client: zero configuration on the machine. The runner gets
// zone, frps address and its own token from its bakers server, and this module
// writes frpc's config, runs frpc and serves the transport over it. Everything
// lives in ~/.bakers/frp/<conductor>/, one frpc per runner.

import { randomBytes } from 'node:crypto';
import { existsSync } from 'node:fs';
import { mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { homedir } from 'node:os';
import { join } from 'node:path';
import type { PortsTransport } from '@bakers-build/addon-ports/transport';
import { ensureFrpc } from './binary.js';
import { nodeFrpDeps, validateData } from './node-deps.js';
import { reconcileFrp } from './reconcile.js';
import { type TunnelStatus, tunnelStatus } from './status.js';
import { superviseFrpc } from './supervise.js';

/** The server's answer (conductor contract `PreviewSession`). */
export interface PreviewSession {
  readonly zone: string | null;
  readonly server_addr: string;
  readonly server_port: number;
  readonly protocol: string;
  readonly token?: string | null;
}

/** The conductor contract's `PreviewAccess`. */
export interface PreviewAccess {
  session(issue: boolean): Promise<PreviewSession>;
  host(ticket: string, key: string): Promise<string>;
}

/** The conductor contract's `RunnerContext`. */
export interface RunnerContext {
  readonly conductorId: string;
  readonly home: string;
  readonly preview?: PreviewAccess;
  readonly logger: {
    info(obj: object, msg?: string): void;
    warn(obj: object, msg?: string): void;
    error(obj: object, msg?: string): void;
  };
}

type ZonedSession = PreviewSession & { readonly zone: string };

/** System CA bundles of Debian/Ubuntu/Alpine, Fedora/RHEL, macOS, in that order. */
export const CA_BUNDLES = [
  '/etc/ssl/certs/ca-certificates.crt',
  '/etc/pki/tls/certs/ca-bundle.crt',
  '/etc/ssl/cert.pem',
] as const;

export function managedDir(home: string, conductorId: string): string {
  return join(home, 'frp', conductorId.replace(/[^A-Za-z0-9._-]/g, '_'));
}

export function caBundle(
  exists: (path: string) => boolean = existsSync,
): string {
  const found = CA_BUNDLES.find(exists);
  if (found === undefined)
    throw new Error(
      `no system CA bundle found (${CA_BUNDLES.join(', ')}); frpc cannot verify the preview server`,
    );
  return found;
}

/**
 * The server's session and this runner's token. A token is issued only when
 * none is stored, so a revoked token stays revoked until someone deletes the
 * file. Undefined when the server offers no preview zone.
 */
export async function ensureToken(
  dir: string,
  preview: PreviewAccess,
): Promise<{ session: ZonedSession; token: string } | undefined> {
  const path = join(dir, 'token');
  let stored: string | undefined;
  try {
    stored = (await readFile(path, 'utf8')).trim() || undefined;
  } catch (err) {
    if ((err as NodeJS.ErrnoException).code !== 'ENOENT') throw err;
  }
  const session = await preview.session(stored === undefined);
  if (session.zone === null) return undefined;
  const zoned = session as ZonedSession;
  if (stored !== undefined) return { session: zoned, token: stored };
  if (!session.token)
    throw new Error('the bakers server issued no preview token');
  await mkdir(dir, { recursive: true, mode: 0o700 });
  await writeFile(path, session.token, { mode: 0o600 });
  return { session: zoned, token: session.token };
}

export interface Admin {
  readonly port: number;
  readonly password: string;
}

/** frpc.json (mode 600), and an empty routes.json when there is none yet. */
export async function writeManagedConfig(
  dir: string,
  session: PreviewSession,
  token: string,
  admin: Admin,
  ca?: string,
): Promise<string> {
  await mkdir(dir, { recursive: true, mode: 0o700 });
  const tls =
    session.protocol === 'wss'
      ? {
          tls: {
            enable: true,
            trustedCaFile: ca ?? caBundle(),
            serverName: session.server_addr,
          },
        }
      : {};
  const config = {
    serverAddr: session.server_addr,
    serverPort: session.server_port,
    // frpc keeps retrying; the runner's check reports a refused login.
    loginFailExit: false,
    metadatas: { token },
    transport: { protocol: session.protocol, ...tls },
    webServer: {
      addr: '127.0.0.1',
      port: admin.port,
      user: 'bakers',
      password: admin.password,
    },
    log: { to: join(dir, 'frpc.log'), level: 'info', maxDays: 3 },
    includes: [join(dir, 'routes.json')],
  };
  const path = join(dir, 'frpc.json');
  await writeFile(path, `${JSON.stringify(config, null, 2)}\n`, {
    mode: 0o600,
  });
  await writeFile(join(dir, 'routes.json'), '{"proxies":[]}\n', {
    mode: 0o600,
    flag: 'wx',
  }).catch((err: NodeJS.ErrnoException) => {
    if (err.code !== 'EEXIST') throw err;
  });
  return path;
}

/** The transport over the managed frpc: gated routes on server-assigned names. */
export function managedTransport(
  dir: string,
  conductorId: string,
  session: ZonedSession,
  preview: PreviewAccess,
  admin: Admin,
): PortsTransport {
  const cfg = {
    routesPath: join(dir, 'routes.json'),
    identity: `managed/${conductorId}/${session.server_addr}:${session.server_port}/${session.zone}`,
    adminBase: `http://127.0.0.1:${admin.port}`,
    adminUser: 'bakers',
    adminPassword: admin.password,
    gate: true,
  };
  const deps = {
    ...nodeFrpDeps,
    previewSecret: () => {
      throw new Error('gated routes carry no credentials');
    },
  };
  return {
    id: 'frp',
    identity: cfg.identity,
    zone: session.zone,
    hostname: (ticket, key) => preview.host(ticket, key),
    validateData,
    reconcile: (records, { checkpoint }) =>
      reconcileFrp(records, cfg, deps, { checkpoint }),
  };
}

function freePort(): Promise<number> {
  return new Promise((resolve, reject) => {
    const server = createServer();
    server.once('error', reject);
    server.listen(0, '127.0.0.1', () => {
      const { port } = server.address() as { port: number };
      server.close(() => resolve(port));
    });
  });
}

/** `runner_started`: token, binary, config, then frpc under supervision. */
export async function startManagedFrp(ctx: RunnerContext): Promise<
  | {
      transport: PortsTransport;
      stateHome: string;
      stop(): Promise<void>;
    }
  | undefined
> {
  if (!ctx.preview) return undefined;
  const dir = managedDir(ctx.home, ctx.conductorId);
  const failed = join(dir, START_ERROR);
  try {
    const started = await start(ctx, ctx.preview, dir);
    await rm(failed, { force: true });
    return started;
  } catch (error) {
    // Without a pid file the check would read "runner not running"; this says why.
    await mkdir(dir, { recursive: true, mode: 0o700 });
    await writeFile(
      failed,
      error instanceof Error ? error.message : String(error),
      { mode: 0o600 },
    );
    throw error;
  }
}

/** Why the last managed start failed; removed by the next successful one. */
const START_ERROR = 'frpc.error';

async function start(
  ctx: RunnerContext,
  preview: PreviewAccess,
  dir: string,
): Promise<
  | { transport: PortsTransport; stateHome: string; stop(): Promise<void> }
  | undefined
> {
  const got = await ensureToken(dir, preview);
  if (!got) return undefined;
  const binary = await ensureFrpc({
    platform: process.platform,
    arch: process.arch,
    cacheDir: process.env.XDG_CACHE_HOME || join(homedir(), '.cache'),
    fetch: async (url) => {
      const res = await fetch(url, { signal: AbortSignal.timeout(120_000) });
      if (!res.ok) throw new Error(`frpc download failed: HTTP ${res.status}`);
      return new Uint8Array(await res.arrayBuffer());
    },
  });
  const admin = {
    port: await freePort(),
    password: randomBytes(24).toString('base64url'),
  };
  const config = await writeManagedConfig(dir, got.session, got.token, admin);
  const supervisor = await superviseFrpc({
    binary,
    config,
    dir,
    logger: ctx.logger,
  });
  ctx.logger.info(
    { zone: got.session.zone, server: got.session.server_addr },
    `preview tunnel: frpc started for zone ${got.session.zone}`,
  );
  return {
    transport: managedTransport(
      dir,
      ctx.conductorId,
      got.session,
      preview,
      admin,
    ),
    stateHome: dir,
    stop: () => supervisor.stop(),
  };
}

/** `runner_check`: the tunnel row, none without a server zone. */
export async function checkManagedFrp(
  ctx: RunnerContext,
): Promise<{ text: string; ok: boolean }[]> {
  if (!ctx.preview) return [];
  const session = await ctx.preview.session(false);
  if (session.zone === null) return [];
  const failed = await readFile(
    join(managedDir(ctx.home, ctx.conductorId), START_ERROR),
    'utf8',
  ).catch(() => undefined);
  if (failed !== undefined)
    return [{ text: `tunnel: frpc not started: ${failed}`, ok: false }];
  const status: TunnelStatus = await tunnelStatus(
    managedDir(ctx.home, ctx.conductorId),
  );
  const server = `${session.server_addr}:${session.server_port}`;
  switch (status.kind) {
    case 'ok':
      return [
        {
          text: `tunnel: ok — frpc running, logged in, zone ${session.zone}`,
          ok: true,
        },
      ];
    case 'stopped':
      return [
        {
          text: `tunnel: runner not running, frpc stopped (zone ${session.zone})`,
          ok: true,
        },
      ];
    case 'starting':
      return [
        {
          text: `tunnel: frpc running, not logged in yet (zone ${session.zone})`,
          ok: true,
        },
      ];
    case 'refused':
      return [{ text: `tunnel: cannot log in: ${status.reason}`, ok: false }];
    case 'unreachable':
      return [
        {
          text: `tunnel: server unreachable: ${server} (${status.reason})`,
          ok: false,
        },
      ];
    case 'dead':
      return [{ text: 'tunnel: frpc not running', ok: false }];
  }
}
