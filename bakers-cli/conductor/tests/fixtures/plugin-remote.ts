import { execFileSync } from 'node:child_process';
import { mkdirSync, renameSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { vi } from 'vitest';

/** A local Git repository Git reaches under the given remote URLs (without `.git`). */
export function pluginRemote(root: string, branch: string, urls: string[]) {
  const dir = join(root, 'remote.git');
  const git = (...args: string[]) =>
    execFileSync(
      'git',
      ['-C', dir, '-c', 'user.name=t', '-c', 'user.email=t@invalid', ...args],
      { encoding: 'utf8' },
    ).trim();
  mkdirSync(dir, { recursive: true });
  git('init', '-q', '-b', branch);
  vi.stubEnv('GIT_CONFIG_COUNT', String(urls.length));
  urls.forEach((url, i) => {
    vi.stubEnv(`GIT_CONFIG_KEY_${i}`, `url.file://${root}/remote.insteadOf`);
    vi.stubEnv(`GIT_CONFIG_VALUE_${i}`, url);
  });
  return {
    git,
    /** Commit the plugin at `version` holding `body`; returns the commit. */
    publish(version: string, body = version): string {
      writeFileSync(join(dir, 'version'), version);
      writeFileSync(join(dir, 'body'), body);
      git('add', '-A');
      git('commit', '-qm', `${version} ${body}`);
      return git('rev-parse', 'HEAD');
    },
    /** Make the remote unreachable. */
    cut: () => renameSync(dir, `${dir}-gone`),
  };
}
