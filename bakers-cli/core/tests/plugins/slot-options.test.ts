import { describe, expect, it } from 'vitest';
import { slotOptions } from '../../src/index.js';

const docker = ['image', 'shared', 'mounts'];

describe('slotOptions', () => {
  it('layers machine slot, entry with, then allowed project keys', () => {
    expect(
      slotOptions({
        keys: docker,
        machine: { image: 'base:1', shared: false },
        entry: { image: 'entry:1', mounts: ['/a'] },
        project: { image: 'php:8.3', shared: true },
        allow: ['image'],
      }),
    ).toEqual({
      value: { image: 'php:8.3', shared: false, mounts: ['/a'] },
      sources: { image: 'project', shared: 'machine' },
      rejected: [{ key: 'shared', value: true }],
    });
  });

  it('lets the entry with beat the machine slot', () => {
    const { value, sources } = slotOptions({
      keys: docker,
      machine: { image: 'base:1' },
      entry: { image: 'entry:1' },
    });
    expect(value).toEqual({ image: 'entry:1' });
    expect(sources).toEqual({ image: 'entry' });
  });

  it('merges plain objects per key and replaces lists', () => {
    const { value } = slotOptions({
      keys: ['permissions', 'sandbox'],
      machine: {
        permissions: 'sandbox',
        sandbox: { deny_read: ['~/.ssh'], network: ['a.example'] },
      },
      project: { sandbox: { network: ['b.example'] } },
      allow: ['sandbox'],
    });
    expect(value).toEqual({
      permissions: 'sandbox',
      sandbox: { deny_read: ['~/.ssh'], network: ['b.example'] },
    });
  });

  it('unions network.allow and network.ignore across layers, deduplicated', () => {
    const { value, sources } = slotOptions({
      keys: ['network'],
      machine: { network: { allow: ['mirror.local', 'a.example'] } },
      entry: { network: { ignore: ['one.one.one.one'] } },
      project: {
        network: { allow: ['a.example', 'getcomposer.org'], ignore: ['x.io'] },
      },
      allow: ['network'],
    });
    expect(value).toEqual({
      network: {
        allow: ['mirror.local', 'a.example', 'getcomposer.org'],
        ignore: ['one.one.one.one', 'x.io'],
      },
    });
    expect(sources).toEqual({ network: 'project' });
  });

  it('rejects every project key without allow', () => {
    const { value, rejected } = slotOptions({
      keys: docker,
      machine: { image: 'base:1' },
      project: { image: 'php:8.3' },
    });
    expect(value).toEqual({ image: 'base:1' });
    expect(rejected).toEqual([{ key: 'image', value: 'php:8.3' }]);
  });

  it('passes on only the keys the addon reads', () => {
    const { value, sources } = slotOptions({
      keys: ['shared', 'readPaths'],
      machine: { image: 'base:1', shared: true },
      entry: { readPaths: ['/opt'] },
      project: { image: 'php:8.3' },
      allow: ['image'],
    });
    expect(value).toEqual({ shared: true, readPaths: ['/opt'] });
    expect(sources).toEqual({ shared: 'machine' });
  });

  it('leaves value undefined when nothing is set', () => {
    expect(slotOptions({ keys: docker }).value).toBeUndefined();
  });
});
