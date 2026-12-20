import { describe, expect, it } from 'vitest';
import { runtimes, scopes } from '../src/preset.js';

describe('runtime-docker preset', () => {
  it('contributes one isolating runtime, machine scope only', async () => {
    const list = await runtimes?.([], { docker: 'podman' });
    expect(list).toHaveLength(1);
    expect(list?.[0]).toMatchObject({
      kind: 'runtime',
      id: 'docker',
      isolates: true,
      boundary: 'container',
      environment: 'host',
    });
    expect(scopes).toEqual(['machine']);
  });

  it('hands the shared clone option to the workspace only when set', async () => {
    expect((await runtimes?.([], { shared: true }))?.[0]?.shared).toBe(true);
    expect((await runtimes?.([], { shared: false }))?.[0]?.shared).toBe(false);
    expect((await runtimes?.([], {}))?.[0]?.shared).toBeUndefined();
    expect((await runtimes?.([], { prompt: 'Sandbox.' }))?.[0]?.prompt).toBe(
      'Sandbox.',
    );
    expect((await runtimes?.([], {}))?.[0]?.prompt).toBeUndefined();
    const { readFileSync } = await import('node:fs');
    const schema = JSON.parse(
      readFileSync(new URL('../options.schema.json', import.meta.url), 'utf8'),
    );
    expect(Object.keys(schema.properties).sort()).toEqual([
      'docker',
      'egress',
      'mounts',
    ]);
    // `image` and `shared` are the runtime slot's keys (`runtime` block).
    expect(schema.$ref).toBe(
      'https://bakers.build/schema/runtime-options.schema.json',
    );
    const { coreSchemaPath } = await import('@bakers-build/core');
    const slot = JSON.parse(
      readFileSync(coreSchemaPath('runtime-options.schema.json'), 'utf8'),
    );
    expect(Object.keys(slot.properties).sort()).toEqual([
      'image',
      'network',
      'prompt',
      'shared',
    ]);
    expect(slot.properties.shared).toMatchObject({
      type: 'boolean',
      default: false,
    });
  });

  it('resolves the CLI build and the shipped image directory', async () => {
    const { pluginPaths } = await import('../src/index.js');
    const { cliRoot, packageDir } = pluginPaths();
    expect(packageDir.endsWith('addons/runtime-docker')).toBe(true);
    expect(packageDir.startsWith(cliRoot)).toBe(true);
    expect(cliRoot.length).toBeGreaterThan(1);
  });
});

describe('cliRootOf', () => {
  it('is the common ancestor, widened to the outermost node_modules', async () => {
    const { cliRootOf } = await import('../src/index.js');
    expect(
      cliRootOf('/opt/cli/addons/rd', '/opt/cli/conductor', '/home/op'),
    ).toBe('/opt/cli');
    expect(
      cliRootOf(
        '/g/lib/node_modules/a/node_modules/rd',
        '/g/lib/node_modules/c',
        '/home/op',
      ),
    ).toBe('/g/lib/node_modules');
  });

  it('stops at the CLI package of a global install, never the whole prefix', async () => {
    const { cliRootOf } = await import('../src/index.js');
    const cli = '/usr/local/lib/node_modules/@bakers-build/bakers';
    expect(
      cliRootOf(
        `${cli}/node_modules/@bakers-build/addon-runtime-docker`,
        `${cli}/node_modules/@bakers-build/conductor`,
        '/home/op',
      ),
    ).toBe(cli);
  });

  it('refuses a root that would expose the operator home', async () => {
    const { cliRootOf } = await import('../src/index.js');
    for (const [a, b] of [
      ['/opt/cli/rd', '/srv/conductor'],
      ['/home/op/dev/rd', '/home/op/.npm/conductor'],
      ['/home/op/dev/rd', '/home/other/conductor'],
    ])
      expect(() => cliRootOf(a as string, b as string, '/home/op')).toThrow(
        /would mount/,
      );
  });
});

describe('imageVersion', () => {
  it('changes when a shipped image file changes', async () => {
    const { mkdtempSync, mkdirSync, writeFileSync } = await import('node:fs');
    const { tmpdir } = await import('node:os');
    const { join } = await import('node:path');
    const { imageVersion } = await import('../src/index.js');
    const dir = mkdtempSync(join(tmpdir(), 'bb-image-'));
    mkdirSync(join(dir, 'image'));
    writeFileSync(join(dir, 'image/Dockerfile'), 'FROM x');
    writeFileSync(join(dir, 'image/proxy.mjs'), 'a');
    const first = imageVersion(dir, '1.2.3');
    expect(first).toMatch(/^1\.2\.3-[0-9a-f]{12}$/);
    writeFileSync(join(dir, 'image/proxy.mjs'), 'b');
    expect(imageVersion(dir, '1.2.3')).not.toBe(first);
  });
});
