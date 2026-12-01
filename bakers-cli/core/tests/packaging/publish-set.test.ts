import { expect, it } from 'vitest';
// @ts-expect-error Release tooling is executable JavaScript.
import { publishSet, releaseVersion } from '../../../scripts/publish-set.mjs';

it('resumes a partial upload without republishing immutable versions or advertising an incomplete set', async () => {
  const stored = new Map<string, string>();
  const tags = new Map<string, string>();
  let fail = true;
  const writes: string[] = [];
  const registry = {
    integrity: async (name: string) => stored.get(name),
    current: async () => undefined,
    publish: async (pkg: { name: string; integrity: string }) => {
      if (pkg.name === 'second' && fail) throw new Error('network');
      if (stored.has(pkg.name)) throw new Error('immutable');
      stored.set(pkg.name, pkg.integrity);
      writes.push(pkg.name);
    },
    promote: async (name: string, version: string) => tags.set(name, version),
  };
  const packages = [
    { name: 'first', integrity: 'sha512-one' },
    { name: 'second', integrity: 'sha512-two' },
  ];
  await expect(
    publishSet(packages, '1.0.1-next.1', 'next', registry),
  ).rejects.toThrow('network');
  expect(tags.size).toBe(0);
  fail = false;
  await publishSet(packages, '1.0.1-next.1', 'next', registry);
  expect(writes).toEqual(['first', 'second']);
  expect([...tags.values()]).toEqual(['1.0.1-next.1', '1.0.1-next.1']);
});

it('rejects mismatched existing bytes and channel rollback before publishing', async () => {
  let writes = 0;
  const registry = {
    integrity: async () => 'sha512-other',
    current: async () => undefined,
    publish: async () => {
      writes++;
    },
    promote: async () => {
      writes++;
    },
  };
  await expect(
    publishSet(
      [{ name: 'pkg', integrity: 'sha512-local' }],
      '1.0.1-next.1',
      'next',
      registry,
    ),
  ).rejects.toThrow('integrity');
  registry.integrity = async () => 'sha512-local';
  await expect(
    publishSet(
      [{ name: 'pkg', integrity: 'sha512-local' }],
      '1.0.1-next.1',
      'next',
      { ...registry, current: async () => '1.0.1-next.2' },
    ),
  ).rejects.toThrow('backwards');
  expect(writes).toBe(0);
});

it('refuses a next version below latest before any write', async () => {
  let writes = 0;
  const registry = {
    integrity: async () => undefined,
    current: async (_name: string, tag: string) =>
      tag === 'latest' ? '1.0.1' : undefined,
    publish: async () => {
      writes++;
    },
    promote: async () => {
      writes++;
    },
  };
  await expect(
    publishSet(
      [{ name: 'pkg', integrity: 'sha512-local' }],
      '1.0.1-next.1',
      'next',
      registry,
    ),
  ).rejects.toThrow('below latest');
  expect(writes).toBe(0);
});

it('moves a lower next along with a stable latest publish', async () => {
  const tags = new Map<string, string>();
  const registry = (next: string) => ({
    integrity: async () => 'sha512-local',
    current: async (_name: string, tag: string) =>
      tag === 'next' ? next : '1.0.0',
    publish: async () => {},
    promote: async (_name: string, version: string, tag: string) =>
      tags.set(tag, version),
  });
  const pkg = [{ name: 'pkg', integrity: 'sha512-local' }];
  await publishSet(pkg, '1.1.0', 'latest', registry('1.0.1-next.3'));
  expect(Object.fromEntries(tags)).toEqual({ latest: '1.1.0', next: '1.1.0' });
  tags.clear();
  await publishSet(pkg, '1.1.0', 'latest', registry('1.1.1-next.1'));
  expect(Object.fromEntries(tags)).toEqual({ latest: '1.1.0' });
});

it('re-allocates a next plan made stale by a stable release', async () => {
  // A stable release published 0.18.0 and moved next to it after this next run planned 0.17.1-next.3.
  const tags = new Map<string, string>([
    ['latest', '0.18.0'],
    ['next', '0.18.0'],
  ]);
  const registry = {
    current: async (_name: string, tag: string) => tags.get(tag),
    versions: async () => [
      '0.17.0',
      '0.17.1-next.1',
      '0.17.1-next.2',
      '0.18.0',
    ],
    integrity: async () => undefined,
    publish: async () => {},
    promote: async (_name: string, version: string, tag: string) =>
      tags.set(tag, version),
  };
  const version = await releaseVersion(
    '0.17.1-next.3',
    'next',
    ['pkg'],
    registry,
  );
  expect(version).toBe('0.18.1-next.1');
  await publishSet(
    [{ name: 'pkg', integrity: 'sha512-local' }],
    version,
    'next',
    registry,
  );
  expect(Object.fromEntries(tags)).toEqual({
    latest: '0.18.0',
    next: '0.18.1-next.1',
  });
});

it('keeps a next plan that no stable release overtook, and every latest plan', async () => {
  const registry = {
    current: async (_name: string, tag: string) =>
      tag === 'latest' ? '0.17.0' : '0.17.1-next.2',
    versions: async () => {
      throw new Error('versions must not be read for a fresh plan');
    },
  };
  expect(await releaseVersion('0.17.1-next.3', 'next', ['pkg'], registry)).toBe(
    '0.17.1-next.3',
  );
  expect(await releaseVersion('0.18.0', 'latest', ['pkg'], registry)).toBe(
    '0.18.0',
  );
});
