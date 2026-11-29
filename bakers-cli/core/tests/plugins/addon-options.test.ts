import { describe, expect, it } from 'vitest';
import { layerOptions } from '../../src/index.js';

// One layering rule for addon options: levels weakest first, merged key by
// key; the stronger level wins each key it sets.

const P = 'project addon';
const M = 'machine addon';

describe('layerOptions', () => {
  it('a key the machine sets wins over every project level', () => {
    const { value, sources, lost } = layerOptions([
      { level: 'project slot', value: { shared: true } },
      { level: 'project addon', value: { image: 'p:1', shared: false } },
      { level: 'project alias', value: { image: 'p:2' } },
      { level: 'machine slot', value: { shared: true } },
      { level: 'machine alias', value: { image: 'm:1' } },
    ]);
    expect(value).toEqual({ shared: true, image: 'm:1' });
    expect(sources).toEqual({ shared: 'machine slot', image: 'machine alias' });
    // Every overridden value, with the level that beat it.
    expect(lost).toEqual([
      {
        path: 'shared',
        value: true,
        level: 'project slot',
        by: 'project addon',
      },
      {
        path: 'image',
        value: 'p:1',
        level: 'project addon',
        by: 'project alias',
      },
      {
        path: 'shared',
        value: false,
        level: 'project addon',
        by: 'machine slot',
      },
      {
        path: 'image',
        value: 'p:2',
        level: 'project alias',
        by: 'machine alias',
      },
    ]);
  });

  it('a key the machine omits takes the project value', () => {
    const { value, sources } = layerOptions([
      { level: P, value: { image: 'ghcr.io/acme/php:8.3' } },
      { level: M, value: { docker: 'podman' } },
    ]);
    expect(value).toEqual({ image: 'ghcr.io/acme/php:8.3', docker: 'podman' });
    expect(sources).toEqual({ image: P, docker: M });
  });

  it('plain objects merge recursively', () => {
    const { value, sources } = layerOptions([
      {
        level: P,
        value: { sandbox: { deny_read: ['a'], allow_write: ['x'] } },
      },
      { level: M, value: { sandbox: { deny_read: ['b'] } } },
    ]);
    expect(value).toEqual({
      sandbox: { deny_read: ['b'], allow_write: ['x'] },
    });
    expect(sources).toEqual({
      'sandbox.deny_read': M,
      'sandbox.allow_write': P,
    });
  });

  it("'$inherit' in a machine list keeps the project entries, once each", () => {
    const { value, lost } = layerOptions([
      { level: P, value: { mounts: ['/srv/a', '/srv/b'] } },
      { level: M, value: { mounts: ['/srv/b', '$inherit', '/srv/c'] } },
    ]);
    expect(value).toEqual({ mounts: ['/srv/b', '/srv/a', '/srv/c'] });
    expect(lost).toEqual([]);
  });

  it('a list without $inherit replaces the lower list', () => {
    const { value, lost } = layerOptions([
      { level: P, value: { mounts: ['/srv/a'] } },
      { level: M, value: { mounts: ['/srv/c'] } },
    ]);
    expect(value).toEqual({ mounts: ['/srv/c'] });
    expect(lost).toEqual([
      { path: 'mounts', value: ['/srv/a'], level: P, by: M },
    ]);
  });

  it("'$inherit' with nothing below stays for the addon's own default", () => {
    const { value } = layerOptions([
      { level: P, value: { deny_read: ['$inherit', '~/.aws'] } },
    ]);
    expect(value).toEqual({ deny_read: ['$inherit', '~/.aws'] });
  });

  it('an object carrying use replaces the lower one whole', () => {
    const { value, lost } = layerOptions([
      { level: P, value: { transport: { use: 'p', with: { zone: 'z' } } } },
      { level: M, value: { transport: { use: 'm' } } },
    ]);
    expect(value).toEqual({ transport: { use: 'm' } });
    expect(lost).toEqual([
      {
        path: 'transport',
        value: { use: 'p', with: { zone: 'z' } },
        level: P,
        by: M,
      },
    ]);
  });

  it('lists of keyed objects merge by key, stronger entries first', () => {
    const { value, lost } = layerOptions([
      {
        level: P,
        value: {
          services: [
            { key: 'docs', match: 'project' },
            { key: 'api', match: 'express' },
          ],
        },
      },
      { level: M, value: { services: [{ key: 'docs', match: 'machine' }] } },
    ]);
    expect(value).toEqual({
      services: [
        { key: 'docs', match: 'machine' },
        { key: 'api', match: 'express' },
      ],
    });
    expect(lost).toEqual([
      {
        path: 'services[docs]',
        value: { key: 'docs', match: 'project' },
        level: P,
        by: M,
      },
    ]);
  });

  it('an equal value moves its source without a lost entry', () => {
    const { sources, lost } = layerOptions([
      { level: P, value: { all_node: true } },
      { level: M, value: { all_node: true } },
    ]);
    expect(sources).toEqual({ all_node: M });
    expect(lost).toEqual([]);
  });

  it('absent levels change nothing; none at all is undefined', () => {
    expect(layerOptions([]).value).toBeUndefined();
    expect(
      layerOptions([
        { level: P, value: undefined },
        { level: M, value: { a: 1 } },
      ]).value,
    ).toEqual({ a: 1 });
  });

  it('never changes the values it reads', () => {
    const project = { list: ['a'], nested: { x: 1 } };
    const machine = { list: ['$inherit', 'b'], nested: { y: 2 } };
    layerOptions([
      { level: P, value: project },
      { level: M, value: machine },
    ]);
    expect(project).toEqual({ list: ['a'], nested: { x: 1 } });
    expect(machine).toEqual({ list: ['$inherit', 'b'], nested: { y: 2 } });
  });

  // The cases the ports addon's own mergeWith covered (machine over project).
  describe('ports, in both scopes', () => {
    const merged = (project: unknown, machine: unknown) =>
      layerOptions([
        { level: P, value: project },
        { level: M, value: machine },
      ]).value as Record<string, unknown>;

    it('machine transport-only with keeps project services', () => {
      expect(
        merged(
          { services: [{ key: 'docs', match: 'vitepress' }] },
          { transport: { use: 'machine-t' } },
        ),
      ).toEqual({
        services: [{ key: 'docs', match: 'vitepress' }],
        transport: { use: 'machine-t' },
      });
    });

    it('machine all_node false overrides project true', () => {
      expect(merged({ all_node: true }, { all_node: false }).all_node).toBe(
        false,
      );
    });

    it('project all_node applies when machine has none', () => {
      expect(
        merged({ all_node: true }, { transport: { use: 'x' } }).all_node,
      ).toBe(true);
    });
  });
});
