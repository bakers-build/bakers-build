import { execFileSync } from 'node:child_process';
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { AgentRuntimeInfo } from '@bakers-build/conductor/contract';
import {
  type ConductorLogger,
  createRunClone,
  isDispatchBlocked,
} from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { type BackendDeps, dockerRuntime, shortHash } from '../src/backend.js';

type Call = [string, string[]];

let root: string;
let ws: string;
let common: string;
let cache: string;
let runGit: string;
let calls: Call[];
let warnings: string[];

/** A harness the runtime knows nothing about. */
const agent = (installCommand = 'install-agent'): AgentRuntimeInfo => ({
  installCommand,
  modelApi: {
    credentialHint: 'fake hint: set MODEL_TOKEN',
    target: 'https://api.example',
    baseUrlEnv: 'MODEL_BASE_URL',
    keyEnv: 'MODEL_KEY',
    auth: { MODEL_TOKEN: { set: { authorization: 'Bearer {value}' } } },
  },
});

const logger: ConductorLogger = {
  debug: () => {},
  info: () => {},
  warn: (_o: object, msg?: string) => warnings.push(msg ?? ''),
  error: () => {},
};

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bb-runtime-'));
  ws = join(root, 'tree');
  common = join(root, 'main/.git');
  cache = join(root, 'cache');
  const main = join(root, 'main');
  mkdirSync(main);
  const git = (...args: string[]) =>
    execFileSync('git', args, {
      cwd: main,
      env: {
        ...process.env,
        GIT_CONFIG_GLOBAL: '/dev/null',
        GIT_CONFIG_NOSYSTEM: '1',
        GIT_AUTHOR_NAME: 'test',
        GIT_AUTHOR_EMAIL: 'test@example.com',
        GIT_COMMITTER_NAME: 'test',
        GIT_COMMITTER_EMAIL: 'test@example.com',
      },
      stdio: 'pipe',
    });
  git('init', '-q', '-b', 'main');
  git('commit', '-q', '--allow-empty', '-m', 'base');
  git('branch', 'ticket');
  runGit = createRunClone({
    parent: main,
    workspace: ws,
    gitDir: join(root, 'storage/run.git'),
    branch: 'ticket',
  }).gitDir;
  for (const dir of ['transcripts', 'cli', 'tools']) mkdirSync(join(root, dir));
  // The conductor supplies homes already created by prepareRun.
  for (const uuid of ['r-uuid', 'r-2', 'aaa', 'bbb'])
    mkdirSync(join(cache, 'bakers/runtime', uuid), { recursive: true });
  calls = [];
  warnings = [];
});

afterEach(() => rmSync(root, { recursive: true, force: true }));

function deps(over: Partial<BackendDeps> = {}): BackendDeps {
  return {
    exec: async (file, args) => {
      calls.push([file, args]);
      if (file === 'git')
        return { stdout: execFileSync(file, args, { encoding: 'utf8' }) };
      return { stdout: '' };
    },
    env: {
      MODEL_TOKEN: 'oauth',
      XDG_CACHE_HOME: cache,
      HOME: join(root, 'home'),
    },
    logger,
    cliRoot: join(root, 'cli'),
    packageDir: '/pkg',
    version: '1.2.3',
    ...over,
  };
}

const launch = (over: Record<string, unknown> = {}) => ({
  command: 'agent --go',
  env: { BAKERS_CONDUCTOR_TOKEN: 'tok' },
  workspacePath: ws,
  gitDir: runGit,
  run: { uuid: 'r-uuid', id: 7 },
  harness: 'fake',
  ...agent(),
  secrets: { MODEL_TOKEN: 'oauth' },
  homePath: join(
    cache,
    'bakers/runtime',
    (over.run as { uuid: string } | undefined)?.uuid ?? 'r-uuid',
  ),
  readPaths: [],
  writePaths: [join(root, 'transcripts')],
  ...over,
});

describe('runtime-docker wrap', () => {
  it("prepares the run home and adds the agent's env and mounts", async () => {
    const out = await dockerRuntime({}, deps()).wrap(launch());
    const home = join(cache, 'bakers/runtime/r-uuid');
    expect(existsSync(home)).toBe(true);
    expect(out.command).toMatch(/^'?docker'? 'run'/);
    expect(out.command).toContain(`'${home}:${home}'`);
    expect(out.command).toContain(
      `'${join(root, 'transcripts')}:${join(root, 'transcripts')}'`,
    );
    expect(out.command).not.toContain('oauth');
    expect(out.env.MODEL_TOKEN).toBe('oauth');
  });

  it('puts the conductor own bakers CLI into the run home bin', async () => {
    const home = join(cache, 'bakers/runtime/r-uuid');
    await dockerRuntime({}, deps({ bakersEntry: '/opt/cli/bin/bakers' })).wrap(
      launch(),
    );
    expect(readFileSync(join(home, 'bin/bakers'), 'utf8')).toBe(
      '#!/bin/sh\nexec node \'/opt/cli/bin/bakers\' "$@"\n',
    );
  });

  it('mounts the run Git directory as .git and no parent Git', async () => {
    const before = readFileSync(join(common, 'config'), 'utf8');
    const out = await dockerRuntime({}, deps()).wrap(launch());
    expect(out.command).toContain(`'${runGit}:${join(ws, '.git')}'`);
    expect(out.command).not.toContain(common);
    expect(readFileSync(join(common, 'config'), 'utf8')).toBe(before);
    expect(calls.filter(([file]) => file === 'git')).toEqual([]);
  });

  it('mounts the parent objects read-only for a shared clone', async () => {
    const objects = join(common, 'objects');
    const out = await dockerRuntime({}, deps()).wrap(
      launch({ sharedObjects: objects }),
    );
    expect(out.command).toContain(`'${objects}:${objects}:ro'`);
  });

  it('refuses a run uuid that is not a plain name', async () => {
    for (const uuid of ['', '../x', 'a/b'])
      await expect(
        dockerRuntime({}, deps()).wrap(launch({ run: { uuid, id: 7 } })),
      ).rejects.toThrow(/run uuid/);
  });

  it('refuses without a model credential', async () => {
    const rt = dockerRuntime({}, deps({ env: { XDG_CACHE_HOME: cache } }));
    const refusal = await rt.wrap(launch({ secrets: {} })).catch((e) => e);
    expect(refusal.message).toMatch(/fake hint/);
    // Held, not retried: env files are read at start, so only a restart heals it.
    expect(isDispatchBlocked(refusal)).toBe(true);
    expect(await refusal.recheck()).toBe(false);
  });

  it('runs the operator image', async () => {
    const out = await dockerRuntime(
      { image: 'ghcr.io/acme/php:8.3' },
      deps(),
    ).wrap(launch());
    expect(out.command).toMatch(/^'?docker'? 'run'/);
    expect(out.command).toContain("'ghcr.io/acme/php:8.3'");
  });

  it('requires installation metadata only for the default image', async () => {
    await expect(
      dockerRuntime({}, deps()).wrap(launch({ installCommand: undefined })),
    ).rejects.toThrow(/installCommand/);
    await expect(
      dockerRuntime({ image: 'mine' }, deps()).wrap(
        launch({ installCommand: undefined, modelApi: undefined }),
      ),
    ).resolves.toMatchObject({ env: expect.any(Object) });
  });

  it('builds the default image once when missing', async () => {
    const d = deps({
      exec: async (file, args) => {
        if (args[0] === 'image') {
          calls.push([file, args]);
          throw new Error('No such image');
        }
        return deps().exec(file, args);
      },
    });
    const rt = dockerRuntime({}, d);
    await rt.wrap(launch());
    await rt.wrap(launch({ run: { uuid: 'r-2', id: 8 } }));
    await rt.wrap(
      launch({
        installCommand: 'install-other',
      }),
    );
    const build = (install: string) => [
      'docker',
      [
        'build',
        '-t',
        `bakers-runtime:1.2.3-${shortHash(install)}`,
        '--build-arg',
        `AGENT_INSTALL=${install}`,
        '/pkg/image',
      ],
    ];
    expect(calls.filter(([, a]) => a[0] === 'build')).toEqual([
      build('install-agent'),
      build('install-other'),
    ]);
  });

  it("probes the installed agent once per image with the run's mounts", async () => {
    const rt = dockerRuntime({ mounts: [join(root, 'tools')] }, deps());
    await rt.wrap(launch());
    await rt.wrap(launch({ run: { uuid: 'r-2', id: 8 } }));
    const probes = calls.filter(([, a]) => a.includes('--entrypoint'));
    expect(probes).toHaveLength(1);
    expect(probes[0]?.[1]).toEqual(
      expect.arrayContaining([
        `${join(root, 'cli')}:${join(root, 'cli')}:ro`,
        `${join(root, 'tools')}:${join(root, 'tools')}:ro`,
        "command -v 'fake'",
      ]),
    );
  });

  it('refuses the run when a mount hides the agent, naming the mounts', async () => {
    const d = deps({
      exec: async (file, args) => {
        if (args.includes('--entrypoint'))
          throw new Error('exit 127: sh: 1: fake: not found');
        return deps().exec(file, args);
      },
    });
    await expect(dockerRuntime({}, d).wrap(launch())).rejects.toThrow(
      /fake is not found in bakers-runtime:.* with the run's mounts \(\S+\/cli\)/,
    );
  });

  it('never builds an operator image', async () => {
    const d = deps({
      exec: async (file, args) => {
        calls.push([file, args]);
        if (args[0] === 'image') throw new Error('No such image');
        return { stdout: '' };
      },
    });
    await expect(
      dockerRuntime({ image: 'mine:1' }, d).wrap(launch()),
    ).rejects.toThrow(/mine:1/);
    expect(calls.some(([, a]) => a[0] === 'build')).toBe(false);
  });

  it('takes the credential from the secrets the conductor hands out', async () => {
    const rt = dockerRuntime(
      {},
      deps({ env: { XDG_CACHE_HOME: cache, HOME: join(root, 'home') } }),
    );
    const secrets = { MODEL_TOKEN: 'from-file' };
    const prepared = await rt.prepareRun?.(
      { uuid: 'r-uuid', id: 7 },
      { ...agent(), secrets },
    );
    expect(prepared?.env).toEqual(secrets);
    const out = await rt.wrap(launch({ secrets }));
    expect(out.env.MODEL_TOKEN).toBe('from-file');
    expect(out.command).not.toContain('from-file');
  });
});

describe('runtime-docker for a thread', () => {
  it('runs in its copy with a Git directory of its own and removes only its container', async () => {
    const copy = join(root, 'threads/thread-1a2b3c4d');
    const { gitDir } = createRunClone({
      parent: join(root, 'main'),
      workspace: copy,
      gitDir: join(root, 'storage/thread.git'),
      branch: 'thread-1a2b3c4d',
      commit: 'HEAD',
    });
    const containers = new Map([
      ['r-uuid', 'ticket'],
      ['r-2', 'thread'],
    ]);
    const d = deps();
    const { exec } = d;
    d.exec = async (file, args) => {
      if (args[0] === 'ps') {
        const uuid = args.at(-1)?.split('=').at(-1) ?? '';
        return { stdout: containers.get(uuid) ?? '' };
      }
      if (args[0] === 'rm')
        for (const [uuid, id] of containers)
          if (args.includes(id)) containers.delete(uuid);
      return exec(file, args);
    };
    const runtime = dockerRuntime({}, d);
    await runtime.wrap(launch());
    const run = {
      uuid: 'r-2',
      id: 8,
      ticket: { uuid: 't', identifier: 'thread-1a2b3c4d', worktreePath: copy },
    };
    const out = await runtime.wrap(
      launch({ run, workspacePath: copy, gitDir }),
    );
    expect(out.command).toContain(`'${copy}:${copy}'`);
    expect(out.command).toContain(`'${gitDir}:${join(copy, '.git')}'`);
    expect(out.command).not.toContain(common);
    expect(out.command).not.toContain(ws);

    await runtime.cleanup({ uuid: 'r-2', id: 8 });
    expect([...containers.values()]).toEqual(['ticket']);
    expect(existsSync(join(cache, 'bakers/runtime/r-2'))).toBe(false);
    expect(existsSync(join(cache, 'bakers/runtime/r-uuid'))).toBe(true);
  });
});

describe('runtime-docker cleanup', () => {
  it('removes only this run container and its home', async () => {
    const home = join(cache, 'bakers/runtime/r-uuid');
    mkdirSync(home, { recursive: true });
    const d = deps({
      exec: async (file, args) => {
        calls.push([file, args]);
        return { stdout: args[0] === 'ps' ? 'abc\ndef\n' : '' };
      },
    });
    await dockerRuntime({}, d).cleanup({ uuid: 'r-uuid', id: 7 });
    expect(calls).toEqual([
      [
        'docker',
        [
          'ps',
          '-aq',
          '--filter',
          'name=^bb-run-r-uuid$',
          '--filter',
          'label=build.bakers.run=r-uuid',
        ],
      ],
      ['docker', ['rm', '-f', 'abc', 'def']],
    ]);
    expect(existsSync(home)).toBe(false);
  });

  it('skips rm when no container is left', async () => {
    await dockerRuntime({}, deps()).cleanup({ uuid: 'r-uuid', id: 7 });
    expect(calls.map(([, a]) => a[0])).toEqual(['ps']);
  });

  it('reports a missing docker, which may still run the container', async () => {
    const d = deps({
      exec: async () => {
        throw new Error('spawn docker ENOENT');
      },
    });
    await expect(
      dockerRuntime({}, d).cleanup({ uuid: 'r-uuid', id: 7 }),
    ).rejects.toThrow('spawn docker ENOENT');
  });

  it('keeps the home when container removal fails', async () => {
    const d = deps();
    const exec = d.exec;
    d.exec = async (file, args) => {
      if (file === 'docker' && args[0] === 'ps') return { stdout: 'running' };
      if (file === 'docker' && args[0] === 'rm') throw new Error('busy');
      return exec(file, args);
    };
    const runtime = dockerRuntime({}, d);
    await runtime.wrap(launch());
    await expect(runtime.cleanup({ uuid: 'r-uuid', id: 7 })).rejects.toThrow(
      'busy',
    );
    expect(existsSync(join(cache, 'bakers/runtime/r-uuid'))).toBe(true);
  });

  it('deletes nothing for a run uuid that is not a plain name', async () => {
    const homes = join(cache, 'bakers/runtime');
    mkdirSync(join(homes, 'other'), { recursive: true });
    mkdirSync(join(cache, 'bakers/x'), { recursive: true });
    for (const uuid of ['', '../x'])
      await dockerRuntime({}, deps()).cleanup({ uuid, id: 7 });
    expect(existsSync(join(homes, 'other'))).toBe(true);
    expect(existsSync(join(cache, 'bakers/x'))).toBe(true);
    expect(calls).toEqual([]);
  });
});

describe('runtime-docker allowlist mode', () => {
  const allowOpts = {
    egress: 'allowlist' as const,
    network: { allow: ['registry.npmjs.org'] },
  };

  function fakeDocker(state: {
    networks: Set<string>;
    label?: string;
    logs?: string;
  }) {
    return deps({
      conductorKey: 'aaa',
      exec: async (file, args) => {
        calls.push([file, args]);
        if (file === 'git') return deps().exec(file, args);
        if (args[0] === 'network' && args[1] === 'inspect') {
          const name = args[args.length - 1] as string;
          if (!state.networks.has(name)) throw new Error('no such network');
          return { stdout: args.includes('-f') ? '172.30.0.1\n' : '[]' };
        }
        if (args[0] === 'network' && args[1] === 'create')
          state.networks.add(args[args.length - 1] as string);
        if (args[0] === 'logs') return { stdout: state.logs ?? '' };
        if (args[0] === 'inspect' && args.at(-1) === 'bb-run-r-uuid')
          return { stdout: '172.31.0.5\n' };
        if (args[0] === 'inspect') {
          if (state.label === undefined) throw new Error('no such object');
          return { stdout: `${state.label}\n` };
        }
        return { stdout: '' };
      },
    });
  }

  it('points the run at the proxy tool relay', () => {
    const rt = dockerRuntime(allowOpts, deps({ conductorKey: 'aaa' }));
    expect(rt.toolsUrl?.('http://127.0.0.1:4242/mcp')).toBe(
      'http://bb-runtime-proxy-aaa:8082/mcp',
    );
    expect(rt.toolsUrl?.('http://127.0.0.1:4242')).toBe(
      'http://bb-runtime-proxy-aaa:8082',
    );
  });

  it('has no tool relay in host mode', () => {
    const rt = dockerRuntime({}, deps());
    expect(rt.toolsUrl).toBeUndefined();
    expect(rt.toolServerHosts).toBeUndefined();
  });

  it('creates both networks when missing and returns the egress gateway', async () => {
    const state = { networks: new Set<string>() };
    const rt = dockerRuntime(allowOpts, fakeDocker(state));
    expect(await rt.toolServerHosts?.()).toEqual(['172.30.0.1']);
    expect(calls).toContainEqual([
      'docker',
      ['network', 'create', '--internal', 'bb-runtime-aaa'],
    ]);
    expect(calls).toContainEqual([
      'docker',
      ['network', 'create', 'bb-runtime-egress'],
    ]);
  });

  async function wrapped(state: { networks: Set<string>; label?: string }) {
    const rt = dockerRuntime(allowOpts, fakeDocker(state));
    await rt.toolServerHosts?.();
    rt.toolsUrl?.('http://127.0.0.1:4242');
    const out = await rt.wrap(launch());
    return out;
  }

  it('keeps each conductor run network separate from the other proxy', async () => {
    const state = { networks: new Set<string>() };
    for (const conductorKey of ['aaa', 'bbb']) {
      const rt = dockerRuntime(allowOpts, {
        ...fakeDocker(state),
        conductorKey,
      });
      await rt.toolServerHosts?.();
      rt.toolsUrl?.('http://127.0.0.1:4242');
      const out = await rt.wrap(launch({ run: { uuid: conductorKey, id: 7 } }));
      expect(out.command).toContain(`'--network' 'bb-runtime-${conductorKey}'`);
      expect(calls).toContainEqual([
        'docker',
        [
          'network',
          'connect',
          `bb-runtime-${conductorKey}`,
          `bb-runtime-proxy-${conductorKey}`,
        ],
      ]);
    }
    expect([...state.networks].sort()).toEqual([
      'bb-runtime-aaa',
      'bb-runtime-bbb',
      'bb-runtime-egress',
    ]);
  });

  it('tells the agent the placeholder key the run holds', async () => {
    const out = await wrapped({ networks: new Set() });
    expect(out.command).toContain("'MODEL_KEY=bb-runtime-placeholder'");
    expect(out.command).toContain(
      "'MODEL_BASE_URL=http://bb-runtime-proxy-aaa:8081'",
    );
  });

  it('starts its sidecar with the credential by name and keeps it out of the run', async () => {
    const out = await wrapped({ networks: new Set() });
    const runCall = calls.find(([, a]) => a[0] === 'run' && a.includes('-d'));
    const args = runCall?.[1] ?? [];
    expect(args).toContain('bb-runtime-proxy-aaa');
    expect(args).toContain('MODEL_TOKEN');
    expect(args).toContain('BB_ALLOW=registry.npmjs.org');
    expect(args).toContain('BB_API_TARGET=https://api.example');
    expect(args).toContain(
      `BB_API_AUTH=${JSON.stringify(agent().modelApi!.auth)}`,
    );
    expect(args).toContain('BB_TOOLS=172.30.0.1:4242');
    expect(args.join(' ')).not.toContain('oauth');
    expect(calls).toContainEqual([
      'docker',
      ['network', 'connect', 'bb-runtime-aaa', 'bb-runtime-proxy-aaa'],
    ]);
    expect(out.env.MODEL_TOKEN).toBeUndefined();
    expect(out.command).toContain("'bb-runtime-aaa'");
  });

  it('takes no credential from the conductor env when no secrets are handed', async () => {
    const rt = dockerRuntime(allowOpts, fakeDocker({ networks: new Set() }));
    await rt.toolServerHosts?.();
    rt.toolsUrl?.('http://127.0.0.1:4242');
    await expect(rt.wrap(launch({ secrets: undefined }))).rejects.toThrow(
      'fake hint: set MODEL_TOKEN',
    );
  });

  it('hands the sidecar a file secret through the exec env, never argv', async () => {
    const seen: Array<{ args: string[]; env?: Record<string, string> }> = [];
    const base = fakeDocker({ networks: new Set() });
    const rt = dockerRuntime(allowOpts, {
      ...base,
      env: { XDG_CACHE_HOME: cache, HOME: join(root, 'home') },
      exec: async (file, args, opts) => {
        seen.push({ args, ...(opts?.env ? { env: opts.env } : {}) });
        return base.exec(file, args);
      },
    });
    await rt.toolServerHosts?.();
    rt.toolsUrl?.('http://127.0.0.1:4242');
    const out = await rt.wrap(
      launch({ secrets: { MODEL_TOKEN: 'from-file' } }),
    );
    const proxy = seen.find(
      ({ args }) => args[0] === 'run' && args.includes('-d'),
    );
    expect(proxy?.args).toContain('MODEL_TOKEN');
    expect(proxy?.args.join(' ')).not.toContain('from-file');
    expect(proxy?.env).toEqual({ MODEL_TOKEN: 'from-file' });
    expect(out.env.MODEL_TOKEN).toBeUndefined();
  });

  it('recreates a sidecar still attached to the old shared run network', async () => {
    const oldHash = shortHash(
      JSON.stringify([
        '172.30.0.1',
        '4242',
        allowOpts.network.allow,
        `bakers-runtime:1.2.3-${shortHash('install-agent')}`,
        agent().modelApi,
      ]),
    );
    await wrapped({ networks: new Set(), label: oldHash });
    expect(calls).toContainEqual([
      'docker',
      ['rm', '-f', 'bb-runtime-proxy-aaa'],
    ]);
  });

  it('recreates the sidecar only when its config changed', async () => {
    await wrapped({ networks: new Set(), label: 'stale' });
    expect(calls).toContainEqual([
      'docker',
      ['rm', '-f', 'bb-runtime-proxy-aaa'],
    ]);
    const hash = calls
      .find(([, a]) => a[0] === 'run' && a.includes('-d'))?.[1]
      .find((a) => a.startsWith('build.bakers.proxy='))
      ?.split('=')[1];
    calls = [];
    await wrapped({ networks: new Set(), label: hash });
    const sidecar = ([, a]: Call) =>
      a[0] === 'rm' || (a[0] === 'run' && !a.includes('--entrypoint'));
    expect(calls.some(sidecar)).toBe(false);
  });

  it('reports the hosts the proxy refused this run since its start, ignored ones left out', async () => {
    const state = {
      networks: new Set<string>(),
      logs: [
        'bb-runtime proxy listening {}',
        '{"denied":"getcomposer.org","from":"172.31.0.5"}',
        '{"denied":"other-run.example","from":"172.31.0.9"}',
        '{"denied":"one.one.one.one","from":"172.31.0.5"}',
        '{"denied":"getcomposer.org","from":"172.31.0.5"}',
        '',
      ].join('\n'),
    };
    const rt = dockerRuntime(
      {
        ...allowOpts,
        network: { ...allowOpts.network, ignore: ['one.one.one.one'] },
      },
      fakeDocker(state),
    );
    await rt.toolServerHosts?.();
    rt.toolsUrl?.('http://127.0.0.1:4242');
    await rt.wrap(launch());
    expect(await rt.blockedHosts?.({ uuid: 'r-uuid', id: 7 })).toEqual([
      'getcomposer.org',
    ]);
    const logs = calls.find(([, a]) => a[0] === 'logs')?.[1];
    expect(logs?.[1]).toBe('--since');
    expect(logs?.at(-1)).toBe('bb-runtime-proxy-aaa');
    expect(calls).toContainEqual([
      'docker',
      [
        'inspect',
        '-f',
        '{{(index .NetworkSettings.Networks "bb-runtime-aaa").IPAddress}}',
        'bb-run-r-uuid',
      ],
    ]);
  });

  it('reports nothing for a run it did not start and blocks nothing in host mode', async () => {
    const rt = dockerRuntime(allowOpts, fakeDocker({ networks: new Set() }));
    expect(await rt.blockedHosts?.({ uuid: 'r-uuid', id: 7 })).toEqual([]);
    expect(dockerRuntime({}, deps()).blockedHosts).toBeUndefined();
  });

  it('refuses the former network mode and allow list, naming the new keys', () => {
    expect(() =>
      dockerRuntime({ network: 'allowlist' } as never, deps()),
    ).toThrow(/with\.egress/);
    expect(() =>
      dockerRuntime({ allow: ['a.example'] } as never, deps()),
    ).toThrow(/network\.allow/);
  });

  it("never touches another conductor's sidecar", async () => {
    await wrapped({ networks: new Set(), label: 'stale' });
    const names = calls
      .flatMap(([, a]) => a)
      .filter((a) => a.includes('bb-runtime-proxy-'));
    expect(names.every((n) => n.includes('bb-runtime-proxy-aaa'))).toBe(true);
  });
});
