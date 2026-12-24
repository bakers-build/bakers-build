import { spawn } from 'node:child_process';
import {
  type BbCommandHost,
  createBbConnectionClient,
  discoverBbWorkspaces,
  loadBbConfig,
  resolveWorkspaceSelector,
} from '@bakers-build/core';
import open from 'open';
import { INSTALL, localState, tailscale } from './vpn.js';

interface UpOptions {
  workspace?: string;
  config?: string;
  connection?: string;
}

/** Joins this computer to a workspace's private network, as the person who signs in; an existing sign-in stays. */
export async function runUp(
  host: BbCommandHost,
  log: (line: string) => void,
  options: UpOptions,
): Promise<void> {
  const login = await loginServer(host, options);
  if (!(await tailscale(['version'])).ok)
    throw new Error(
      `The tailscale client is not installed. To use it, ${INSTALL}`,
    );
  const local = await localState(login);
  if ('error' in local)
    throw new Error(
      `tailscale does not answer: ${local.error || 'is its service running?'}`,
    );
  if (local.other !== undefined)
    throw new Error(
      `This computer is signed in to another network, ${local.other || 'Tailscale'}. To join ${login}, run \`tailscale logout\` first.`,
    );
  if (local.running) {
    log(`This computer is already connected to ${login}.`);
    return;
  }
  // Without flags it changes no setting, but tailscale refuses that once the sign-in expired.
  const kept = local.signedIn && local.status.BackendState !== 'NeedsLogin';
  await up(kept ? ['up'] : ['up', '--login-server', login]);
  log(`Connected to ${login}.`);
}

/** The VPN login server of the chosen workspace, else the only one its workspaces name; several may share it. */
async function loginServer(
  host: BbCommandHost,
  options: UpOptions,
): Promise<string> {
  const connection = await loadBbConfig(host, {
    ...(options.config ? { explicit: options.config } : {}),
    ...(options.connection ? { connection: options.connection } : {}),
  });
  const workspaces = await discoverBbWorkspaces(connection);
  const client = await createBbConnectionClient(connection);
  const read = async (id: string) => {
    const answer = (await client.get(`/bb_workspace/bb_workspace/${id}`)) as {
      data?: { attributes?: { vpn_login_server?: string | null } };
    };
    return answer.data?.attributes?.vpn_login_server || undefined;
  };

  const selector = options.workspace ?? connection.workspace_id;
  if (selector !== undefined) {
    const id = resolveWorkspaceSelector(workspaces, selector).toLowerCase();
    const chosen = workspaces.find((workspace) => workspace.id === id);
    // The selector takes any UUID as it is, also one this account cannot read.
    if (!chosen) throw new Error(`Unknown workspace "${selector}".`);
    const login = await read(id);
    if (!login)
      throw new Error(
        `The workspace ${chosen.name} has no VPN login server, so there is no network to join.`,
      );
    return login;
  }

  const found: { label: string; login: string }[] = [];
  for (const { id, name } of workspaces) {
    const login = await read(id);
    if (login) found.push({ label: `${name} (${id})`, login });
  }
  const [only, ...more] = new Set(found.map(({ login }) => login));
  if (!only)
    throw new Error(
      'None of your workspaces has a VPN login server, so there is no network to join.',
    );
  if (more.length)
    throw new Error(
      `Several workspaces have a VPN login server: ${found.map(({ label }) => label).join(', ')}. Choose one with --workspace <name|uuid>.`,
    );
  return only;
}

/** Passes tailscale's own output through and also opens the sign-in link in it. */
function up(args: string[]): Promise<void> {
  return new Promise((resolve, reject) => {
    const child = spawn('tailscale', args, {
      stdio: ['inherit', 'pipe', 'pipe'],
    });
    let seen = '';
    let opened = false;
    const pass = (to: NodeJS.WriteStream) => (chunk: Buffer) => {
      to.write(chunk);
      if (opened) return;
      seen += chunk.toString();
      const link = /To authenticate, visit:\s+(https:\/\/\S+)\s/.exec(
        seen,
      )?.[1];
      if (!link) return;
      opened = true;
      // The link is shown too, so a computer without a browser goes on.
      open(link).catch(() => {});
    };
    child.stdout.on('data', pass(process.stdout));
    child.stderr.on('data', pass(process.stderr));
    child.once('error', reject);
    child.once('close', (code) =>
      code === 0
        ? resolve()
        : reject(new Error('tailscale up failed, see its message above.')),
    );
  });
}
