import { readFileSync } from 'node:fs';
import { afterEach, expect, it, vi } from 'vitest';
import { runtimeMicrosandbox } from '../src/index.js';
import { runtimes, scopes } from '../src/preset.js';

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
    environment: 'host',
  });
  expect(runtimes!([], { shared: true })[0]?.shared).toBe(true);
  expect(runtimes!([], {})[0]?.shared).toBeUndefined();
  expect(runtimes!([], { prompt: 'Sandbox.' })[0]?.prompt).toBe('Sandbox.');
  expect(runtimes!([], {})[0]?.prompt).toBeUndefined();
});

it('declares readPaths, shared, prompt and msbHome as its only options', () => {
  const schema = JSON.parse(
    readFileSync(new URL('../options.schema.json', import.meta.url), 'utf8'),
  );
  expect(Object.keys(schema.properties).sort()).toEqual([
    'msbHome',
    'prompt',
    'readPaths',
    'shared',
  ]);
  expect(schema.properties.shared.$ref).toBe(
    'https://bakers.build/schema/runtime-options.schema.json#/properties/shared',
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
