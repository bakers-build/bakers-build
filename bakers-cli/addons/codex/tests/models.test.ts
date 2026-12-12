import { chmod, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { latestFamilyModels, readCodexModels } from '../src/models.js';

const fixture = () =>
  readFile(
    join(import.meta.dirname, 'fixtures/debug-models-0.177.3.json'),
    'utf8',
  );

const list = (...models: object[]) => JSON.stringify({ models });

describe('latestFamilyModels', () => {
  it('picks the newest listed slug per family', async () => {
    expect(latestFamilyModels(await fixture())).toEqual({
      astra: 'gpt-6.3-astra',
      sol: 'gpt-6.2-sol',
      terra: 'gpt-6.1-terra',
      luna: 'gpt-6-luna',
    });
  });
  it('skips hidden and upgraded slugs', () => {
    const json = list(
      {
        slug: 'gpt-5.6-sol',
        priority: 1,
        visibility: 'list',
        upgrade: { model: 'gpt-6-sol' },
      },
      { slug: 'gpt-7-sol', priority: 2, visibility: 'hide', upgrade: null },
    );
    expect(latestFamilyModels(json).sol).toBeUndefined();
  });
  it('leaves a missing family out', () => {
    const json = list({
      slug: 'gpt-6-sol',
      priority: 1,
      visibility: 'list',
      upgrade: null,
    });
    expect(latestFamilyModels(json)).toEqual({ sol: 'gpt-6-sol' });
  });
  it('rejects a changed format', () => {
    expect(() => latestFamilyModels('{}')).toThrow();
    expect(() => latestFamilyModels('not json')).toThrow();
  });
});

describe('readCodexModels', () => {
  let dir: string | undefined;
  afterEach(async () => {
    vi.unstubAllEnvs();
    if (dir) await rm(dir, { recursive: true, force: true });
  });

  it('reads a model list bigger than 1 MiB', async () => {
    dir = await mkdtemp(join(tmpdir(), 'codex-models-'));
    const bin = join(dir, 'codex');
    await writeFile(
      bin,
      `#!/bin/sh\n[ "$1 $2" = "debug models" ] || exit 2\nhead -c 2097152 /dev/zero | tr '\\0' x\n`,
    );
    await chmod(bin, 0o755);
    vi.stubEnv('PATH', `${dir}:${process.env.PATH}`);
    expect((await readCodexModels()).length).toBe(2 * 1024 * 1024);
  });
  it('reports a failing codex in one line', async () => {
    dir = await mkdtemp(join(tmpdir(), 'codex-models-'));
    const bin = join(dir, 'codex');
    await writeFile(
      bin,
      `#!/bin/sh\necho 'line one' >&2\necho 'line two' >&2\nexit 3\n`,
    );
    await chmod(bin, 0o755);
    vi.stubEnv('PATH', `${dir}:${process.env.PATH}`);
    await expect(readCodexModels()).rejects.toThrow(
      /^codex debug models exited with 3$/,
    );
  });
  it('fails with the cause when codex is missing', async () => {
    dir = await mkdtemp(join(tmpdir(), 'codex-models-'));
    vi.stubEnv('PATH', dir);
    await expect(readCodexModels()).rejects.toThrow(/ENOENT/);
  });
});
