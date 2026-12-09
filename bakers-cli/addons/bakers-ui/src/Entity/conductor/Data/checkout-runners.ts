// BAKERS-525 — the runners of the checkout `bakers ui` was opened in, read from
// its own `.bakers` configs and matched to their server records, so the
// project overview can start a runner that never registered.
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { inspectConfigSource, stemForConfigFile } from '@bakers-build/core';
import type { DropshClient } from '../../../types.js';
import { type ConductorRow, listConductorRowPage } from './conductors.js';

export type CheckoutRunnerStatus = 'never started' | 'offline' | 'online';

export interface CheckoutRunner {
  /** The config stem, as `BAKERS_CONDUCTOR` takes it (`conductor` = default). */
  stem: string;
  status: CheckoutRunnerStatus;
  record?: ConductorRow;
}

/** Git writes a `.git` FILE, not a directory, into a linked worktree. */
export function isLinkedWorktree(checkoutRoot: string): boolean {
  const git = join(checkoutRoot, '.git');
  return existsSync(git) && statSync(git).isFile();
}

/**
 * The stems in `bakersDir` whose config names `projectName`, sorted.
 *
 * shortcut: reads `project.name` statically, so a config that computes it
 * (e.g. `env()`) is not listed; evaluate the config if that case appears.
 */
export function checkoutVariants(
  bakersDir: string,
  projectName: string,
): string[] {
  return readdirSync(bakersDir)
    .filter((file) => {
      if (stemForConfigFile(file) === undefined) return false;
      const name = inspectConfigSource(
        readFileSync(join(bakersDir, file), 'utf8'),
      ).properties.get('project.name')?.value;
      return name === projectName;
    })
    .map((file) => stemForConfigFile(file) as string)
    .sort();
}

export async function readCheckoutRunners(input: {
  bakersDir: string | undefined;
  projectId: string;
  projectName: string;
  client: DropshClient;
  thisHostKey: string;
  now: number;
  listPage?: typeof listConductorRowPage;
}): Promise<CheckoutRunner[]> {
  const { bakersDir } = input;
  if (!bakersDir) return [];
  const checkoutRoot = resolve(dirname(bakersDir));
  if (isLinkedWorktree(checkoutRoot)) return [];
  const stems = checkoutVariants(bakersDir, input.projectName);
  if (stems.length === 0) return [];

  const listPage = input.listPage ?? listConductorRowPage;
  const records: ConductorRow[] = [];
  for (let page = 0; ; page += 1) {
    const result = await listPage(
      input.client,
      { now: input.now, exists: existsSync, thisHostKey: input.thisHostKey },
      { projectId: input.projectId },
      page,
    );
    records.push(...result.rows);
    if (!result.hasNext) break;
  }

  // The three values `bakers runner start` registers: machine, checkout, variant.
  // A legacy record still carries the `.bakers` dir as its workspace.
  const legacyRoot = resolve(bakersDir);
  return stems.map((stem) => {
    const record = records.find(
      (r) =>
        r.hostKey === input.thisHostKey &&
        r.workspaceRoot !== '' &&
        [checkoutRoot, legacyRoot].includes(resolve(r.workspaceRoot)) &&
        (r.conductorName ?? 'conductor') === stem,
    );
    if (!record) return { stem, status: 'never started' };
    return {
      stem,
      status: record.derivedStatus === 'online' ? 'online' : 'offline',
      record,
    };
  });
}
