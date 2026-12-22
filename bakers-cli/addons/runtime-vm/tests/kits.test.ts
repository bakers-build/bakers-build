import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  realpathSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, join } from 'node:path';
import type { KitCandidate } from '@bakers-build/conductor/contract';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
  BUNDLED_KITS,
  KitError,
  type KitInput,
  kitArgFlags,
  kitIds,
  parseKit,
  projectKitsOf,
  resolveKits,
  sameKits,
} from '../src/kits.js';

const KITS = join(import.meta.dirname, '../kits');
let root: string;
beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-kits-'));
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

/** Writes the kit `<at>/<name>`; `more` are further descriptor lines. */
const kit = (at: string, name: string, more = '') => {
  const dir = join(root, at, name);
  mkdirSync(dir, { recursive: true });
  writeFileSync(
    join(dir, `${name}.yaml`),
    `schemaVersion: "3"\nkind: mixin\nprovides: ["${name}@1.2.3"]\n${more}`,
  );
  writeFileSync(join(dir, `${name}.dockerfile`), 'FROM scratch\n');
  return dir;
};
const VERSION = `args:\n  version: { default: "1.0.0", pattern: '[0-9.]+', buildArg: V }\n`;
/** What lists the kits in `<at>/`: an addon, or bakers itself. */
const offer = (at: string, addon?: string): KitCandidate[] => {
  const dir = join(root, at);
  return (existsSync(dir) ? readdirSync(dir) : []).map((alias) => ({
    alias,
    description: `The ${alias} kit`,
    kit: join(dir, alias),
    ...(addon ? { addon } : {}),
  }));
};
const resolve = (over: Partial<KitInput> = {}) =>
  resolveKits({
    label: 'runtime-x',
    offered: offer('bundled'),
    linkRoot: join(root, 'links'),
    base: ['docker'],
    ...over,
  });

it('leaves references that are not bundled names alone', () => {
  const kits = [
    '/srv/kits/node',
    'docker.io/sbx/playwright',
    'git+https://example.test/kits.git',
  ];
  expect(resolve({ kits }).map((k) => k.ref)).toEqual(kits);
});

it('hands out a path named after the kit and without the npm scope, which sbx cuts at', () => {
  const at = 'node_modules/@bakers-build/addon-runtime-vm/kits';
  const dirs = ['ddev', 'node'].map((name) => kit(at, name));
  const kits = resolve({ kits: ['ddev', 'node'], offered: offer(at) });
  expect(kits.map((k) => basename(k.ref))).toEqual(['ddev', 'node']);
  expect(kits.filter((k) => k.ref.includes('@'))).toEqual([]);
  expect(kits.map((k) => realpathSync(k.ref))).toEqual(
    dirs.map((dir) => realpathSync(dir)),
  );
  // The same kit given by its path has the same id, so no sandbox is held.
  expect(kitIds(resolve({ kits: dirs }))).toEqual(kitIds(kits));
});

it('keeps the links of each installation apart and reuses them', () => {
  kit('v1', 'ddev');
  kit('v2', 'ddev');
  const refOf = (at: string) =>
    resolve({ kits: ['ddev'], offered: offer(at) })[0]?.ref as string;
  const [first, second] = [refOf('v1'), refOf('v2')];
  expect(second).not.toBe(first);
  expect(refOf('v1')).toBe(first);
  expect(realpathSync(first)).toBe(realpathSync(join(root, 'v1/ddev')));
  expect(realpathSync(second)).toBe(realpathSync(join(root, 'v2/ddev')));
});

it('names the bundled kits and the project kits when a name is unknown', () => {
  kit('bundled', 'ddev');
  kit('p/kits', 'own');
  expect(() => resolve({ kits: ['php'] })).toThrow(
    'runtime-x: no kit php; bundled: ddev',
  );
  expect(() =>
    resolve({ project: { php: {} }, projectKits: join(root, 'p/kits') }),
  ).toThrow(`no kit php; bundled: ddev; in ${join(root, 'p/kits')}: own`);
});

describe('kits of addons', () => {
  const offered = () => [
    ...offer('bundled'),
    ...offer('one', '@a/one'),
    ...offer('two', '@a/two'),
  ];
  const dirOf = (over: Partial<KitInput>) =>
    resolve({ offered: offered(), ...over }).map((k) =>
      realpathSync(k.ref).replace(`${realpathSync(root)}/`, ''),
    );

  it('are used only when named, with the arguments the project gives', () => {
    kit('one', 'tool', VERSION);
    expect(resolve({ offered: offered() })).toEqual([]);
    expect(
      resolve({ offered: offered(), project: { tool: { version: '2.0' } } }),
    ).toMatchObject([{ name: 'tool', args: { version: '2.0' } }]);
  });

  it("stand after the project's own and before the bundled, the last addon first", () => {
    kit('bundled', 'tool');
    expect(dirOf({ project: { tool: {} } })).toEqual(['bundled/tool']);
    kit('one', 'tool');
    expect(dirOf({ project: { tool: {} } })).toEqual(['one/tool']);
    kit('two', 'tool');
    expect(dirOf({ project: { tool: {} } })).toEqual(['two/tool']);
    // The machine's `kits` option looks a name up the same way.
    expect(dirOf({ kits: ['tool'] })).toEqual(['two/tool']);
    kit('p/kits', 'tool');
    expect(
      dirOf({ project: { tool: {} }, projectKits: join(root, 'p/kits') }),
    ).toEqual(['p/kits/tool']);
  });

  it('get another id when a file changes', () => {
    const dir = kit('one', 'tool');
    const ids = () =>
      kitIds(resolve({ offered: offered(), project: { tool: {} } }));
    const before = ids();
    writeFileSync(join(dir, 'tool.dockerfile'), 'FROM scratch\nCOPY x /\n');
    expect(ids()).not.toEqual(before);
  });

  it('are listed beside the others when a name is unknown', () => {
    kit('bundled', 'ddev');
    kit('one', 'tool');
    kit('two', 'tool');
    kit('p/kits', 'own');
    expect(() =>
      resolve({
        offered: offered(),
        project: { php: {} },
        projectKits: join(root, 'p/kits'),
      }),
    ).toThrow(
      `runtime-x: no kit php; bundled: ddev; of addons: tool (@a/two); in ${join(root, 'p/kits')}: own`,
    );
  });

  it.each([
    ['a missing folder', '/gone/tool', /no folder \/gone\/tool/],
    ['a relative path', 'kits/tool', /kits\/tool is no absolute path/],
    ['no path', undefined, /undefined is no absolute path/],
    ['a folder of another name', '<other>', /other is not named tool/],
    ['a broken descriptor', '<broken>', /schemaVersion/],
  ])('with %s stop only the runs that chose them, whatever else has the name', (_, path, reason) => {
    kit('bundled', 'tool');
    kit('one', 'tool');
    const broken = kit('broken', 'tool');
    writeFileSync(join(broken, 'tool.yaml'), 'schemaVersion: "2"\n');
    const at: Record<string, string> = {
      '<other>': kit('two', 'other'),
      '<broken>': broken,
    };
    const input = {
      offered: [
        ...offered(),
        {
          alias: 'tool',
          kit: (at[path ?? ''] ?? path) as string,
          addon: '@a/bad',
        },
      ],
    };
    expect(resolve(input)).toEqual([]);
    const chosen = () => resolve({ ...input, project: { tool: {} } });
    expect(chosen).toThrow(KitError);
    expect(chosen).toThrow(/runtime-x: kit tool of addon @a\/bad: /);
    expect(chosen).toThrow(reason);
  });

  it('follow the bundled ones in what the config offers', async () => {
    const addonKit = { alias: 'tool', kit: '/k/tool', addon: '@a/one' };
    const config = { config_path: join(root, '.bakers/project.config.js') };
    expect((await projectKitsOf(config)).offered).toEqual(BUNDLED_KITS);
    expect(
      (await projectKitsOf({ ...config, addon_kits: [addonKit] })).offered,
    ).toEqual([...BUNDLED_KITS, addonKit]);
  });
});

it('lists every kit it ships', () => {
  expect(BUNDLED_KITS.map(({ kit }) => kit).sort()).toEqual(
    readdirSync(KITS)
      .sort()
      .map((name) => join(KITS, name)),
  );
});

it('joins machine and project kits by name, the machine first', () => {
  for (const name of ['a', 'b', 'c']) kit('bundled', name);
  expect(
    resolve({ kits: ['b'], project: { a: {}, b: {}, c: {} } }).map(
      (k) => k.name,
    ),
  ).toEqual(['b', 'a', 'c']);
  // A machine reference of the same name stays the machine's.
  expect(
    resolve({ kits: ['docker.io/sbx/a:1.2'], project: { a: {} } }).map(
      (k) => k.ref,
    ),
  ).toEqual(['docker.io/sbx/a:1.2']);
});

it("takes a project's kit before a bundled one, under a link without @ or spaces", () => {
  kit('bundled', 'ddev');
  const own = kit('my @project/kits', 'ddev');
  const [found] = resolve({
    project: { ddev: {} },
    projectKits: join(root, 'my @project/kits'),
  });
  expect(realpathSync(found?.ref as string)).toBe(realpathSync(own));
  expect(found?.ref.replace(root, '')).toMatch(/^[\w/-]+$/);
});

it('takes an argument from the machine by kit, by name, then the project, then the default', () => {
  kit('bundled', 'a', VERSION);
  const argOf = (
    kitArgs?: Record<string, string>,
    project?: Record<string, string>,
  ) =>
    resolve({ kits: ['a'], kitArgs, project: { a: project ?? {} } })[0]?.args;
  expect(argOf()).toEqual({ version: '1.0.0' });
  expect(argOf({}, { version: '2.0' })).toEqual({ version: '2.0' });
  expect(argOf({ version: '3.0' }, { version: '2.0' })).toEqual({
    version: '3.0',
  });
  expect(
    argOf({ 'a.version': '4.0', version: '3.0' }, { version: '2.0' }),
  ).toEqual({ version: '4.0' });
});

it('names kit and argument when a value is undeclared, malformed or missing', () => {
  kit('bundled', 'a', VERSION);
  kit('bundled', 'b', 'args:\n  token: { required: true, buildArg: T }\n');
  expect(() => resolve({ project: { a: { typo: '1' } } })).toThrow(
    'runtime-x: kit a declares no argument typo; declared: version',
  );
  // The pattern covers the whole value.
  expect(() => resolve({ project: { a: { version: '1.0 x' } } })).toThrow(
    /kit a: argument version "1\.0 x" does not match \[0-9\.\]\+/,
  );
  expect(() => resolve({ project: { b: {} } })).toThrow(
    'kit b needs the argument token; set runtime.kits.b.token',
  );
});

it('follows the DDEV version constraint of the project unless a version is given', () => {
  kit('bundled', 'ddev', VERSION);
  const ddevConfig = join(root, 'config.yaml');
  writeFileSync(ddevConfig, 'ddev_version_constraint: ">= 2.0"\n');
  expect(() => resolve({ project: { ddev: {} }, ddevConfig })).toThrow(
    /runtime\.kits\.ddev\.version/,
  );
  expect(
    resolve({ project: { ddev: { version: '2.1' } }, ddevConfig })[0]?.args,
  ).toEqual({ version: '2.1' });
});

it('stops on a requirement no kit and no base meets, naming kit and need', () => {
  kit('bundled', 'site', 'requires: ["docker", "tool >= 1.2, < 2"]\n');
  kit('bundled', 'tool');
  expect(() => resolve({ kits: ['site'] })).toThrow(
    'runtime-x: kit site requires tool >= 1.2, < 2, which no kit here provides',
  );
  expect(resolve({ kits: ['site', 'tool'] })).toHaveLength(2);
  expect(() => resolve({ kits: ['site', 'tool'], base: [] })).toThrow(
    /requires docker/,
  );
  // What a remote kit provides is unknown here.
  expect(resolve({ kits: ['site', 'docker.io/sbx/tool'] })).toHaveLength(2);
});

it('compares a required version with the one the arguments give', () => {
  kit('bundled', 'site', 'requires: ["tool >= 2"]\n');
  const dir = kit('bundled', 'tool', VERSION);
  const file = join(dir, 'tool.yaml');
  writeFileSync(
    file,
    readFileSync(file, 'utf8').replace(
      'tool@1.2.3',
      'tool@${{ kit.args.version }}',
    ),
  );
  const project = (version: string) => ({ site: {}, tool: { version } });
  expect(() => resolve({ project: project('1.9.0') })).toThrow(/tool >= 2/);
  expect(resolve({ project: project('2.1.0') })).toHaveLength(2);
});

it('leaves a need no known kit names to an open base, but not a wrong version', () => {
  kit('bundled', 'site', 'requires: ["com.docker.kit.deb/bash >= 5"]\n');
  expect(() => resolve({ kits: ['site'] })).toThrow(/requires/);
  expect(resolve({ kits: ['site'], openBase: true })).toHaveLength(1);
  kit('bundled', 'late', 'requires: ["tool >= 2"]\n');
  kit('bundled', 'tool');
  expect(() => resolve({ kits: ['late', 'tool'], openBase: true })).toThrow(
    /late requires tool >= 2/,
  );
});

it('puts argument values into startup commands', () => {
  kit(
    'bundled',
    'a',
    `${VERSION}capabilities:
  - type: com.docker.sandbox/lifecycle@1
    config: { startup: [{ command: "init \${{ kit.args.version }}" }] }
`,
  );
  const [found] = resolve({ project: { a: { version: '2.0' } } });
  expect(found?.descriptor?.startup[0]?.command.at(-1)).toBe('init 2.0');
});

it('names an ENV of the final stage and a pattern it cannot read as unsupported', () => {
  const dir = kit(
    'k',
    'a',
    `args:\n  v: { default: "x", pattern: '(?i)[a-z]+', buildArg: V }\n`,
  );
  const file = join(dir, 'a.dockerfile');
  writeFileSync(file, 'FROM alpine AS b\nENV A=1\nFROM scratch\n');
  expect(parseKit(dir).unsupported).toEqual(['pattern of argument v']);
  // sbx reads the pattern itself.
  expect(resolve({ kits: [dir] })[0]?.args).toEqual({ v: 'x' });
  writeFileSync(file, 'FROM scratch\nENV PATH=/opt/a:$PATH\n');
  expect(parseKit(dir).unsupported).toContain('ENV in a.dockerfile');
});

it('names a kit by its folder or repository, whatever @ stands before', () => {
  const names = [
    kit('x/@y', 'ddev'),
    'ssh://git@github.com/o/ddev.git#main',
    'docker.io/sbx/ddev:1.2@sha256:abc',
  ].map((ref) => resolve({ kits: [ref] })[0]?.name);
  expect(names).toEqual(['ddev', 'ddev', 'ddev']);
});

it('reads startup commands and names what only sbx can do', () => {
  const dir = kit(
    'k',
    'a',
    `requires: [docker]
capabilities:
  - type: com.docker.sandbox/lifecycle@1
    config:
      install: [{ command: "true" }]
      startup:
        - command: [touch, /x]
          user: "0"
        - command: echo hi
        - command: sleep 9
          background: true
  - type: com.docker.sandbox/network@1
`,
  );
  expect(parseKit(dir)).toMatchObject({
    provides: ['a@1.2.3'],
    requires: ['docker'],
    startup: [
      { command: ['touch', '/x'], user: '0' },
      { command: ['sh', '-c', 'echo hi'] },
      { command: ['sh', '-c', 'sleep 9'] },
    ],
    unsupported: [
      'lifecycle install',
      'startup background',
      'com.docker.sandbox/network@1',
    ],
  });
});

it('names a named kit whose descriptor is missing or broken', () => {
  mkdirSync(join(root, 'bundled/a'), { recursive: true });
  expect(() => resolve({ kits: ['a'] })).toThrow(/kit a: .*a\.yaml/);
  writeFileSync(join(root, 'bundled/a/a.yaml'), 'schemaVersion: "2"\n');
  expect(() => resolve({ kits: ['a'] })).toThrow(/kit a: .*schemaVersion/);
});

it.each([
  ['provides', '"a@1"'],
  ['provides', '[1]'],
  ['requires', 'docker'],
])('names a named kit whose %s is %s instead of a list of texts', (key, value) => {
  const file = join(kit('bundled', 'a'), 'a.yaml');
  writeFileSync(file, `schemaVersion: "3"\nkind: mixin\n${key}: ${value}\n`);
  const failed = () => resolve({ kits: ['a'] });
  expect(failed).toThrow(KitError);
  expect(failed).toThrow(`kit a: ${key} is no list of texts`);
});

it('names a named kit whose argument has an enum that is no list', () => {
  kit('bundled', 'a', 'args:\n  v: { default: "x", enum: x, buildArg: V }\n');
  const failed = () => resolve({ kits: ['a'] });
  expect(failed).toThrow(KitError);
  expect(failed).toThrow('kit a: enum of argument v is no list');
});

it('identifies a local kit by its name and recipe, so new content under the same path is noticed', () => {
  const dir = kit('k', 'ddev');
  const ids = () =>
    kitIds(resolve({ kits: [dir, 'docker.io/sbx/playwright'] }));
  const before = ids();
  expect(before[0]).toMatch(/^ddev#[0-9a-f]{8}$/);
  expect(before[1]).toBe('docker.io/sbx/playwright');
  // Documentation is not the kit.
  writeFileSync(join(dir, 'README.md'), 'notes');
  expect(ids()).toEqual(before);
  writeFileSync(join(dir, 'ddev.dockerfile'), 'v2');
  expect(ids()[0]).not.toBe(before[0]);
  // The build copies the mode too.
  const plain = ids();
  chmodSync(join(dir, 'ddev.dockerfile'), 0o755);
  expect(ids()[0]).not.toBe(plain[0]);
});

it('keeps the id when only the install path moves, as with a Node upgrade', () => {
  const idOf = (at: string) => kitIds(resolve({ kits: [kit(at, 'ddev')] }));
  expect(idOf('v1')).toEqual(idOf('v2'));
});

it('refuses a kit with a symlink, which its id would misstate', () => {
  const dir = kit('k', 'a');
  symlinkSync('/etc/hostname', join(dir, 'link'));
  expect(() => kitIds(resolve({ kits: [dir] }))).toThrow(
    /kit a: .*link is a symlink/,
  );
});

// Root reads every file.
it.skipIf(process.getuid?.() === 0)(
  'refuses a kit with an unreadable file, which its id would misstate',
  () => {
    const dir = kit('k', 'a');
    chmodSync(join(dir, 'a.dockerfile'), 0);
    expect(() => kitIds(resolve({ kits: [dir] }))).toThrow(
      /kit a: .*a\.dockerfile/,
    );
  },
);

it('matches a record made before kits carried their content hash by path', () => {
  const dir = kit('k', 'ddev');
  const ids = kitIds(resolve({ kits: [dir] }));
  expect(sameKits([dir], ids)).toBe(true);
  expect(sameKits(ids, ids)).toBe(true);
  expect(sameKits(['ddev#00000000'], ids)).toBe(false);
  expect(sameKits([], ids)).toBe(false);
});

it('passes machine arguments verbatim and a project argument only where the machine sets none', () => {
  kit('bundled', 'a', VERSION);
  kit('bundled', 'b', VERSION);
  const project = { a: { version: '2' }, b: { version: '3' } };
  expect(kitArgFlags({ mode: 'ci', 'a.version': '9' }, project)).toEqual([
    'mode=ci',
    'a.version=9',
    'b.version=3',
  ]);
  expect(kitArgFlags({ version: '9' }, project)).toEqual(['version=9']);
});

it('ships ddev and node with a version argument each', () => {
  const kits = resolve({
    kits: ['ddev', 'node'],
    offered: BUNDLED_KITS,
  });
  for (const { args, descriptor } of kits) {
    expect(args.version).toMatch(/^\d+\.\d+\.\d+$/);
    expect(descriptor?.unsupported).toEqual([]);
  }
});

it('keeps the ids and link folder of the bundled kits, so no VM made earlier is held', () => {
  const kits = resolveKits({
    label: 'runtime-x',
    kits: ['ddev', 'node'],
    linkRoot: join(root, 'links'),
    base: ['docker'],
  });
  expect(kitIds(kits)).toEqual(
    kitIds(resolve({ kits: [join(KITS, 'ddev'), join(KITS, 'node')] })),
  );
  const links = createHash('sha256').update(KITS).digest('hex').slice(0, 8);
  expect(kits.map((k) => k.ref)).toEqual([
    join(root, 'links', links, 'ddev'),
    join(root, 'links', links, 'node'),
  ]);
});

it("adds each known DDEV site's name to the hosts file once", () => {
  const bin = join(root, 'bin');
  const home = join(root, 'home');
  const hosts = join(root, 'hosts');
  mkdirSync(bin);
  mkdirSync(join(home, '.ddev'), { recursive: true });
  const stub = (name: string, body: string) =>
    writeFileSync(join(bin, name), `#!/bin/sh\n${body}\n`, { mode: 0o755 });
  stub('getent', `echo "u:x:1:1::${home}:/bin/sh"`);
  stub('sudo', 'shift; exec "$@"');
  writeFileSync(hosts, '127.0.0.1\tlocalhost shop.ddev.site.other\n');
  const [command, ...args] = (
    parseKit(join(KITS, 'ddev')).startup[0]?.command ?? []
  ).map((part) => part.replaceAll('/etc/hosts', hosts));
  const run = () =>
    execFileSync(command as string, args, {
      env: { PATH: `${bin}:${process.env.PATH}` },
      encoding: 'utf8',
    });
  // No site yet: nothing to do, nothing said.
  expect(run()).toBe('');
  writeFileSync(
    join(home, '.ddev/project_list.yaml'),
    'shop:\n    approot: /srv/shop\nmy.blog:\n    approot: /srv/blog\n',
  );
  run();
  expect(run()).toBe('');
  expect(readFileSync(hosts, 'utf8')).toBe(
    '127.0.0.1\tlocalhost shop.ddev.site.other\n127.0.0.1 shop.ddev.site\n127.0.0.1 my.blog.ddev.site\n',
  );
});
