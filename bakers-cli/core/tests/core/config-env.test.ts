import { chmodSync, mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { configExport, hideEnvValues } from '../../src/index.js';

// A config file's default export may be `({ env }) => ({ … })`.

const home = () => mkdtempSync(join(tmpdir(), 'bakers-config-env-'));
const put = (path: string, text: string) => {
  mkdirSync(join(path, '..'), { recursive: true });
  writeFileSync(path, text, { mode: 0o600 });
  chmodSync(path, 0o600);
};
const machine = (h: string) => join(h, '.bakers/.bakers.env');
const project = (h: string) => join(h, '.bakers/envs/project/.bakers-demo.env');

describe('configExport', () => {
  it('returns an object export unchanged without reading an env file', async () => {
    const h = home();
    put(machine(h), 'X=1\n');
    chmodSync(machine(h), 0o644); // a bad file must not matter
    const raw = { a: 1 };
    expect(await configExport(raw, { project: 'demo', home: h })).toBe(raw);
  });

  it('calls a function export with env reading shell, project file, machine file', async () => {
    const h = home();
    put(machine(h), 'CE_A=machine-a\nCE_B=machine-b\nCE_C=machine-c\n');
    put(project(h), 'CE_A=project-a\nCE_B=project-b\n');
    const read = new Set<string>();
    const out = await configExport(
      ({ env }: { env: (name: string) => string }) => ({
        with: { deep: [{ a: env('CE_A') }], b: env('CE_B'), c: env('CE_C') },
      }),
      { project: 'demo', home: h, shell: { CE_A: 'shell-a' }, read },
    );
    expect(out).toEqual({
      with: { deep: [{ a: 'shell-a' }], b: 'project-b', c: 'machine-c' },
    });
    expect([...read].sort()).toEqual(['CE_A', 'CE_B', 'CE_C']);
  });

  it('awaits an async function export', async () => {
    const h = home();
    put(machine(h), 'CE_ASYNC=async-value\n');
    const out = await configExport(
      async ({ env }: { env: (name: string) => string }) => ({
        v: env('CE_ASYNC'),
      }),
      { project: '', home: h, shell: {} },
    );
    expect(out).toEqual({ v: 'async-value' });
  });

  it('fails on an unset name, naming the variable and the files, never a value', async () => {
    const h = home();
    put(machine(h), 'CE_SET=set-value-xyz\n');
    const error = await configExport(
      ({ env }: { env: (name: string) => string }) => ({
        a: env('CE_SET'),
        b: env('CE_NOPE'),
      }),
      { project: 'demo', home: h, shell: {} },
    ).catch((e: Error) => e);
    expect((error as Error).message).toBe(
      `env('CE_NOPE') is set in none of: shell, ${project(h)}, ${machine(h)}`,
    );
    expect((error as Error).message).not.toContain('set-value-xyz');
  });
});

describe('hideEnvValues', () => {
  it('replaces values env() returned, raw and JSON-escaped, but not short ones', async () => {
    const h = home();
    put(machine(h), 'CE_HIDE=pa"ss\\word-1\nCE_SHORT=on\n');
    await configExport(
      ({ env }: { env: (name: string) => string }) => ({
        a: env('CE_HIDE'),
        b: env('CE_SHORT'),
      }),
      { project: '', home: h, shell: {} },
    );
    expect(hideEnvValues('raw pa"ss\\word-1 end')).toBe(
      "raw env('CE_HIDE') end",
    );
    expect(hideEnvValues(JSON.stringify({ v: 'pa"ss\\word-1' }))).toBe(
      `{"v":"env('CE_HIDE')"}`,
    );
    expect(hideEnvValues('on and on')).toBe('on and on');
  });
});

describe('hideEnvValues with overlapping values', () => {
  it('hides the longer value whole when a shorter one is its prefix', async () => {
    await configExport(
      ({ env }: { env: (name: string) => string }) => [
        env('CE_SHORTER'),
        env('CE_LONGER'),
      ],
      {
        project: '',
        shell: { CE_SHORTER: 'pref', CE_LONGER: 'pref-rest-of-secret' },
      },
    );
    expect(hideEnvValues('x pref-rest-of-secret y')).toBe(
      "x env('CE_LONGER') y",
    );
  });
});

describe('configExport without a project', () => {
  it('reads the project file of BAKERS_PROJECT', async () => {
    const h = home();
    put(project(h), 'CE_PROJ=from-project\n');
    const out = await configExport(
      ({ env }: { env: (name: string) => string }) => env('CE_PROJ'),
      { home: h, shell: { BAKERS_PROJECT: 'demo' } },
    );
    expect(out).toBe('from-project');
  });
});
