import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, it } from 'vitest';

it('refuses an existing public package before registry login or push', () => {
  const dir = mkdtempSync(join(tmpdir(), 'registry-visibility-'));
  try {
    writeFileSync(
      join(dir, 'curl'),
      `#!/bin/bash
while [[ $# -gt 0 ]]; do
  if [[ "$1" == -o ]]; then shift; echo '{"visibility":"public"}' > "$1"; fi
  shift
done
printf 200
`,
      { mode: 0o755 },
    );
    writeFileSync(join(dir, 'docker'), '#!/bin/sh\necho called > "$CALLS"\n', {
      mode: 0o755,
    });
    writeFileSync(join(dir, 'calls'), '');
    const result = spawnSync(
      'bash',
      [
        new URL(
          '../../../../scripts/ci/github-registry-rehearsal.sh',
          import.meta.url,
        ).pathname,
      ],
      {
        cwd: dir,
        encoding: 'utf8',
        env: {
          ...process.env,
          PATH: `${dir}:${process.env.PATH}`,
          CALLS: join(dir, 'calls'),
          GH_TOKEN: 'fixture',
          GITHUB_REPOSITORY: 'example/repo',
          GITHUB_SHA: 'abc',
          GITHUB_RUN_ID: '1',
        },
      },
    );
    expect(result.status).not.toBe(0);
    expect(readFileSync(join(dir, 'calls'), 'utf8')).toBe('');
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

// Runs the script against public packages with every external tool stubbed;
// the first `failingPushes` pushes print `unknown blob` and fail.
function rehearse(failingPushes: number, env: Record<string, string> = {}) {
  const dir = mkdtempSync(join(tmpdir(), 'registry-push-'));
  const stub = (name: string, body: string) =>
    writeFileSync(join(dir, name), `#!/bin/bash\n${body}\n`, { mode: 0o755 });
  stub(
    'curl',
    `while [[ $# -gt 0 ]]; do
  if [[ "$1" == -o ]]; then shift; echo '{"visibility":"public"}' > "$1"; fi
  shift
done
printf 200`,
  );
  stub(
    'jq',
    `while [[ $# -gt 0 ]]; do [[ "$1" == --arg ]] && { echo "$3"; exit 0; }; shift; done`,
  );
  stub('gh', 'echo public');
  stub('sleep', 'exit 0');
  stub(
    'docker',
    `[[ "$1" == --config ]] && shift 2
case "$1" in
  tag) echo "$2" >> tags ;;
  login) cat > /dev/null ;;
  push)
    echo push >> pushes
    if [ "$(wc -l < pushes)" -le "${failingPushes}" ]; then echo 'unknown blob' >&2; exit 1; fi ;;
  image) case "$*" in *RepoDigests*) echo ghcr.io/example/image@sha256:digest ;; *) echo sha256:id ;; esac ;;
esac`,
  );
  try {
    const result = spawnSync(
      'bash',
      [
        new URL(
          '../../../../scripts/ci/github-registry-rehearsal.sh',
          import.meta.url,
        ).pathname,
      ],
      {
        cwd: dir,
        encoding: 'utf8',
        env: {
          ...process.env,
          PATH: `${dir}:${process.env.PATH}`,
          GH_TOKEN: 'fixture',
          GITHUB_REPOSITORY: 'example/repo',
          GITHUB_SHA: 'abc',
          GITHUB_RUN_ID: '1',
          GITHUB_RUN_ATTEMPT: '1',
          GITHUB_ACTOR: 'bot',
          REGISTRY_VISIBILITY: 'public',
          REGISTRY_PACKAGE_PREFIX: 'bakers-build',
          ...env,
        },
      },
    );
    const read = (path: string) => {
      try {
        return readFileSync(join(dir, path), 'utf8');
      } catch {
        return '';
      }
    };
    return {
      result,
      pushes: read('pushes').split('\n').filter(Boolean).length,
      registry: read('gate-reports/registry.txt').split('\n').filter(Boolean),
      tags: read('tags').split('\n').filter(Boolean),
    };
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}

it('retries a push that fails once with a registry error', () => {
  const { result, registry } = rehearse(1);
  expect(result.status, result.stderr).toBe(0);
  expect(registry.map((line) => line.split(' ')[0])).toEqual([
    'php',
    'nginx',
    'docs',
  ]);
});

it('fails when every push fails, keeping the registry error', () => {
  const { result, pushes, registry } = rehearse(Number.MAX_SAFE_INTEGER);
  expect(result.status).not.toBe(0);
  expect(result.stderr).toContain('unknown blob');
  expect(pushes).toBe(3);
  expect(registry).toEqual([]);
});

it('publishes the run-tagged images in the gate job and :local after an import', () => {
  expect(rehearse(0).tags).toEqual([
    'bakers-gate/php:gate-1-1',
    'bakers-gate/nginx:gate-1-1',
    'bakers-gate/docs:gate-1-1',
  ]);
  expect(
    rehearse(0, { SOURCE_RUN_ID: '7', SOURCE_RUN_ATTEMPT: '1' }).tags,
  ).toEqual([
    'bakers-gate/php:local',
    'bakers-gate/nginx:local',
    'bakers-gate/docs:local',
  ]);
});
