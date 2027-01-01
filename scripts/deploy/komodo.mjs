// The Komodo API calls the release scripts share. Env: KOMODO_URL, KOMODO_API_KEY, KOMODO_API_SECRET.
import { setTimeout as sleep } from 'node:timers/promises';

export async function api(path, type, params) {
  const response = await fetch(`${process.env.KOMODO_URL}/${path}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Api-Key': process.env.KOMODO_API_KEY ?? '', 'X-Api-Secret': process.env.KOMODO_API_SECRET ?? '' },
    body: JSON.stringify({ type, params }), signal: AbortSignal.timeout(30_000),
  });
  if (!response.ok) throw new Error(`${type}: HTTP ${response.status}`);
  return response.json();
}

/** Starts an execution and waits for its finished update. */
export async function execute(type, params, minutes) {
  const started = await api('execute', type, params);
  const id = started.id || started._id?.$oid;
  if (!id) throw new Error(`${type} returned no update ID`);
  for (let attempt = 0; attempt < minutes * 12; attempt++) {
    const update = await api('read', 'GetUpdate', { id });
    if (update.status === 'Complete') return { id, ...update };
    if (!['Queued', 'InProgress'].includes(update.status)) throw new Error(`Unexpected ${type} status: ${update.status}`);
    await sleep(5000);
  }
  throw new Error(`${type} timed out`);
}

/** Runs `site <command>` (scripts/deploy/site.sh) on the stack, prints its output and throws when it fails. */
export async function runSite(stack, command, { pull = false } = {}) {
  const update = await execute('RunStackService', { stack, service: 'site', command: [command], no_tty: true, pull }, 30);
  // Job logs may be public: print the command's own output, the last entry, and failed entries only.
  for (const log of (update.logs ?? []).filter((log, index, logs) => log.success === false || index === logs.length - 1))
    console.log(`----- site ${command}: ${log.stage}\n${log.stdout ?? ''}${log.stderr ?? ''}-----`);
  if (update.success !== true) throw new Error(`site ${command} failed: ${update.id}`);
}
