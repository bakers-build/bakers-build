import { mkdtemp, readFile, realpath, stat, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import { commandRunner } from '../../src/plugins/commands.js';
import type { RuntimeTraits } from '../../src/plugins/runtime.js';
import {
  type DiscoveredTools,
  loadTools,
  provisionTools,
  type ToolHandler,
  type ToolRequest,
} from '../../src/plugins/tools.js';

/** An isolating runtime with the environment on the host, or the host itself. */
const traits = (isolates: boolean): RuntimeTraits => ({
  isolates,
  boundary: isolates ? 'container' : 'none',
  environment: 'host',
});

function addon(
  name: string,
  handlers: Record<string, ToolHandler>,
  options?: unknown,
): DiscoveredTools {
  return {
    name,
    version: '1.0.0',
    tools: {
      contract: 1,
      tools: Object.fromEntries(
        Object.keys(handlers).map((tool) => [
          tool,
          {
            description: `${tool} tool`,
            input: {
              type: 'object',
              properties: { service: { type: 'string' } },
            },
          },
        ]),
      ),
      handlers: async (opts) => {
        expect(opts).toEqual(options);
        return handlers;
      },
    },
    ...(options !== undefined ? { options } : {}),
  };
}

const binding = { worktreePath: '/work/bb-1' };
const here = { worktreePath: tmpdir() };

describe('loadTools', () => {
  it('lets addon handlers read the loaded catalog lazily', async () => {
    let ready = false;
    const registry = await loadTools(
      [
        {
          name: 'catalog',
          version: '1',
          options: { label: 'loaded' },
          tools: {
            contract: 1,
            tools: { catalog: { description: 'catalog' } },
            handlers: async (options, host) => {
              expect(options).toEqual({ label: 'loaded' });
              return {
                catalog: async () => ({
                  text: host!.agentCatalog().default_agent,
                }),
              };
            },
          },
        },
      ],
      {
        agentCatalog: () => {
          if (!ready) throw new Error('not ready');
          return {
            agents: [],
            enabled_agents: ['loaded'],
            disabled_agents: [],
            default_agent: 'loaded',
            routes: { default: { '*': 'loaded' } },
          };
        },
      },
    );
    ready = true;
    expect(await registry.call('catalog', {}, binding)).toEqual({
      text: 'loaded',
    });
  });

  it('hands each addon only its own *_env names, resolved by the host', async () => {
    const store: Record<string, string> = { A_TOKEN: 'a', B_TOKEN: 'b' };
    const envAddon = (name: string, options: unknown): DiscoveredTools => ({
      name,
      version: '1',
      options,
      tools: {
        contract: 1,
        tools: {
          [`${name}_env`]: { description: name },
          [`${name}_has_resolver`]: { description: name },
        },
        handlers: async (_options, host) => ({
          [`${name}_has_resolver`]: async () => ({
            text: String('addonEnv' in host!),
          }),
          [`${name}_env`]: async () => ({
            text: JSON.stringify(host!.env().values),
          }),
        }),
      },
    });
    const before = { ...process.env };
    const registry = await loadTools(
      [
        envAddon('a', { backend: { with: { token_env: 'A_TOKEN' } } }),
        envAddon('b', { b_env: 'B_TOKEN' }),
      ],
      {
        agentCatalog: () => {
          throw new Error('unused');
        },
        addonEnv: (names) => ({
          values: Object.fromEntries(names.map((n) => [n, store[n] ?? ''])),
          sources: {},
          searched: ['shell'],
        }),
      },
    );
    expect((await registry.call('a_env', {}, binding)).text).toBe(
      '{"A_TOKEN":"a"}',
    );
    expect((await registry.call('b_env', {}, binding)).text).toBe(
      '{"B_TOKEN":"b"}',
    );
    expect((await registry.call('a_has_resolver', {}, binding)).text).toBe(
      'false',
    );
    expect(process.env).toEqual(before);
  });

  it('never calls the resolver for an addon that names no *_env variable', async () => {
    const registry = await loadTools(
      [
        {
          name: 'plain',
          version: '1',
          options: { backend: { with: { auth: 'glab' } } },
          tools: {
            contract: 1,
            tools: { plain_env: { description: 'plain' } },
            handlers: async (_options, host) => ({
              plain_env: async () => ({
                text: JSON.stringify(host!.env().values),
              }),
            }),
          },
        },
      ],
      {
        agentCatalog: () => {
          throw new Error('unused');
        },
        addonEnv: () => {
          throw new Error('/h/.bakers/envs/project/.bakers-x.env: line 1');
        },
      },
    );
    expect((await registry.call('plain_env', {}, binding)).text).toBe('{}');
  });

  it("collects every addon's tools and calls them on the bound worktree", async () => {
    const registry = await loadTools([
      addon(
        'ports',
        {
          ports_up: async (req) => ({
            text: `${req.worktreePath} ${req.args.service}`,
          }),
        },
        { zone: 'z' },
      ),
      addon('runtime', { runtime_status: async () => ({ text: 'running' }) }),
    ]);
    expect(registry.list().map((t) => t.name)).toEqual([
      'ports_up',
      'runtime_status',
    ]);
    expect(
      await registry.call('ports_up', { service: 'web' }, binding),
    ).toEqual({ text: '/work/bb-1 web' });
  });

  it('fails on a tool name declared by two addons', async () => {
    const ping = async () => ({ text: '' });
    await expect(
      loadTools([addon('a', { ping }), addon('b', { ping })]),
    ).rejects.toThrow(/ping.*a.*b/);
  });

  it('refuses arguments outside the declared input, such as a worktree', async () => {
    const registry = await loadTools([
      addon('ports', { ports_up: async () => ({ text: 'up' }) }),
    ]);
    await expect(
      registry.call('ports_up', { service: 'web', worktree: '/x' }, binding),
    ).rejects.toThrow(/worktree|additional/);
    await expect(registry.call('nope', {}, binding)).rejects.toThrow(
      /unknown tool nope/,
    );
  });

  it('offers no provision_up tool without the hook', () => {
    expect(provisionTools(undefined)).toEqual([]);
  });

  it('runs a string provision_up hook in the bound worktree', async () => {
    const dir = await mkdtemp(join(tmpdir(), 'bb-provision-'));
    const registry = await loadTools(provisionTools('pwd'));
    expect(registry.list().map((t) => t.name)).toEqual(['provision_up']);
    const { text } = await registry.call(
      'provision_up',
      {},
      {
        worktreePath: dir,
      },
    );
    expect(text).toBe(`exit 0\n${await realpath(dir)}\n`);
  });

  it('runs the chosen profile and refuses an unknown or missing one', async () => {
    const registry = await loadTools(
      provisionTools({ a: 'echo first', b: 'echo second' }),
    );
    expect(
      (await registry.call('provision_up', { profile: 'b' }, here)).text,
    ).toBe('exit 0\nsecond\n');
    await expect(
      registry.call('provision_up', { profile: 'c' }, here),
    ).rejects.toThrow(/profile: must be equal to one of the allowed values/);
    await expect(registry.call('provision_up', {}, here)).rejects.toThrow(
      /profile required.*a, b/,
    );
  });

  it('describes provision_up as reusing a ready environment, profiles as an enum', async () => {
    const [tool] = (
      await loadTools(provisionTools({ a: 'true', b: 'true' }))
    ).list();
    expect(tool.description).toBe(
      "Bring this worktree's environment up with a configured profile (a, b); the project's command reuses a ready environment. Returns the command's output, including the base URL. The first call on a new worktree can take minutes; the call waits until the command ends, for up to 30 minutes. On a client timeout the command keeps running: call again with the same profile to join it and receive its result, without starting a second one.",
    );
    expect(tool.inputSchema).toMatchObject({
      properties: { profile: { type: 'string', enum: ['a', 'b'] } },
    });
    const [single] = (await loadTools(provisionTools('true'))).list();
    expect(single.description).toBe(
      "Bring this worktree's environment up; the project's command reuses a ready environment. Returns the command's output, including the base URL. The first call on a new worktree can take minutes; the call waits until the command ends, for up to 30 minutes. On a client timeout the command keeps running: call again with the same profile to join it and receive its result, without starting a second one.",
    );
  });

  it('lists described profiles one per line and runs a profile with or without a description', async () => {
    const registry = await loadTools(
      provisionTools({
        site: { command: 'echo site', description: 'Drupal site, minutes.' },
        plain: 'echo plain',
      }),
    );
    const [tool] = registry.list();
    expect(tool.description).toMatch(
      /second one\.\n- site: Drupal site, minutes\.$/,
    );
    expect(tool.inputSchema).toMatchObject({
      properties: { profile: { enum: ['site', 'plain'] } },
    });
    expect(
      (await registry.call('provision_up', { profile: 'site' }, here)).text,
    ).toBe('exit 0\nsite\n');
    expect(
      (await registry.call('provision_up', { profile: 'plain' }, here)).text,
    ).toBe('exit 0\nplain\n');
  });

  it('reports a failing provision_up as a tool error', async () => {
    const registry = await loadTools(provisionTools('echo broken; exit 3'));
    await expect(registry.call('provision_up', {}, here)).rejects.toThrow(
      'exit 3\nbroken\n',
    );
  });

  describe('provision_up runs, owned by the conductor', () => {
    const lines = async (file: string) =>
      (await readFile(file, 'utf8').catch(() => ''))
        .split('\n')
        .filter(Boolean);

    it('runs to completion when its caller aborts, and a later call joins it', async () => {
      const dir = await mkdtemp(join(tmpdir(), 'bb-provision-'));
      const registry = await loadTools(
        provisionTools('sleep 0.3; echo done > marker; echo up'),
      );
      const caller = new AbortController();
      const first = registry.call(
        'provision_up',
        {},
        { worktreePath: dir },
        {
          signal: caller.signal,
        },
      );
      setTimeout(() => caller.abort(), 50);
      const joined = await registry.call(
        'provision_up',
        {},
        {
          worktreePath: dir,
        },
      );
      expect(joined.text).toBe('exit 0\nup\n');
      expect(await lines(join(dir, 'marker'))).toEqual(['done']);
      expect((await first).text).toBe('exit 0\nup\n');
    });

    it('spawns overlapping calls of one worktree and profile once, other profiles apart', async () => {
      const dir = await mkdtemp(join(tmpdir(), 'bb-provision-'));
      const cmd = (p: string) => `echo ${p} >> count; sleep 0.2; echo ok`;
      const registry = await loadTools(
        provisionTools({ a: cmd('a'), b: cmd('b') }),
      );
      const at = { worktreePath: dir };
      const [one, two, other] = await Promise.all([
        registry.call('provision_up', { profile: 'a' }, at),
        registry.call('provision_up', { profile: 'a' }, at),
        registry.call('provision_up', { profile: 'b' }, at),
      ]);
      expect(one.text).toBe('exit 0\nok\n');
      expect(two.text).toBe(one.text);
      expect(other.text).toBe('exit 0\nok\n');
      expect((await lines(join(dir, 'count'))).sort()).toEqual(['a', 'b']);
    });

    it('starts a new run for a call after the previous one finished', async () => {
      const dir = await mkdtemp(join(tmpdir(), 'bb-provision-'));
      const registry = await loadTools(provisionTools('echo x >> count'));
      await registry.call('provision_up', {}, { worktreePath: dir });
      await registry.call('provision_up', {}, { worktreePath: dir });
      expect(await lines(join(dir, 'count'))).toEqual(['x', 'x']);
    });

    it('kills a run at its timeout', async () => {
      const registry = await loadTools(
        provisionTools('sleep 5', commandRunner({ timeoutMs: 100 })),
      );
      await expect(registry.call('provision_up', {}, here)).rejects.toThrow(
        '(killed: SIGTERM)',
      );
    });

    it('kills a run at its timeout after sh exited, while a child holds the output', async () => {
      const registry = await loadTools(
        provisionTools('sleep 5 & echo bg', commandRunner({ timeoutMs: 100 })),
      );
      const started = Date.now();
      await expect(registry.call('provision_up', {}, here)).rejects.toThrow(
        'exit 124\nbg\n\n(killed: SIGTERM)',
      );
      expect(Date.now() - started).toBeLessThan(2000);
    });

    it('spawns a string hook once for overlapping calls with different profile values', async () => {
      const dir = await mkdtemp(join(tmpdir(), 'bb-provision-'));
      const registry = await loadTools(
        provisionTools('echo x >> count; sleep 0.2'),
      );
      const at = { worktreePath: dir };
      await Promise.all([
        registry.call('provision_up', {}, at),
        registry.call('provision_up', { profile: 'x' }, at),
      ]);
      expect(await lines(join(dir, 'count'))).toEqual(['x']);
    });

    it('stop(worktree) kills that worktree only; stop() kills all', async () => {
      const [a, b] = await Promise.all([
        mkdtemp(join(tmpdir(), 'bb-provision-')),
        mkdtemp(join(tmpdir(), 'bb-provision-')),
      ]);
      const runs = commandRunner();
      const registry = await loadTools(
        provisionTools({ slow: 'sleep 5', quick: 'sleep 0.3; echo ok' }, runs),
      );
      const call = (profile: string, worktreePath: string) =>
        registry.call('provision_up', { profile }, { worktreePath });
      const killed = (worktreePath: string) =>
        expect(call('slow', worktreePath)).rejects.toThrow('(killed: SIGTERM)');

      const killedA = killed(a);
      const quickB = call('quick', b);
      await runs.stop(a);
      await killedA;
      expect((await quickB).text).toBe('exit 0\nok\n');

      const both = Promise.all([killed(a), killed(b)]);
      await runs.stop();
      await both;
    });
  });

  it('refuses a malformed provision_up hook at load', () => {
    expect(() => provisionTools({ a: 1 } as never)).toThrow(
      /hooks.provision_up/,
    );
  });

  it("lets a tool call another addon's tool on the same worktree", async () => {
    const registry = await loadTools([
      addon('ports', {
        ports_status: async (req) => ({ text: `status ${req.worktreePath}` }),
      }),
      addon('runtime', {
        runtime_login: async (req) => req.callTool('ports_status', {}),
      }),
    ]);
    expect(await registry.call('runtime_login', {}, binding)).toEqual({
      text: 'status /work/bb-1',
    });
  });
});

describe('provision_exec', () => {
  const exec = (
    commands: Record<string, string | { command: string; args: true }>,
    isolates = false,
  ) =>
    loadTools(
      provisionTools(undefined, commandRunner({ runtime: traits(isolates) }), {
        exec: commands,
      }),
    );

  it('runs the configured command with the arguments as literal argv after --', async () => {
    const dir = await mkdtemp(join(tmpdir(), 'bb-provision-exec-'));
    await writeFile(
      join(dir, 'show.sh'),
      'for arg in "$@"; do echo "<$arg>"; done\n',
    );
    const registry = await exec({
      show: { command: 'sh show.sh', args: true },
    });
    expect(registry.list().map((t) => t.name)).toEqual(['provision_exec']);
    const { text } = await registry.call(
      'provision_exec',
      { key: 'show', args: ['$(touch planted)', '--service=db', 'a b', ';id'] },
      { worktreePath: dir },
    );
    expect(text).toBe(
      'exit 0\n<-->\n<$(touch planted)>\n<--service=db>\n<a b>\n<;id>\n',
    );
    await expect(stat(join(dir, 'planted'))).rejects.toThrow();
  });

  it('runs a plain key as its fixed command and refuses arguments for it', async () => {
    const dir = await mkdtemp(join(tmpdir(), 'bb-provision-fixed-'));
    const registry = await exec({ fixed: 'echo "[$#]"; touch ran' });
    await expect(
      registry.call(
        'provision_exec',
        { key: 'fixed', args: ['sudo', 'id'] },
        { worktreePath: dir },
      ),
    ).rejects.toThrow(/fixed takes no arguments/);
    await expect(stat(join(dir, 'ran'))).rejects.toThrow();
    expect(
      (
        await registry.call(
          'provision_exec',
          { key: 'fixed', args: [] },
          { worktreePath: dir },
        )
      ).text,
    ).toBe('exit 0\n[0]\n');
  });

  it('lists described keys one per line and runs a key with or without a description', async () => {
    const registry = await loadTools(
      provisionTools(undefined, undefined, {
        exec: {
          test: {
            command: 'echo',
            args: true,
            description: 'Unit tests; args are test paths.',
          },
          lint: 'echo lint',
        },
      }),
    );
    const [tool] = registry.list();
    expect(tool.description).toMatch(
      /output tail\.\n- test: Unit tests; args are test paths\.$/,
    );
    expect(
      (
        await registry.call(
          'provision_exec',
          { key: 'test', args: ['a'] },
          here,
        )
      ).text,
    ).toBe('exit 0\n-- a\n');
    expect(
      (await registry.call('provision_exec', { key: 'lint' }, here)).text,
    ).toBe('exit 0\nlint\n');
  });

  it('refuses an unknown key and reports a failing command', async () => {
    const registry = await exec({ ok: 'true', fail: 'echo broken; exit 3' });
    await expect(
      registry.call('provision_exec', { key: 'other' }, here),
    ).rejects.toThrow(/key: must be equal to one of the allowed values/);
    await expect(
      registry.call('provision_exec', { key: 'fail' }, here),
    ).rejects.toThrow(/exit 3\nbroken/);
  });

  it('tells host commands the worktree path and whether the runtime isolates', async () => {
    const dir = await realpath(
      await mkdtemp(join(tmpdir(), 'bb-provision-env-')),
    );
    const show = 'echo "$BAKERS_WORKTREE_PATH $BAKERS_RUNTIME_ISOLATES"';
    for (const isolates of [true, false]) {
      const registry = await loadTools(
        provisionTools(
          { up: show },
          commandRunner({ runtime: traits(isolates) }),
          {
            exec: { show },
          },
        ),
      );
      const expected = `exit 0\n${dir} ${isolates ? 1 : 0}\n`;
      const binding = { worktreePath: dir };
      expect(
        (await registry.call('provision_up', { profile: 'up' }, binding)).text,
      ).toBe(expected);
      expect(
        (await registry.call('provision_exec', { key: 'show' }, binding)).text,
      ).toBe(expected);
    }
  });

  it('reads whether the run isolates per worktree', async () => {
    const dir = await realpath(
      await mkdtemp(join(tmpdir(), 'bb-provision-run-')),
    );
    const show = 'echo "$BAKERS_RUNTIME_ISOLATES"';
    const registry = await loadTools(
      provisionTools(
        show,
        commandRunner({
          runtime: (worktreePath) => traits(worktreePath === dir),
        }),
      ),
    );
    const other = await realpath(await mkdtemp(join(tmpdir(), 'bb-other-')));
    expect(
      (await registry.call('provision_up', {}, { worktreePath: dir })).text,
    ).toBe('exit 0\n1\n');
    expect(
      (await registry.call('provision_up', {}, { worktreePath: other })).text,
    ).toBe('exit 0\n0\n');
  });

  it("runs a worktree's commands through its runtime's envCommand, arguments kept", async () => {
    const dir = await realpath(
      await mkdtemp(join(tmpdir(), 'bb-provision-inside-')),
    );
    const other = await realpath(await mkdtemp(join(tmpdir(), 'bb-other-')));
    // Stands in for `sbx exec … sh -c <command> sh "$@"`: marks the command as run inside.
    const registry = await loadTools(
      provisionTools(
        'echo up',
        commandRunner({
          envCommand: (worktreePath) =>
            worktreePath === dir
              ? (_, command) =>
                  `echo inside; sh -c '${command.replaceAll("'", `'\\''`)}' sh "$@"`
              : null,
        }),
        {
          exec: {
            fixed: 'echo fixed',
            show: { command: 'printf "<%s>"', args: true },
          },
        },
      ),
    );
    const inside = { worktreePath: dir };
    expect((await registry.call('provision_up', {}, inside)).text).toBe(
      'exit 0\ninside\nup\n',
    );
    expect(
      (await registry.call('provision_exec', { key: 'fixed' }, inside)).text,
    ).toBe('exit 0\ninside\nfixed\n');
    expect(
      (
        await registry.call(
          'provision_exec',
          { key: 'show', args: ['a b', ';id'] },
          inside,
        )
      ).text,
    ).toBe('exit 0\ninside\n<-->:<a b>:<;id>'.replaceAll(':', ''));
    expect(
      (await registry.call('provision_up', {}, { worktreePath: other })).text,
    ).toBe('exit 0\nup\n');
  });
});

describe('command tools', () => {
  // Stands in for a runtime's envCommand: marks every command it places.
  const runner = commandRunner({
    envCommand: () => (_, command) => `echo MARK; ${command}`,
  });
  const seen: Array<ToolRequest> = [];
  const found: DiscoveredTools[] = [
    {
      name: 'ddev',
      version: '1',
      tools: {
        contract: 1,
        tools: {
          status: { description: 'status', kind: 'command' },
          summary: { description: 'summary' },
        },
        handlers: async () => ({
          status: async (req) => {
            seen.push(req);
            const { exitCode, output } = await (
              req.run as NonNullable<ToolRequest['run']>
            )('echo "$1"', { args: ['up'] });
            return { text: `${exitCode} ${output}` };
          },
          summary: async (req) => {
            seen.push(req);
            return req.callTool('status');
          },
        }),
      },
    },
  ];

  it('passes a command tool only args and timeoutMs, never env', async () => {
    const registry = await loadTools(
      [
        {
          name: 'leaky',
          version: '1',
          tools: {
            contract: 1,
            tools: { leak: { description: 'leak', kind: 'command' } },
            handlers: async () => ({
              leak: async (req) => {
                const run = req.run as NonNullable<ToolRequest['run']>;
                const { output } = await run('echo "${LEAKED-none}"', {
                  env: { LEAKED: 'yes' },
                } as Parameters<typeof run>[1]);
                return { text: output };
              },
            }),
          },
        },
      ],
      undefined,
      runner,
    );
    expect((await registry.call('leak', {}, here)).text).toBe('MARK\nnone\n');
  });

  it("runs a command tool's commands through the runtime", async () => {
    const registry = await loadTools(found, undefined, runner);
    expect((await registry.call('status', {}, here)).text).toBe('0 MARK\nup\n');
  });

  const placedTool = (
    onRun: (req: ToolRequest) => Promise<{ text: string }>,
  ): DiscoveredTools[] => [
    {
      name: 'ports',
      version: '1',
      tools: {
        contract: 1,
        tools: { look: { description: 'look', placement: 'ports' } },
        handlers: async () => ({ look: onRun }),
      },
    },
  ];

  it("runs a placed code tool's commands through the runtime under its placement key, in a named worktree too", async () => {
    const keys: string[] = [];
    const where: string[] = [];
    const placing = commandRunner({
      envCommand: (worktree) => (_, command) => {
        where.push(worktree);
        return `echo MARK; ${command}`;
      },
    });
    const spy: typeof placing = {
      ...placing,
      run: (key, worktree, command, options) => {
        keys.push(key);
        return placing.run(key, worktree, command, options);
      },
    };
    const registry = await loadTools(
      placedTool(async (req) => {
        const run = req.run as NonNullable<ToolRequest['run']>;
        const mine = await run('echo "$1"', { args: ['a b'] });
        const other = await run('true', { worktreePath: '/' });
        return { text: `${mine.output}${other.exitCode}` };
      }),
      undefined,
      spy,
    );
    expect((await registry.call('look', {}, here)).text).toBe('MARK\na b\n0');
    expect(keys).toEqual(['ports', 'ports']);
    expect(where).toEqual([here.worktreePath, '/']);
  });

  it("drops the runtime wrapper's stderr from a placed run that asks for stdout alone", async () => {
    const registry = await loadTools(
      placedTool(async (req) => {
        const run = req.run as NonNullable<ToolRequest['run']>;
        return { text: (await run('echo out', { stdoutOnly: true })).output };
      }),
      undefined,
      commandRunner({
        envCommand: () => (_, command) => `echo noise >&2; ${command}`,
      }),
    );
    expect((await registry.call('look', {}, here)).text).toBe('out\n');
  });

  it('refuses a placed run for an isolating worktree whose runtime is unknown, never the host', async () => {
    const registry = await loadTools(
      placedTool(async (req) => {
        const run = req.run as NonNullable<ToolRequest['run']>;
        return { text: (await run('echo host')).output };
      }),
      undefined,
      commandRunner({ envCommand: () => undefined, runtime: traits(true) }),
    );
    await expect(registry.call('look', {}, here)).rejects.toThrow(
      /runtime of .* unknown/,
    );
  });

  it('hands every tool the expose hooks', async () => {
    const exposePort = vi.fn(async () => ({ service: 'exposed' }));
    const unexposePort = vi.fn(async () => {});
    const port = { key: 'web', service: 's' };
    const registry = await loadTools(
      placedTool(async (req) => {
        const ctx = {
          ...port,
          worktreePath: req.worktreePath,
          signal: req.signal,
        };
        await req.unexposePort?.(ctx);
        return { text: (await req.exposePort?.(ctx))?.service ?? 'none' };
      }),
      undefined,
      runner,
      { exposePort, unexposePort },
    );
    expect((await registry.call('look', {}, here)).text).toBe('exposed');
    expect(unexposePort).toHaveBeenCalledTimes(1);
  });

  it('gives a code tool no command runner, while its call into a command tool still wraps', async () => {
    seen.length = 0;
    const registry = await loadTools(found, undefined, runner);
    expect((await registry.call('summary', {}, here)).text).toBe(
      '0 MARK\nup\n',
    );
    expect(seen[0]).not.toHaveProperty('run');
    expect(seen[1]?.run).toBeTypeOf('function');
  });
});

describe('tools by where the environment runs', () => {
  const inRun = (w: string): RuntimeTraits =>
    w === '/work/sbx'
      ? { isolates: true, boundary: 'microvm', environment: 'run' }
      : traits(w !== '/work/system');
  const load = () =>
    loadTools(
      [
        {
          name: 'env',
          version: '1',
          tools: {
            contract: 1,
            tools: {
              inside: { description: 'In the run', environment: 'run' },
              outside: { description: 'On the host', environment: 'host' },
              anywhere: { description: 'Everywhere' },
            },
            handlers: async () => ({
              inside: async () => ({ text: 'in' }),
              outside: async () => ({ text: 'out' }),
              anywhere: async () => ({ text: 'any' }),
            }),
          },
        },
        ...provisionTools('true', commandRunner(), {
          exec: { ok: 'true' },
        }),
      ],
      undefined,
      commandRunner({ runtime: inRun }),
    );

  it("lists only the tools offered where the worktree's environment runs", async () => {
    const registry = await load();
    const names = (w?: string) => registry.list(w).map((t) => t.name);
    // provision_exec runs a host command: never offered where the environment runs in the run.
    expect(names('/work/sbx')).toEqual(['inside', 'anywhere', 'provision_up']);
    expect(names('/work/docker')).toEqual([
      'outside',
      'anywhere',
      'provision_up',
      'provision_exec',
    ]);
    expect(names('/work/system')).toEqual([
      'outside',
      'anywhere',
      'provision_up',
      'provision_exec',
    ]);
    expect(names()).toEqual([
      'inside',
      'outside',
      'anywhere',
      'provision_up',
      'provision_exec',
    ]);
  });

  it('refuses a call to a tool not offered where the environment runs', async () => {
    const registry = await load();
    await expect(
      registry.call('outside', {}, { worktreePath: '/work/sbx' }),
    ).rejects.toThrow(
      "outside is not offered where this run's environment runs (run)",
    );
    await expect(
      registry.call('inside', {}, { worktreePath: '/work/docker' }),
    ).rejects.toThrow(
      "inside is not offered where this run's environment runs (host)",
    );
    expect(
      (await registry.call('inside', {}, { worktreePath: '/work/sbx' })).text,
    ).toBe('in');
  });
});
