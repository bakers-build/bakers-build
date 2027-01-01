import { existsSync, realpathSync } from 'node:fs';
import { homedir } from 'node:os';
import { basename, dirname, join, relative, resolve, sep } from 'node:path';
import { requireRows } from '@bakers-build/addon-herdr/shared';
import { type HcExec, HcRequestError, hcRequest } from './hc-request.js';

/** For the whole close, since the worktree's removal waits for it. */
const CLOSE_LIMIT_MS = 30_000;
const WRITE_TRIES = 3;

/** herdr-app's document: its spaces, with fields of newer builds kept as they are. */
interface AppDocument {
  spaces?: Array<{ id?: unknown } | null>;
}

interface Terminal {
  address: string;
  state: string;
  cwd?: string;
  foreground?: { cwd?: string } | null;
  labels?: Record<string, string>;
}

type Request = (method: string, params: object) => Promise<unknown>;

/** `path` without `~`, symlinks or a trailing slash; the end of it may be gone. */
function realFolder(path: string): string {
  const full = resolve(path.replace(/^~(?=\/|$)/, homedir()));
  return existsSync(full)
    ? realpathSync(full)
    : join(realFolder(dirname(full)), basename(full));
}

function isIn(folder: string, worktree: string): boolean {
  const path = relative(worktree, realFolder(folder));
  return path !== '..' && !path.startsWith(`..${sep}`);
}

/** `machine/t7` runs on another machine. */
const isRemote = (address: string) => address.includes('/');

const isLive = (t?: Terminal) => !!t && t.state !== 'finished';

/** The terminals a space shows, in document order, floating ones after the panes they float over. */
function shownTerminals(node: unknown): string[] {
  if (typeof node !== 'object' || node === null) return [];
  // The core may store keys alphabetically, `floating` ahead of `root`.
  const { content, floating, ...rest } = node as {
    content?: { terminal?: unknown } | null;
    floating?: unknown;
  };
  return [
    ...(typeof content?.terminal === 'string' ? [content.terminal] : []),
    ...Object.values(rest).flatMap(shownTerminals),
    ...shownTerminals(floating),
  ];
}

/** Takes the worktree's spaces out of the document; resolves with the terminals to end. */
async function removeSpaces(
  request: Request,
  worktree: string,
): Promise<string[]> {
  for (let attempt = 1; ; attempt++) {
    const { value, version } = (await request('doc.get', {
      name: 'herdr-app',
    })) as { value: AppDocument | null; version: number };
    if (!Array.isArray(value?.spaces) || !value.spaces.length) return [];
    const listed = (await request('terminal.list', { all: true })) as {
      terminals?: unknown;
    } | null;
    const terminals = requireRows(
      listed?.terminals,
      'address',
      'state',
    ) as unknown as Terminal[];
    const byAddress = new Map(terminals.map((t) => [t.address, t]));

    const closing = value.spaces.filter((space) => {
      const shown = shownTerminals(space);
      const live = shown.find((a) => isRemote(a) || isLive(byAddress.get(a)));
      if (live && isRemote(live)) return false;
      const first = byAddress.get(
        live ?? shown.find((a) => byAddress.has(a)) ?? '',
      );
      const folder = first?.foreground?.cwd || first?.cwd;
      return !!folder && isIn(folder, worktree);
    });
    if (!closing.length) return [];
    const kept = value.spaces.filter((space) => !closing.includes(space));
    try {
      await request('doc.set', {
        name: 'herdr-app',
        version,
        value: { ...value, spaces: kept },
      });
    } catch (err) {
      const conflict = err instanceof HcRequestError && err.kind === 'conflict';
      if (conflict && attempt < WRITE_TRIES) continue;
      throw err;
    }
    const ids = new Set(closing.map((space) => space?.id));
    const labelled = terminals.filter((t) => {
      const space = t.labels?.['herdr.space'];
      return isLive(t) && !!space && ids.has(space);
    });
    const stays = new Set(shownTerminals(kept));
    return [
      ...new Set([
        ...shownTerminals(closing).filter(
          (a) => byAddress.get(a)?.state !== 'finished',
        ),
        ...labelled.map((t) => t.address),
      ]),
    ].filter((address) => !stays.has(address) && !isRemote(address));
  }
}

/**
 * Closes the herdr-app spaces whose first terminal is in `worktreePath` and
 * ends their terminals, without the app: an open one follows the document.
 */
export async function closeSpaces(
  hc: HcExec,
  worktreePath: string,
): Promise<void> {
  const signal = AbortSignal.timeout(CLOSE_LIMIT_MS);
  const request: Request = (method, params) =>
    hcRequest(hc, method, params, signal);
  try {
    const doomed = await removeSpaces(request, realFolder(worktreePath));
    const failed: string[] = [];
    await Promise.all(
      doomed.map(async (terminal) => {
        try {
          await request('terminal.kill', { terminal });
        } catch (err) {
          if (err instanceof HcRequestError && err.kind === 'not_found') return;
          failed.push(`${terminal} (${String(err)})`);
        }
      }),
    );
    if (failed.length)
      throw new Error(`terminals may still be running: ${failed.join(', ')}`);
  } catch (err) {
    // An `hc` without documents has no herdr-app spaces.
    if (err instanceof HcRequestError && err.kind === 'unknown_method') return;
    if (signal.aborted)
      throw new Error(
        `hc took longer than ${CLOSE_LIMIT_MS / 1000} s: ${String(err)}`,
      );
    throw err;
  }
}
