import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
const { valid, gt, parse } = createRequire(new URL('../core/package.json', import.meta.url))('semver');

// A stable release on main can publish and move next while a next run waits to publish its plan;
// only then is the plan re-allocated, so a rerun otherwise resumes the same immutable version.
export async function releaseVersion(version, channel, names, registry) {
  if (channel !== 'next') return version;
  let stale = false;
  for (const name of names) {
    const latest = await registry.current(name, 'latest');
    if (valid(latest) && gt(latest, version)) stale = true;
  }
  if (!stale) return version;
  const versions = [];
  for (const name of names) versions.push(...(await registry.versions(name)));
  const { major, minor, patch } = parse(version);
  return execFileSync(process.execPath, [new URL('./next-version.mjs', import.meta.url).pathname, `${major}.${minor}.${patch}`], {
    input: JSON.stringify(versions), encoding: 'utf8',
  }).trim();
}

export async function publishSet(packages, version, channel, registry) {
  if (!valid(version) || !['next', 'latest'].includes(channel) || packages.length === 0)
    throw new Error('Invalid release set, version or channel');
  const pending = [];
  // Preflight the whole set before writing any immutable version or moving a channel.
  for (const pkg of packages) {
    const current = await registry.current(pkg.name, channel);
    if (current && (!valid(current) || gt(current, version)))
      throw new Error(`${pkg.name}: refusing to move ${channel} backwards`);
    const latest = channel === 'next' ? await registry.current(pkg.name, 'latest') : undefined;
    if (latest && (!valid(latest) || gt(latest, version)))
      throw new Error(`${pkg.name}: refusing next ${version} below latest ${latest}`);
    const integrity = await registry.integrity(pkg.name, version);
    if (integrity && integrity !== pkg.integrity)
      throw new Error(`${pkg.name}@${version}: published integrity differs`);
    if (!integrity) pending.push(pkg);
  }
  for (const pkg of pending) await registry.publish(pkg, version);
  for (const pkg of packages) await registry.promote(pkg.name, version, channel);
  if (channel !== 'latest') return;
  // next never trails latest, even when nothing is pushed to next after a release.
  for (const pkg of packages) {
    const next = await registry.current(pkg.name, 'next');
    if (!next || (valid(next) && gt(version, next))) await registry.promote(pkg.name, version, 'next');
  }
}
