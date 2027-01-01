import { execFileSync } from 'node:child_process';
import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  ensureHome,
  ensurePlugins,
  homeKey,
  homePath,
  type MarketplaceDeclaration,
  type PluginHarness,
  pluginCommand,
} from '../../src/plugins/agent-home.js';
import { pluginRemote } from '../fixtures/plugin-remote.js';

const ponytail: MarketplaceDeclaration = {
  url: 'https://github.com/DietrichGebert/ponytail.git',
  ref: 'v5.3.3',
  plugins: ['ponytail'],
};

let home: string;
beforeEach(() => {
  home = mkdtempSync(join(tmpdir(), 'bakers-agent-home-'));
  vi.stubEnv('HOME', home);
  vi.stubEnv('XDG_CACHE_HOME', '');
});
afterEach(() => vi.unstubAllEnvs());

describe('homeKey', () => {
  it('is stable for equal declarations, whatever the key order', () => {
    expect(homeKey([ponytail])).toBe(
      homeKey([{ plugins: ['ponytail'], ref: 'v5.3.3', url: ponytail.url }]),
    );
    expect(homeKey([ponytail])).toMatch(/^[0-9a-f]{16}$/);
  });

  it('differs when a ref, url or plugin differs', () => {
    const key = homeKey([ponytail]);
    expect(homeKey([{ ...ponytail, ref: 'v5.3.4' }])).not.toBe(key);
    expect(homeKey([{ ...ponytail, plugins: ['other'] }])).not.toBe(key);
    expect(homeKey([{ ...ponytail, url: 'git@x:y.git' }])).not.toBe(key);
  });
});

describe('homePath', () => {
  it('lives under ~/.cache/bakers/agent-homes/<harness>/<key>, never under ~/.bakers', () => {
    expect(homePath('claude', 'abc')).toBe(
      join(home, '.cache/bakers/agent-homes/claude/abc'),
    );
    expect(homePath('claude', 'abc')).not.toContain('.bakers/');
  });

  it('honours XDG_CACHE_HOME', () => {
    vi.stubEnv('XDG_CACHE_HOME', '/xdg');
    expect(homePath('codex', 'abc')).toBe('/xdg/bakers/agent-homes/codex/abc');
  });
});

describe('ensureHome', () => {
  it('builds a missing home once, then reuses it without building', async () => {
    const path = join(home, 'h');
    const build = vi.fn(async (dir: string) => {
      writeFileSync(join(dir, 'installed'), 'yes');
    });
    await expect(ensureHome(path, build)).resolves.toBe('built');
    await expect(ensureHome(path, build)).resolves.toBe('reused');
    expect(build).toHaveBeenCalledTimes(1);
    expect(readFileSync(join(path, 'installed'), 'utf8')).toBe('yes');
  });

  it('builds once when two runs race for the same home', async () => {
    const path = join(home, 'h');
    let builds = 0;
    const build = async () => {
      builds++;
      await new Promise((r) => setTimeout(r, 50));
    };
    const outcomes = await Promise.all([
      ensureHome(path, build),
      ensureHome(path, build),
    ]);
    expect(builds).toBe(1);
    expect(outcomes.sort()).toEqual(['built', 'reused']);
  });

  it('removes a failed build and rethrows, so the next run builds again', async () => {
    const path = join(home, 'h');
    await expect(
      ensureHome(path, async (dir) => {
        writeFileSync(join(dir, 'half'), '');
        throw new Error('install failed');
      }),
    ).rejects.toThrow('install failed');
    expect(existsSync(path)).toBe(false);
    await expect(ensureHome(path, async () => {})).resolves.toBe('built');
  });

  it('recovers a lock left behind by a dead process', async () => {
    const path = join(home, 'h');
    writeFileSync(`${path}.lock`, '999999999:stale');
    await expect(ensureHome(path, async () => {})).resolves.toBe('built');
  });
});

describe('ensurePlugins', () => {
  const url = 'https://probe.invalid/probe.git';
  const next = { url, ref: 'next', plugins: ['probe'] };
  const id = 'probe@market';
  let remote: ReturnType<typeof pluginRemote>;
  let path: string;
  let updates: boolean[];
  let failure: string | undefined;

  // Installs what the remote holds, as a harness does.
  const harness = (): PluginHarness => ({
    installed: async () =>
      existsSync(join(path, 'plugin'))
        ? [{ url, id, version: readFileSync(join(path, 'plugin'), 'utf8') }]
        : [],
    update: async (_declared, moved) => {
      updates.push(moved);
      if (failure) throw new Error(failure);
      await new Promise((r) => setTimeout(r, 20));
      writeFileSync(
        join(path, 'plugin'),
        readFileSync(join(home, 'remote.git', 'version')),
      );
      return new Map();
    },
  });
  const start = (declared: MarketplaceDeclaration = next) =>
    ensurePlugins(path, [declared], harness());

  beforeEach(() => {
    remote = pluginRemote(home, 'next', ['https://probe.invalid/probe']);
    path = join(home, 'homes', 'h');
    updates = [];
    failure = undefined;
  });

  it('brings an existing home to the commit its branch moved to, in place', async () => {
    const first = remote.publish('1.0.0');
    expect(await start()).toEqual({
      home: 'built',
      versions: { [id]: `1.0.0 (${first.slice(0, 8)})` },
    });
    const inode = statSync(path).ino;
    const second = remote.publish('1.1.0');
    expect(await start()).toEqual({
      home: 'reused',
      versions: { [id]: `1.1.0 (${second.slice(0, 8)})` },
    });
    // An existing VM mounts this very directory.
    expect(statSync(path).ino).toBe(inode);
  });

  it('updates a branch that moved without a new version, telling the harness it moved', async () => {
    remote.publish('1.0.0', 'one');
    await start();
    const second = remote.publish('1.0.0', 'two');
    expect((await start()).versions).toEqual({
      [id]: `1.0.0 (${second.slice(0, 8)})`,
    });
    expect(updates).toEqual([true, true]);
  });

  it('updates nothing while the branch or an annotated tag stays', async () => {
    const commit = remote.publish('1.0.0');
    await start();
    await start();
    expect(updates).toHaveLength(1);

    path = join(home, 'homes', 'tagged');
    remote.git('tag', '-a', 'v1', '-m', 'v1');
    const tagged = { ...next, ref: 'v1' };
    await start(tagged);
    // The branch moves on; the tag does not.
    remote.publish('1.1.0');
    expect((await start(tagged)).versions[id]).toContain(commit.slice(0, 8));
    expect(updates).toHaveLength(2);
  });

  it('reads the branch named exactly like the ref, not one that ends like it', async () => {
    const commit = remote.publish('1.0.0');
    await start();
    remote.git('checkout', '-qb', 'feat/next');
    remote.publish('9.0.0');
    expect((await start()).versions[id]).toContain(commit.slice(0, 8));
    expect(updates).toHaveLength(1);
  });

  it('updates a home built without a record once', async () => {
    remote.publish('1.0.0');
    await ensureHome(path, async (dir) =>
      writeFileSync(join(dir, 'plugin'), '0.9.0'),
    );
    expect((await start()).versions[id]).toContain('1.0.0');
    await start();
    expect(updates).toHaveLength(1);
  });

  it('updates again when an installed version is not the recorded one', async () => {
    remote.publish('1.0.0');
    await start();
    writeFileSync(join(path, 'plugin'), '0.9.0');
    expect((await start()).versions[id]).toContain('1.0.0');
    expect(updates).toEqual([true, false]);
  });

  it('starts with the installed version and warns when the source is unreachable', async () => {
    const commit = remote.publish('1.0.0');
    await start();
    remote.cut();
    const { versions, warnings } = await start();
    expect(versions).toEqual({ [id]: `1.0.0 (${commit.slice(0, 8)})` });
    expect(warnings).toEqual([
      expect.stringMatching(/^marketplace https:\/\/probe\.invalid.* next/),
    ]);
    expect(updates).toHaveLength(1);
  });

  it('starts with the installed version and warns when the update fails, then tries again', async () => {
    const commit = remote.publish('1.0.0');
    await start();
    remote.publish('1.1.0');
    failure = 'clone failed';
    const failed = await start();
    expect(failed.versions).toEqual({
      [id]: `1.0.0 (${commit.slice(0, 8)})`,
    });
    expect(failed.warnings).toEqual([expect.stringContaining('clone failed')]);
    failure = undefined;
    expect((await start()).versions[id]).toContain('1.1.0');
  });

  it('fails and leaves no home when nothing is installed and the install fails', async () => {
    remote.publish('1.0.0');
    remote.cut();
    failure = 'clone failed';
    await expect(start()).rejects.toThrow('clone failed');
    expect(existsSync(path)).toBe(false);
  });

  it('updates once for two runs that start together, both with the new version', async () => {
    remote.publish('1.0.0');
    await start();
    remote.publish('1.1.0');
    const both = await Promise.all([start(), start()]);
    expect(updates).toHaveLength(2);
    for (const { versions } of both) expect(versions[id]).toContain('1.1.0');
    expect(existsSync(`${path}.lock`)).toBe(false);
  });

  it('replaces an unreadable record instead of failing the run', async () => {
    remote.publish('1.0.0');
    await start();
    writeFileSync(join(path, '.bakers-plugins.json'), '{"commits":');
    expect((await start()).versions[id]).toContain('1.0.0');
    expect(updates).toHaveLength(2);
  });

  it('updates the plugins of every declaration of the same source', async () => {
    const installed: Record<string, string> = {};
    const version = () =>
      readFileSync(join(home, 'remote.git', 'version'), 'utf8');
    const both = [next, { ...next, plugins: ['other'] }];
    const startBoth = () =>
      ensurePlugins(path, both, {
        installed: async () =>
          Object.entries(installed).map(([id, version]) => ({
            url,
            id,
            version,
          })),
        update: async ({ plugins }) => {
          updates.push(true);
          for (const plugin of plugins)
            installed[`${plugin}@market`] = version();
          return new Map();
        },
      });
    remote.publish('1.0.0');
    await startBoth();
    const at = `1.1.0 (${remote.publish('1.1.0').slice(0, 8)})`;
    const expected = { [id]: at, 'other@market': at };
    expect((await startBoth()).versions).toEqual(expected);
    expect(updates).toHaveLength(4);
    expect((await startBoth()).versions).toEqual(expected);
    expect(updates).toHaveLength(4);
  });

  it('refuses one source at two refs before it changes anything', async () => {
    remote.publish('1.0.0');
    remote.git('branch', 'stable');
    const stable = {
      url: 'https://probe.invalid/probe',
      ref: 'stable',
      plugins: ['other'],
    };
    await expect(
      ensurePlugins(path, [next, stable], harness()),
    ).rejects.toThrow(/probe\.invalid\/probe.*next.*stable/);
    expect(updates).toEqual([]);
    expect(existsSync(path)).toBe(false);
  });

  it('asks nobody for a password, whatever SSH helper the person has set', async () => {
    remote.publish('1.0.0');
    const git = execFileSync('sh', ['-c', 'command -v git'], {
      encoding: 'utf8',
    }).trim();
    const bin = join(home, 'bin');
    mkdirSync(bin);
    writeFileSync(
      join(bin, 'git'),
      `#!/bin/sh\necho "$SSH_ASKPASS $SSH_ASKPASS_REQUIRE $GIT_ASKPASS" > "${home}/askpass"\nexec "${git}" "$@"\n`,
    );
    chmodSync(join(bin, 'git'), 0o755);
    vi.stubEnv('PATH', `${bin}:${process.env.PATH}`);
    vi.stubEnv('SSH_ASKPASS', '/usr/bin/ask');
    vi.stubEnv('SSH_ASKPASS_REQUIRE', 'prefer');
    // May be the only source of the token, so it stays.
    vi.stubEnv('GIT_ASKPASS', '/usr/bin/token');
    await start();
    expect(readFileSync(join(home, 'askpass'), 'utf8')).toBe(
      'false force /usr/bin/token\n',
    );
  });
});

describe('pluginCommand', () => {
  it('ends a command that hangs and says so', async () => {
    await expect(
      pluginCommand('sleep', ['30'], 'probe', {}, 100),
    ).rejects.toThrow('probe: sleep 30 failed: no end after 0.1 s');
  });

  it('ends a command that ignores the stop signal', async () => {
    const begin = Date.now();
    await expect(
      pluginCommand('sh', ['-c', 'trap "" TERM; exec sleep 4'], 'p', {}, 100),
    ).rejects.toThrow('no end after 0.1 s');
    expect(Date.now() - begin).toBeLessThan(3000);
  });

  it('names what failed and the output of the command', async () => {
    await expect(
      pluginCommand('sh', ['-c', 'echo broken >&2; exit 1'], 'probe', {}),
    ).rejects.toThrow(/^probe: sh .* failed: broken$/);
  });
});
