import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, it } from 'vitest';

it('imports only the tested source run and refuses a changed archive before loading Docker', () => {
  const dir = mkdtempSync(join(tmpdir(), 'image-transfer-'));
  const script = (name: string) =>
    new URL(`../../../../scripts/ci/github-image-${name}.sh`, import.meta.url)
      .pathname;
  try {
    writeFileSync(join(dir, 'git'), '#!/bin/sh\necho tree123\n', {
      mode: 0o755,
    });
    writeFileSync(
      join(dir, 'docker'),
      `#!/bin/bash
printf '%s\\n' "$*" >> "$CALLS"
if [ "$1 $2" = 'image inspect' ]; then
  case "$3" in
    bakers-gate/php:*) id=php;; bakers-gate/nginx:*) id=nginx;; bakers-gate/docs:*) id=docs;;
  esac
  printf '[{"Id":"sha256:%s","RootFS":{"Layers":["sha256:layer"]}}]\\n' "$id"
elif [ "$1" = save ]; then printf 'image archive';
elif [ "$1" = load ]; then cat >/dev/null;
fi
`,
      { mode: 0o755 },
    );
    const env = {
      ...process.env,
      PATH: `${dir}:${process.env.PATH}`,
      CALLS: join(dir, 'calls'),
      GITHUB_SHA: 'abc123',
      GITHUB_RUN_ID: '123',
      GITHUB_RUN_ATTEMPT: '2',
      RELEASE_HEAD: 'abc123',
      SOURCE_RUN_ID: '123',
      SOURCE_RUN_ATTEMPT: '2',
    };
    const run = (mode: string, extra = {}) =>
      spawnSync('bash', [script(mode)], {
        cwd: dir,
        env: { ...env, ...extra },
        encoding: 'utf8',
      });
    expect(run('export').status).toBe(0);
    // A concurrent gate on the same host may retag :local; the run's own tags are what it tested.
    const exported = readFileSync(env.CALLS, 'utf8');
    expect(exported).toContain(
      'save bakers-gate/php:gate-123-2 bakers-gate/nginx:gate-123-2 bakers-gate/docs:gate-123-2',
    );
    expect(exported).not.toContain(':local');
    writeFileSync(env.CALLS, '');
    expect(run('import').status).toBe(0);
    const imported = readFileSync(env.CALLS, 'utf8');
    for (const image of ['php', 'nginx', 'docs']) {
      const tag = imported.indexOf(
        `tag bakers-gate/${image}:gate-123-2 bakers-gate/${image}:local`,
      );
      expect(tag, image).toBeGreaterThan(-1);
      expect(
        imported.indexOf(`image inspect bakers-gate/${image}:local`),
      ).toBeGreaterThan(tag);
    }
    writeFileSync(env.CALLS, '');
    expect(run('import', { SOURCE_RUN_ATTEMPT: '1' }).status).not.toBe(0);
    expect(readFileSync(env.CALLS, 'utf8')).toBe('');
    expect(run('import', { RELEASE_HEAD: 'different' }).status).not.toBe(0);
    expect(readFileSync(env.CALLS, 'utf8')).toBe('');
    expect(
      run('import', { RELEASE_HEAD: 'merge', IMAGE_COMMIT: 'other' }).status,
    ).not.toBe(0);
    expect(readFileSync(env.CALLS, 'utf8')).toBe('');
    // A release to main reuses the images of the next commit it merged.
    expect(
      run('import', { RELEASE_HEAD: 'merge', IMAGE_COMMIT: 'abc123' }).status,
    ).toBe(0);
    writeFileSync(env.CALLS, '');
    writeFileSync(join(dir, 'verified-images/images.tar.gz'), 'tampered');
    expect(run('import').status).not.toBe(0);
    expect(readFileSync(env.CALLS, 'utf8')).toBe('');
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
