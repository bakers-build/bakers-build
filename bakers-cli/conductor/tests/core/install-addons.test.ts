import { execFileSync, spawn } from 'node:child_process';
import { once } from 'node:events';
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  realpathSync,
  rmSync,
  utimesSync,
  writeFileSync,
} from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
  installAddons,
  installConfiguredAddons,
} from '../../src/core/install-addons.js';

const LOCK_COMMAND = 'npm install --package-lock-only --ignore-scripts';

let root: string;
let dir: string;
beforeEach(() => {
  root = realpathSync(mkdtempSync(join(tmpdir(), 'bakers-install-addons-')));
  dir = join(root, 'project', '.bakers');
  mkdirSync(dir, { recursive: true });
  vi.stubEnv('BAKERS_HOME', join(root, 'home'));
  vi.stubEnv('BAKERS_WORKTREE_PATH', '');
  mkdirSync(join(root, 'home'));
});
afterEach(() => {
  vi.unstubAllEnvs();
  vi.restoreAllMocks();
  rmSync(root, { recursive: true, force: true });
});

const git = (cwd: string, ...args: string[]) =>
  execFileSync(
    'git',
    ['-c', 'user.name=t', '-c', 'user.email=t@example.com', ...args],
    { cwd, stdio: 'pipe' },
  );

describe('installAddons with the real npm', () => {
  it('installs a Git addon where the config resolves it, without running its scripts', async () => {
    vi.stubEnv('npm_config_cache', join(root, 'npm-cache'));
    // Nothing may be fetched from a registry.
    vi.stubEnv('npm_config_registry', 'http://127.0.0.1:9/');
    const addon = join(root, 'addon');
    mkdirSync(addon);
    const script = (name: string) =>
      `node -e "require('fs').writeFileSync('${join(root, name)}', '')"`;
    writeFileSync(
      join(addon, 'package.json'),
      JSON.stringify({
        name: '@agency/bakers-addon',
        version: '1.4.0',
        main: 'index.js',
        scripts: {
          postinstall: script('postinstall-ran'),
          prepare: script('prepare-ran'),
        },
      }),
    );
    writeFileSync(join(addon, 'index.js'), 'module.exports = 1;');
    git(addon, 'init', '-q');
    git(addon, 'add', '.');
    git(addon, 'commit', '-qm', 'addon');
    git(addon, 'tag', 'v1.4.0');
    writeFileSync(
      join(dir, 'package.json'),
      JSON.stringify({
        private: true,
        dependencies: {
          '@agency/bakers-addon': `git+file://${addon}#v1.4.0`,
        },
      }),
    );
    execFileSync('npm', LOCK_COMMAND.split(' ').slice(1), {
      cwd: dir,
      stdio: 'pipe',
    });

    expect(await installAddons(dir)).toBe('installed');

    expect(
      createRequire(join(dir, 'project.config.js')).resolve(
        '@agency/bakers-addon',
      ),
    ).toBe(join(dir, 'node_modules/@agency/bakers-addon/index.js'));
    expect(existsSync(join(root, 'postinstall-ran'))).toBe(false);
    expect(existsSync(join(root, 'prepare-ran'))).toBe(false);
    expect(await installAddons(dir)).toBe('unchanged');

    // `npm ci` itself accepts this: both tags carry the same package version.
    writeFileSync(join(addon, 'index.js'), 'module.exports = 2;');
    git(addon, 'commit', '-qam', 'unreviewed');
    git(addon, 'tag', 'v1.5.0');
    writeFileSync(
      join(dir, 'package.json'),
      readFileSync(join(dir, 'package.json'), 'utf8').replace(
        '#v1.4.0',
        '#v1.5.0',
      ),
    );
    await expect(installAddons(dir)).rejects.toThrow(LOCK_COMMAND);
    expect(
      readFileSync(
        join(dir, 'node_modules/@agency/bakers-addon/index.js'),
        'utf8',
      ),
    ).toBe('module.exports = 1;');
  }, 60_000);
});

describe('with a fake npm', () => {
  let calls: string;
  beforeEach(() => {
    const bin = join(root, 'bin');
    calls = join(root, 'npm-calls');
    mkdirSync(bin);
    // Installs one package that holds a copy of the lock file it was given.
    writeFileSync(
      join(bin, 'npm'),
      `#!/bin/sh
echo "$@" >> '${calls}'
if [ -n "$FAKE_NPM_SLEEP" ]; then sleep "$FAKE_NPM_SLEEP"; fi
if [ -n "$FAKE_NPM_ERROR" ]; then echo "npm error $FAKE_NPM_ERROR" >&2; exit 1; fi
if [ -n "$FAKE_NPM_NOTHING" ]; then exit 0; fi
mkdir -p node_modules/addon
cp package-lock.json node_modules/addon/installed-from.json
`,
      { mode: 0o755 },
    );
    vi.stubEnv('PATH', `${bin}${delimiter}${process.env.PATH}`);
  });

  const npmCalls = () =>
    existsSync(calls) ? readFileSync(calls, 'utf8').trim().split('\n') : [];
  const list = (
    folder: string,
    version = '1.0.0',
    lockVersion: string | null = version,
  ) => {
    writeFileSync(
      join(folder, 'package.json'),
      JSON.stringify({ dependencies: { addon: version } }),
    );
    if (lockVersion !== null)
      writeFileSync(
        join(folder, 'package-lock.json'),
        JSON.stringify({
          packages: {
            '': { dependencies: { addon: version } },
            'node_modules/addon': { version: lockVersion },
          },
        }),
      );
  };
  const installed = (folder: string) =>
    readFileSync(
      join(folder, 'node_modules/addon/installed-from.json'),
      'utf8',
    );
  const lockOf = (folder: string) =>
    readFileSync(join(folder, 'package-lock.json'), 'utf8');
  const leftovers = (folder: string) =>
    readdirSync(folder).filter((name) => name.startsWith('node_modules.'));

  it('calls no npm without a package list', async () => {
    expect(await installAddons(dir)).toBe('none');
    writeFileSync(join(dir, 'package.json'), '{"type":"module"}');
    expect(await installAddons(dir)).toBe('none');
    expect(npmCalls()).toEqual([]);
  });

  it('installs once per lock file and never writes the list or the lock file', async () => {
    list(dir);
    const before = [
      readFileSync(join(dir, 'package.json'), 'utf8'),
      lockOf(dir),
    ];

    expect(await installAddons(dir)).toBe('installed');
    expect(await installAddons(dir)).toBe('unchanged');

    expect(npmCalls()).toHaveLength(1);
    expect(npmCalls()[0]).toMatch(/^ci --ignore-scripts /);
    expect([
      readFileSync(join(dir, 'package.json'), 'utf8'),
      lockOf(dir),
    ]).toEqual(before);
    expect(leftovers(dir)).toEqual([]);

    list(dir, '2.0.0');
    expect(await installAddons(dir)).toBe('installed');
    expect(installed(dir)).toBe(lockOf(dir));
    expect(leftovers(dir)).toEqual([]);
  });

  it('counts as installed when npm has nothing to install on this platform', async () => {
    list(dir);
    vi.stubEnv('FAKE_NPM_NOTHING', '1');
    expect(await installAddons(dir)).toBe('installed');
    expect(await installAddons(dir)).toBe('unchanged');
    expect(npmCalls()).toHaveLength(1);
  });

  it('names the folder and how to create a missing lock file', async () => {
    list(dir, '1.0.0', null);
    const failure = installAddons(dir);
    await expect(failure).rejects.toThrow(dir);
    await expect(failure).rejects.toThrow(LOCK_COMMAND);
    expect(npmCalls()).toEqual([]);
  });

  it('keeps the old packages, retries and names the command when the lock file is outdated', async () => {
    list(dir);
    await installAddons(dir);
    const old = installed(dir);
    list(dir, '2.0.0', '1.0.0');
    vi.stubEnv('FAKE_NPM_ERROR', 'code EUSAGE');

    for (let i = 0; i < 2; i++) {
      const failure = installAddons(dir);
      await expect(failure).rejects.toThrow(dir);
      await expect(failure).rejects.toThrow('npm error code EUSAGE');
      await expect(failure).rejects.toThrow(LOCK_COMMAND);
    }

    expect(npmCalls()).toHaveLength(3);
    expect(installed(dir)).toBe(old);
    expect(leftovers(dir)).toEqual([]);
  });

  it("gives npm's reason alone for any other failure", async () => {
    list(dir);
    vi.stubEnv('FAKE_NPM_ERROR', 'code E404');
    const error = await installAddons(dir).catch((e: Error) => e.message);
    expect(error).toContain('npm error code E404');
    expect(error).not.toContain(LOCK_COMMAND);
  });

  it('says so when npm is not on PATH', async () => {
    list(dir);
    vi.stubEnv('PATH', join(root, 'home'));
    await expect(installAddons(dir)).rejects.toThrow(/npm .*PATH/);
  });

  it.each([
    'devDependencies',
    'optionalDependencies',
    'peerDependencies',
  ])('refuses a lock file that pins another tag in %s', async (group) => {
    const listed = (tag: string) => ({
      dependencies: { addon: '1.0.0' },
      [group]: { other: `git+ssh://git@example.com/other.git#${tag}` },
    });
    writeFileSync(join(dir, 'package.json'), JSON.stringify(listed('v2')));
    writeFileSync(
      join(dir, 'package-lock.json'),
      JSON.stringify({ packages: { '': listed('v1') } }),
    );
    const failure = installAddons(dir);
    await expect(failure).rejects.toThrow('(other)');
    await expect(failure).rejects.toThrow(LOCK_COMMAND);
    expect(npmCalls()).toEqual([]);
  });

  it('accepts a package npm locks only as optional', async () => {
    const both = { addon: '1.0.0' };
    writeFileSync(
      join(dir, 'package.json'),
      JSON.stringify({ dependencies: both, optionalDependencies: both }),
    );
    writeFileSync(
      join(dir, 'package-lock.json'),
      JSON.stringify({ packages: { '': { optionalDependencies: both } } }),
    );
    expect(await installAddons(dir)).toBe('installed');
  });

  it('says that it installs, and nothing when unchanged', async () => {
    const stderr = vi.spyOn(console, 'error').mockImplementation(() => {});
    list(dir);
    await installAddons(dir);
    expect(stderr.mock.calls).toEqual([[expect.stringContaining(dir)]]);
    await installAddons(dir);
    expect(stderr).toHaveBeenCalledTimes(1);
  });

  it('refuses packages from a local folder', async () => {
    list(dir);
    writeFileSync(
      join(dir, 'package-lock.json'),
      JSON.stringify({
        packages: {
          '': { dependencies: { addon: '1.0.0' } },
          'node_modules/addon': { resolved: '../addon', link: true },
        },
      }),
    );
    await expect(installAddons(dir)).rejects.toThrow(/addon.*local/);
    expect(npmCalls()).toEqual([]);
  });

  it('installs again after an interrupted installation', async () => {
    list(dir);
    mkdirSync(join(dir, 'node_modules.new-dead/node_modules'), {
      recursive: true,
    });
    mkdirSync(join(dir, 'node_modules/half'), { recursive: true });

    expect(await installAddons(dir)).toBe('installed');

    expect(existsSync(join(dir, 'node_modules/half'))).toBe(false);
    expect(leftovers(dir)).toEqual([]);
  });

  it('ends npm when it is aborted', async () => {
    list(dir);
    vi.stubEnv('FAKE_NPM_SLEEP', '30');
    const controller = new AbortController();
    const failure = installAddons(dir, { signal: controller.signal });
    const settled = expect(failure).rejects.toThrow(dir);
    await vi.waitFor(() => expect(npmCalls()).toHaveLength(1));
    controller.abort();
    await settled;
    expect(leftovers(dir)).toEqual([]);
  });

  it('lets one of two processes install while the other waits', async () => {
    list(dir);
    const module = new URL('../../src/core/install-addons.ts', import.meta.url)
      .href;
    const run = async () => {
      const child = spawn(
        process.execPath,
        [
          '--import',
          'tsx',
          '--input-type=module',
          '-e',
          `const { installAddons } = await import(${JSON.stringify(module)});
           console.log(await installAddons(${JSON.stringify(dir)}));`,
        ],
        { env: { ...process.env, FAKE_NPM_SLEEP: '2' } },
      );
      let out = '';
      child.stdout.on('data', (chunk) => {
        out += chunk;
      });
      await once(child, 'close');
      return out.trim();
    };

    expect((await Promise.all([run(), run()])).sort()).toEqual([
      'installed',
      'unchanged',
    ]);
    expect(npmCalls()).toHaveLength(1);
  }, 30_000);

  it('lets one of several processes take over the lock of a dead one', async () => {
    const rounds = Array.from({ length: 15 }, (_, i) => join(root, `r${i}`));
    for (const folder of rounds) {
      mkdirSync(folder);
      list(folder);
      writeFileSync(join(folder, 'node_modules.lock'), '999999999:0');
    }
    const module = new URL('../../src/core/install-addons.ts', import.meta.url)
      .href;
    // Each round starts at one instant in every process.
    const script = `
      const { installAddons } = await import(${JSON.stringify(module)});
      const { once } = await import('node:events');
      console.log('ready');
      const start = Number(await once(process.stdin, 'data'));
      const results = [];
      for (const [i, dir] of ${JSON.stringify(rounds)}.entries()) {
        while (Date.now() < start + i * 200)
          await new Promise((resolve) => setImmediate(resolve));
        results.push(await installAddons(dir).catch((error) => error.message));
      }
      console.log(JSON.stringify(results));
      process.exit();`;
    const workers = Array.from({ length: 6 }, () => {
      const child = spawn(
        process.execPath,
        ['--import', 'tsx', '--input-type=module', '-e', script],
        { stdio: ['pipe', 'pipe', 'ignore'] },
      );
      let out = '';
      child.stdout.on('data', (chunk) => {
        out += chunk;
      });
      return { child, closed: once(child, 'close'), out: () => out };
    });
    await vi.waitFor(
      () => {
        for (const worker of workers) expect(worker.out()).toContain('ready');
      },
      { timeout: 20_000 },
    );
    const start = String(Date.now() + 200);
    for (const { child } of workers) child.stdin.write(start);
    await Promise.all(workers.map(({ closed }) => closed));

    const results: string[][] = workers.map(({ out }) =>
      JSON.parse(out().replace('ready', '')),
    );
    for (const i of rounds.keys())
      expect(results.map((result) => result[i]).sort()).toEqual([
        'installed',
        ...Array(5).fill('unchanged'),
      ]);
    expect(npmCalls()).toHaveLength(rounds.length);
    for (const folder of rounds) expect(leftovers(folder)).toEqual([]);
  }, 60_000);

  it('takes over the lock of a dead process and an abandoned one', async () => {
    const lock = join(dir, 'node_modules.lock');
    list(dir);
    writeFileSync(lock, '999999999:0');
    expect(await installAddons(dir)).toBe('installed');

    list(dir, '2.0.0');
    // A live pid, as after a reboot that reused it.
    writeFileSync(lock, `${process.pid}:0`);
    const old = new Date(Date.now() - 16 * 60_000);
    utimesSync(lock, old, old);
    expect(await installAddons(dir)).toBe('installed');
  });

  it('takes over although a process died while taking over', async () => {
    list(dir);
    writeFileSync(join(dir, 'node_modules.lock'), '999999999:0');
    const takeover = join(dir, 'node_modules.lock.takeover');
    writeFileSync(takeover, '');
    const old = new Date(Date.now() - 60_000);
    utimesSync(takeover, old, old);
    expect(await installAddons(dir)).toBe('installed');
    expect(leftovers(dir)).toEqual([]);
  });

  it('leaves a lock taken over from it to its new owner', async () => {
    list(dir);
    const lock = join(dir, 'node_modules.lock');
    vi.stubEnv('FAKE_NPM_SLEEP', '1');
    const install = installAddons(dir);
    await vi.waitFor(() => expect(npmCalls()).toHaveLength(1));
    writeFileSync(lock, `${process.pid}:other`);
    await install;
    expect(readFileSync(lock, 'utf8')).toBe(`${process.pid}:other`);
  });

  describe('installConfiguredAddons', () => {
    let config: string;
    let home: string;
    beforeEach(() => {
      home = join(root, 'home');
      config = join(dir, 'project.config.js');
      list(home);
      list(dir);
      vi.spyOn(process, 'cwd').mockReturnValue(join(root, 'project'));
    });

    it('installs the machine and the project folder outside Git', async () => {
      expect(await installConfiguredAddons(config)).toBeUndefined();
      expect(installed(home)).toBe(lockOf(home));
      expect(installed(dir)).toBe(lockOf(dir));
    });

    it('installs a project in a repository subfolder', async () => {
      git(root, 'init', '-q');
      expect(await installConfiguredAddons(config)).toBeUndefined();
      expect(npmCalls()).toHaveLength(2);
    });

    it('leaves the node_modules beside a config outside .bakers alone', async () => {
      const app = join(root, 'app');
      mkdirSync(join(app, 'node_modules/by-hand'), { recursive: true });
      list(app);
      expect(
        await installConfiguredAddons(join(app, 'runner.config.js')),
      ).toBeUndefined();
      expect(readdirSync(join(app, 'node_modules'))).toEqual(['by-hand']);
      expect(npmCalls()).toHaveLength(1);
    });

    it('goes on with the project when the machine folder fails', async () => {
      rmSync(join(home, 'package-lock.json'));
      expect(await installConfiguredAddons(config)).toContain(home);
      expect(installed(dir)).toBe(lockOf(dir));
    });

    it('installs nothing in a linked worktree and says why', async () => {
      const stderr = vi.spyOn(console, 'error').mockImplementation(() => {});
      const main = join(root, 'project');
      git(main, 'init', '-q');
      git(main, 'add', '.');
      git(main, 'commit', '-qm', 'project');
      const worktree = join(root, 'worktree');
      git(main, 'worktree', 'add', '-q', worktree);

      const linked = join(worktree, '.bakers/project.config.js');
      expect(await installConfiguredAddons(linked)).toBeUndefined();
      expect(stderr.mock.calls).toEqual([
        [expect.stringMatching(`${worktree}.*worktree`)],
      ]);
      vi.mocked(process.cwd).mockReturnValue(worktree);
      expect(await installConfiguredAddons(config)).toBeUndefined();

      expect(npmCalls()).toEqual([]);
    });

    it('says nothing in a worktree when no package is missing', async () => {
      await installAddons(home);
      await installAddons(dir);
      const stderr = vi.spyOn(console, 'error').mockImplementation(() => {});
      vi.stubEnv('BAKERS_WORKTREE_PATH', join(root, 'project'));
      expect(await installConfiguredAddons(config)).toBeUndefined();
      expect(stderr).not.toHaveBeenCalled();
    });

    it("installs nothing inside a run's own checkout", async () => {
      vi.stubEnv('BAKERS_WORKTREE_PATH', join(root, 'project'));
      expect(await installConfiguredAddons(config)).toBeUndefined();
      expect(npmCalls()).toEqual([]);
    });
  });
});
