#!/usr/bin/env node
import { readFileSync } from 'node:fs';
import { setTimeout as sleep } from 'node:timers/promises';
import { api, execute, runSite } from './komodo.mjs';

const [mode, stack, commit] = process.argv.slice(2);
const branch = { 'bakers-develop': 'next', 'bakers-prod': 'main' }[stack];
if (!['prepare', 'verify'].includes(mode) || !branch || !/^[a-f0-9]{40}$/.test(commit ?? ''))
  throw new Error('usage: github-stack.mjs <prepare|verify> <bakers-develop|bakers-prod> <tested commit>');
for (const key of ['KOMODO_URL', 'KOMODO_API_KEY', 'KOMODO_API_SECRET'])
  if (!process.env[key]) throw new Error(`Missing ${key}`);
function source(config, expectedBranch) {
  if (config.git_provider !== 'github.com' || config.repo !== 'bakers-build/bakers-build' || config.branch !== expectedBranch)
    throw new Error('Komodo repository/branch does not match the GitHub cutover configuration');
}
async function syncStack() {
  const update = await execute('RunSync', { sync: 'bakers', resource_type: 'Stack', resources: [stack] }, 10);
  if (update.success === true) return true;
  console.error(`Resource Sync failed: ${update.id}`);
  // Job logs may be public: print only the failed entries.
  for (const log of update.logs ?? [])
    if (log.success === false) console.error(`${log.stage}: ${log.stderr || log.stdout}`);
  return false;
}
if (mode === 'prepare') {
  source((await api('read', 'GetResourceSync', { sync: 'bakers' })).config, 'next');
  // Komodo runs one sync at a time and fails a second one, e.g. from an overlapping release of the other branch.
  for (let attempt = 1; !(await syncStack()); attempt++) {
    if (attempt === 3) throw new Error('Resource Sync failed 3 times');
    await sleep(Number(process.env.SYNC_RETRY_SECONDS ?? 15) * 1000);
  }
  const current = await api('read', 'GetStack', { stack });
  source(current.config, branch);
  const stackId = current.id || current._id?.$oid;
  if (!stackId) throw new Error('Stack has no ID');
  // Pin the versioned Compose source; a later branch push must not change this deployment.
  await api('write', 'UpdateStack', { id: stackId, config: { commit } });
}
const current = await api('read', 'GetStack', { stack });
source(current.config, branch);
if (current.config.commit !== commit) throw new Error('Stack source is not pinned to the tested commit');
// From the new image, before the deploy shuts the old version down: without a backup the release ends here.
if (mode === 'prepare') await runSite(stack, 'backup', { pull: true });
if (mode === 'verify') {
  const deployed = current.info?.deployed_hash;
  if (!deployed || deployed.length < 7 || !commit.startsWith(deployed)) throw new Error('Deployed Compose source differs from the tested commit');
  const images = new Map(readFileSync('gate-reports/registry.txt', 'utf8').trim().split('\n').map(line => {
    const [name, digest, imageId] = line.split(/\s+/);
    return [name, [digest?.split('@')[1], imageId]];
  }));
  const services = await api('read', 'ListStackServices', { stack });
  for (const name of ['php', 'nginx', 'docs']) {
    const actual = services.find(service => service.service === name)?.container?.image_id;
    if (!actual || !images.get(name)?.includes(actual)) throw new Error(`${name}: running image differs from verified registry image`);
  }
}
console.log(`${stack}: ${mode} verified for ${commit}`);
