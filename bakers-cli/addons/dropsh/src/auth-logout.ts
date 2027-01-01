import { readFile } from 'node:fs/promises';
import { homedir } from 'node:os';
import { isAbsolute, join } from 'node:path';
import type { Command } from 'commander';

/** Long enough for a slow server, short enough that logout never hangs. */
const TIMEOUT_MS = 5_000;

interface StoredSession {
  access_token?: unknown;
  refresh_token?: unknown;
}

/** dropsh's stored sessions of a host; dropsh exports no reader for them. */
async function storedSessions(baseUrl: string) {
  const config = process.env.XDG_CONFIG_HOME;
  const dir =
    config && isAbsolute(config) ? config : join(homedir(), '.config');
  try {
    const file = JSON.parse(
      await readFile(
        join(dir, 'dropsh', `${new URL(baseUrl).hostname}.json`),
        'utf8',
      ),
    );
    // dropsh still reads the older one-session file, so its logout clears it.
    return file.activeProvider
      ? {
          active: file.activeProvider,
          profiles: { [file.activeProvider]: { session: file.session } },
        }
      : file;
  } catch {
    return undefined; // Nothing stored, so nothing to revoke.
  }
}

/** The unverified claims of an access token, {} when it is no JWT. */
function claims(token: unknown): { aud?: unknown; sub?: unknown } {
  try {
    return (
      JSON.parse(
        Buffer.from(String(token).split('.')[1] ?? '', 'base64url').toString(),
      ) ?? {}
    );
  } catch {
    return {};
  }
}

/** Revokes a session's tokens; returns why it may still be valid, if so. */
async function revoke(
  baseUrl: string,
  session: StoredSession,
): Promise<string | undefined> {
  const client = [claims(session.access_token).aud].flat()[0];
  if (typeof client !== 'string') return 'its token names no client';
  let failure: string | undefined;
  // The refresh token first: with it, a revoked access token is renewed.
  for (const hint of ['refresh_token', 'access_token'] as const) {
    const token = session[hint];
    if (typeof token !== 'string') continue;
    try {
      const response = await fetch(`${baseUrl}/oauth/revoke`, {
        method: 'POST',
        body: new URLSearchParams({
          token,
          token_type_hint: hint,
          client_id: client,
        }),
        // A redirect could carry the token to another host.
        redirect: 'error',
        signal: AbortSignal.timeout(TIMEOUT_MS),
      });
      if (!response.ok) failure ??= `HTTP ${response.status}`;
    } catch {
      return 'the server could not be reached';
    }
  }
  return failure;
}

/**
 * `auth logout` also signs out on the server: dropsh only clears its store, and
 * hands a provider's `logout` no session to revoke. A failed revoke never
 * blocks the local logout; it is reported with the page that signs out there.
 */
export function revokeOnLogout(
  program: Command,
  connection: { site: { base_url: string } },
  stderr: (text: string) => void,
): void {
  program.commands
    .find((entry) => entry.name() === 'auth')
    ?.commands.find((entry) => entry.name() === 'logout')
    ?.hook('preAction', async (command) => {
      const { all, profile } = command.opts();
      const baseUrl = connection.site.base_url.replace(/\/+$/, '');
      const stored = await storedSessions(baseUrl);
      const names = all
        ? Object.keys(stored?.profiles ?? {})
        : [profile ?? stored?.active];
      await Promise.all(
        names.map(async (name) => {
          const session = stored?.profiles?.[name]?.session;
          // A profile without tokens, such as basic auth, has nothing to revoke.
          if (!session?.access_token) return;
          const failure = await revoke(baseUrl, session);
          if (failure === undefined) return;
          const { sub } = claims(session.access_token);
          // Without a refresh token it is no device of that page, and ends soon.
          const page = `${baseUrl}/user${typeof sub === 'string' ? `/${encodeURIComponent(sub)}/devices` : ''}`;
          const way = session.refresh_token
            ? `Sign the device out at ${page}`
            : 'Its access token works until it expires.';
          stderr(
            `warning: '${name}' may still be signed in on the server (${failure}). ${way}\n`,
          );
        }),
      );
    });
}
