import { spawnSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';

const script = new URL(
  '../../../../scripts/ci/github-image-gate.sh',
  import.meta.url,
).pathname;
function gate(failure = '', overrides: Record<string, string> = {}) {
  const dir = mkdtempSync(join(tmpdir(), 'github-gate-'));
  try {
    writeFileSync(
      join(dir, 'docker'),
      '#!/bin/bash\nprintf "%s:%s%s\\n" "${COMPOSE_PROJECT_NAME:-images}" "${GATE_RUN_LOG_STORAGE:+run-log=$GATE_RUN_LOG_STORAGE }" "$*" >> "$CALLS"\nif [ "$1" = compose ]; then echo "$REGISTRY_IMAGE_PHP $REGISTRY_IMAGE_NGINX $REGISTRY_IMAGE_E2E" >> "$CALLS.images"; fi\nif [[ -n "$FAIL_AT" && "$*" == *"$FAIL_AT"* ]]; then exit 9; fi\n',
      { mode: 0o755 },
    );
    writeFileSync(join(dir, 'calls.images'), '');
    writeFileSync(join(dir, 'git'), '#!/bin/sh\necho 0123456789abcdef\n', {
      mode: 0o755,
    });
    const result = spawnSync('bash', [script], {
      cwd: dir,
      encoding: 'utf8',
      env: {
        ...process.env,
        PATH: `${dir}:${process.env.PATH}`,
        CALLS: join(dir, 'calls'),
        FAIL_AT: failure,
        GITHUB_SHA: '0123456789abcdef',
        GITHUB_RUN_ID: '10',
        GITHUB_RUN_ATTEMPT: '1',
        // The job env's shared tags, which the gate must not use.
        REGISTRY_IMAGE_PHP: 'bakers-gate/php:local',
        REGISTRY_IMAGE_NGINX: 'bakers-gate/nginx:local',
        REGISTRY_IMAGE_E2E: 'bakers-gate/e2e:local',
        ...overrides,
      },
    });
    return {
      status: result.status,
      calls: readFileSync(join(dir, 'calls'), 'utf8'),
      images: readFileSync(join(dir, 'calls.images'), 'utf8'),
    };
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
}
describe('disposable image gate', () => {
  it('labels workflow_run images with the verified source instead of the default branch', () => {
    const result = gate('', {
      CI_SOURCE_SHA: 'fedcba9876543210',
      CI_RELEASE_VERSION: '0.1.1-next.7',
    });
    expect(result.status).toBe(0);
    expect(result.calls).toContain(
      'org.opencontainers.image.revision=fedcba9876543210',
    );
    expect(result.calls).toContain(
      'org.opencontainers.image.version=0.1.1-next.7',
    );
    // The docs show the commit alone: a main release may deploy the images built on next.
    expect(result.calls).toContain('CI_COMMIT_SHORT_SHA=fedcba98');
    expect(result.calls).not.toContain('CI_COMMIT_REF_NAME');
    expect(result.calls).not.toContain(
      'org.opencontainers.image.revision=0123456789abcdef',
    );
  });
  it('tests built images, recipe first, then a separate config database installed and updated by the site service', () => {
    const result = gate();
    expect(result.status).toBe(0);
    expect(result.calls).toContain('run --name gate-10-1-phpunit');
    expect(result.calls).toContain('--processes 16 --log-junit /tmp/junit.xml');
    expect(result.calls).toContain('--workers=6');
    const install = result.calls.indexOf(
      'gate-10-1-config:compose run --rm -e ADMIN_EMAIL=admin@example.test site install\n',
    );
    expect(
      result.calls.indexOf('gate-10-1-recipe:compose run --rm install'),
    ).toBeLessThan(install);
    expect(install).toBeGreaterThan(-1);
    // compose run does not wait for depends_on health; site.sh queries the database at once.
    const healthy = result.calls.indexOf(
      'gate-10-1-config:compose up -d --wait db\n',
    );
    expect(healthy).toBeGreaterThan(-1);
    expect(healthy).toBeLessThan(install);
    expect(
      result.calls.indexOf(
        'gate-10-1-config:compose run --rm site update\n',
        install,
      ),
    ).toBeGreaterThan(install);
    expect(result.calls).toContain(
      'gate-10-1-config:compose down -v --remove-orphans',
    );
    expect(result.calls).not.toMatch(/docker (push|login)|compose pull/);
  });
  it('builds and inspects exactly the php, php-test, nginx, docs and e2e images', () => {
    const calls = gate().calls;
    const tags = (pattern: RegExp) =>
      [...calls.matchAll(pattern)].map((m) => m[1]).sort();
    const expected = ['docs', 'e2e', 'nginx', 'php', 'php-test'];
    expect(tags(/build .*-t bakers-gate\/(\S+):gate-10-1/g)).toEqual(expected);
    expect(tags(/image inspect bakers-gate\/(\S+):gate-10-1/g)).toEqual(
      expected,
    );
  });
  it('runs the browser suite with run-log storage off, then recreates php with it on for the conductor suite', () => {
    const calls = gate().calls.split('\n');
    const browser = calls.findIndex((c) =>
      c.includes('compose run --name gate-10-1-browser'),
    );
    const recreate = calls.findIndex((c) =>
      c.includes('--force-recreate php nginx'),
    );
    const integration = calls.findIndex((c) =>
      c.includes('compose run --name gate-10-1-integration'),
    );
    expect(browser).toBeGreaterThan(-1);
    expect(recreate).toBeGreaterThan(browser);
    expect(integration).toBeGreaterThan(recreate);
    expect(calls[recreate]).toContain('run-log=1 ');
    expect(calls.filter((c) => c.includes('run-log='))).toHaveLength(1);
  });
  it.each([
    'build --target php',
    'run --name gate-10-1-phpunit',
    'compose run --name gate-10-1-browser',
    'compose run --name gate-10-1-integration',
  ])('fails closed when %s fails', (failure) => {
    const result = gate(failure);
    expect(result.status).not.toBe(0);
    expect(result.calls).not.toContain('gate-10-1-config:');
    if (!failure.startsWith('build'))
      expect(result.calls).toContain(
        'rm -f gate-10-1-phpunit gate-10-1-browser gate-10-1-integration',
      );
    if (failure.includes('browser'))
      expect(result.calls).toContain(
        'gate-10-1-recipe:compose down -v --remove-orphans',
      );
  });
  it('keeps the PHPUnit status and removes its container when PHPUnit fails', () => {
    const result = gate('run --name gate-10-1-phpunit');
    expect(result.status).toBe(9);
    expect(result.calls).toContain('rm -f gate-10-1-phpunit');
  });
  it('removes its PHPUnit container when copying the report fails', () => {
    const result = gate('cp gate-10-1-phpunit:');
    expect(result.status).not.toBe(0);
    expect(result.calls).toContain('rm -f gate-10-1-phpunit');
  });
  it('gives two concurrent runs no shared container, compose project or image tag', () => {
    // A persistent runner runs a push to next and a release PR into main side by side.
    const names = (run: ReturnType<typeof gate>) => {
      const all = (pattern: RegExp) =>
        [...run.calls.matchAll(pattern)].map((m) => m[1]);
      return {
        containers: all(/--name (\S+)/g),
        removed: all(/^\S*?:rm (?:-f )?(\S+)/gm),
        copied: all(/\bcp (\S+?):/g),
        projects: all(/^(\S+?):compose /gm),
        images: [
          ...all(/(bakers-gate\/\S+)/g),
          ...run.images.split(/\s+/).filter(Boolean),
        ],
      };
    };
    const first = names(gate());
    const second = names(gate('', { GITHUB_RUN_ID: '11' }));
    for (const kind of Object.keys(first) as (keyof typeof first)[]) {
      expect(first[kind].length, kind).toBeGreaterThan(0);
      expect(
        first[kind].filter((name) => second[kind].includes(name)),
        kind,
      ).toEqual([]);
    }
    expect(first.images).not.toContain('bakers-gate/php:local');
    expect(new Set(gate().images.trim().split('\n'))).toEqual(
      new Set([
        'bakers-gate/php:gate-10-1 bakers-gate/nginx:gate-10-1 bakers-gate/e2e:gate-10-1',
      ]),
    );
  });
});
