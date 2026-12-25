import { readFileSync } from 'node:fs';
import { afterEach, expect, it, vi } from 'vitest';
import { runtimeMicrosandbox } from '../src/index.js';
import { hooks, runtimes, scopes } from '../src/preset.js';

afterEach(() => vi.unstubAllEnvs());

it('contributes an isolating runtime only at machine scope', () => {
  expect(scopes).toEqual(['machine']);
  const plugins = runtimes!([], {});
  expect(plugins).toHaveLength(1);
  expect(plugins[0]).toMatchObject({
    kind: 'runtime',
    id: 'microsandbox',
    isolates: true,
    boundary: 'microvm',
    environment: 'run',
    // Its env file would hand undeclared values to the VM in plain text.
    runtimeEnvFile: false,
  });
  expect(runtimes!([], { shared: true })[0]?.shared).toBe(true);
  expect(runtimes!([], {})[0]?.shared).toBeUndefined();
  expect(runtimes!([], { prompt: 'Sandbox.' })[0]?.prompt).toBe('Sandbox.');
  expect(runtimes!([], {})[0]?.prompt).toBeUndefined();
});

it('answers the port hooks', () => {
  expect(hooks!([], {}).map(({ id }) => id)).toEqual(['runtime-microsandbox']);
});

it('declares its options, the slot keys by reference', () => {
  const schema = JSON.parse(
    readFileSync(new URL('../options.schema.json', import.meta.url), 'utf8'),
  );
  expect(Object.keys(schema.properties).sort()).toEqual([
    'allowHosts',
    'cpus',
    'image',
    'kitArgs',
    'kits',
    'maxSandboxes',
    'memory',
    'msbHome',
    'network',
    'prompt',
    'readPaths',
    'rootDisk',
    'secrets',
    'shared',
    'trimPageCache',
    'warm',
  ]);
  // Still accepted, so a config that sets it loads.
  expect(schema.properties.maxSandboxes).toMatchObject({ deprecated: true });
  for (const key of ['image', 'network', 'prompt', 'shared'])
    expect(schema.properties[key].$ref).toBe(
      `https://bakers.build/schema/runtime-options.schema.json#/properties/${key}`,
    );
});

it('runs the preflight before any run starts', async () => {
  vi.stubEnv('MSB_HOME', '');
  await expect(
    runtimeMicrosandbox().createRuntime({} as never, {
      logger: console as never,
    }),
  ).rejects.toThrow(/runtime-microsandbox: /);
});
