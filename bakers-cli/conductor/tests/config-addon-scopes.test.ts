import { copyFileSync, mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { loadConductorConfig } from '../src/config.js';

// One addons[] per scope: the machine and the project conductor config are
// read the same way, and each addon declares where it may be listed.

const projectConfig = (addons = '') => `
const slot = (kind) => ({ kind, id: kind, requiredModules: [] });
export default {
  server: slot('server'),
  executor: slot('executor'),
  worktree: slot('worktree'),${addons ? `\n  addons: [${addons}],` : ''}
  project: { name: 'bakers' },
};
`;

function writeMachine(body: string): string {
  const home = mkdtempSync(join(tmpdir(), 'bakers-scope-home-'));
  mkdirSync(join(home, '.bakers'));
  // Every machine file names itself; the schema requires both keys.
  writeFileSync(
    join(home, '.bakers/machine.config.js'),
    body.replace(
      'export default {',
      "export default { machine_id: 'm1', label: 'M1',",
    ),
  );
  vi.stubEnv('HOME', home);
  return join(home, '.bakers/machine.config.js');
}

function writeProject(content: string): string {
  const dir = join(
    mkdtempSync(join(tmpdir(), 'bakers-scope-project-')),
    '.bakers',
  );
  mkdirSync(dir);
  const file = join(dir, 'project.config.js');
  writeFileSync(file, content);
  return file;
}

async function captureWarnings<T>(
  fn: () => Promise<T>,
): Promise<{ warnings: string[]; result: T }> {
  const warnings: string[] = [];
  const spy = vi.spyOn(console, 'warn').mockImplementation((...a) => {
    warnings.push(a.join(' '));
  });
  try {
    return { warnings, result: await fn() };
  } finally {
    spy.mockRestore();
  }
}

afterEach(() => vi.unstubAllEnvs());

describe('conductor addons per scope', () => {
  it('loads Tailscale only from the machine scope', async () => {
    const entry = `{ use: '@bakers-build/addon-tailscale', with: { ssh_user: 'christian' } }`;
    writeMachine(
      `export default { addons: ['@bakers-build/addon-codex', ${entry}] };`,
    );
    const config = await loadConductorConfig(writeProject(projectConfig()));
    expect(
      config.hookListeners?.some(
        (hook) => typeof hook.before_conductor_start === 'function',
      ),
    ).toBe(true);
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(writeProject(projectConfig(entry))),
    );
    // Only the implicit machine entry: the project's is not loaded.
    expect((result.hookListeners ?? []).map((hook) => hook.id)).toEqual([
      'tailscale',
    ]);
    expect(
      warnings.some(
        (warning) =>
          warning.includes('addon-tailscale') && warning.includes('not loaded'),
      ),
    ).toBe(true);
  });

  it('loads Tailscale implicitly when the machine lists none', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    const config = await loadConductorConfig(writeProject(projectConfig()));
    const ids = (config.hookListeners ?? []).map((hook) => hook.id);
    expect(ids).toEqual(['tailscale']);
    expect(typeof config.hookListeners?.[0]?.runner_started).toBe('function');
  });

  it('an explicit machine Tailscale entry is the only one', async () => {
    writeMachine(
      `export default { addons: ['@bakers-build/addon-codex', { use: '@bakers-build/addon-tailscale', with: { ssh_user: 'christian' } }] };`,
    );
    const config = await loadConductorConfig(writeProject(projectConfig()));
    expect((config.hookListeners ?? []).map((hook) => hook.id)).toEqual([
      'tailscale',
    ]);
  });

  it('agent harness from machine addons[] becomes a candidate', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    const cfg = await loadConductorConfig(writeProject(projectConfig()));
    expect(cfg.agents.map((c) => c.alias)).toContain('codex');
  });

  it('agent harness in a project addons[] is reported and not loaded', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    const project = writeProject(projectConfig("'@bakers-build/addon-grok'"));
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(project),
    );
    expect(result.agents.map((c) => c.alias)).not.toContain('grok');
    const scopeWarn = warnings.filter((w) =>
      w.includes("'@bakers-build/addon-grok' is not loaded"),
    );
    expect(scopeWarn).toHaveLength(1);
    expect(scopeWarn[0]).toContain(project);
    expect(scopeWarn[0]).toContain('~/.bakers/machine.config.js');
  });

  it('herdr in machine addons[] is reported and not loaded', async () => {
    const machine = writeMachine(
      `export default { addons: ['@bakers-build/addon-codex', '@bakers-build/addon-herdr'] };`,
    );
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(writeProject(projectConfig())),
    );
    expect((result.hookListeners ?? []).map((hook) => hook.id)).toEqual([
      'tailscale',
    ]);
    const scopeWarn = warnings.filter((w) =>
      w.includes("'@bakers-build/addon-herdr' is not loaded"),
    );
    expect(scopeWarn).toHaveLength(1);
    expect(scopeWarn[0]).toContain(machine);
    expect(scopeWarn[0]).toContain('.bakers/project.config.js');
  });

  it('the machine executor overrides the project executor', async () => {
    writeMachine(
      `export default { addons: ['@bakers-build/addon-codex'], executor: { kind: 'executor', id: 'herdr-core', requiredModules: [] } };`,
    );
    const cfg = await loadConductorConfig(writeProject(projectConfig()));
    expect(cfg.executor.id).toBe('herdr-core');
    // Workspace and remote stay project-owned.
    expect(cfg.workspace.id).toBe('worktree');
    expect(cfg.remote.id).toBe('server');
  });

  it('without a machine executor the project executor stays', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    const cfg = await loadConductorConfig(writeProject(projectConfig()));
    expect(cfg.executor.id).toBe('executor');
  });

  it('a machine executor descriptor resolves the named addon', async () => {
    writeMachine(
      `export default { addons: ['@bakers-build/addon-codex'], executor: { use: '@bakers-build/addon-orca' } };`,
    );
    const cfg = await loadConductorConfig(writeProject(projectConfig()));
    expect(cfg.executor.id).toBe('orca');
  });

  it('a project on herdr runs herdr-core on a machine that sets it', async () => {
    writeMachine(
      `export default { addons: ['@bakers-build/addon-codex'], executor: { use: '@bakers-build/addon-herdr-core' } };`,
    );
    const project = writeProject(
      projectConfig().replace(
        "executor: slot('executor'),",
        "executor: { use: '@bakers-build/addon-herdr' },",
      ),
    );
    const cfg = await loadConductorConfig(project);
    expect(cfg.executor.id).toBe('herdr-core');
  });

  it('a machine selects the Rex executor by its package', async () => {
    writeMachine(
      `export default { addons: ['@bakers-build/addon-codex'], executor: { use: '@bakers-build/addon-rex' } };`,
    );
    const cfg = await loadConductorConfig(writeProject(projectConfig()));
    expect(cfg.executor.id).toBe('rex');
  });

  it('agents.addons is an unknown key', async () => {
    writeMachine(
      `export default { agents: { addons: ['@bakers-build/addon-codex'] } };`,
    );
    await expect(
      loadConductorConfig(writeProject(projectConfig())),
    ).rejects.toThrow('agents.addons unknown key');
  });

  it('catalog harness must be in machine addons[]', async () => {
    writeMachine(`export default {
      addons: ['@bakers-build/addon-codex'],
      agents: { catalog: [{ harness: '@bakers-build/addon-pi', alias: 'pi' }] },
    };`);
    await expect(
      loadConductorConfig(writeProject(projectConfig())),
    ).rejects.toThrow(
      "agents.catalog[0] harness '@bakers-build/addon-pi' must also appear in machine.config.js addons[]",
    );
  });
});

describe('shared run permissions from the machine and project config', () => {
  const projectWithPermissions = (permissions: string) =>
    projectConfig().replace(
      "project: { name: 'bakers' },",
      `project: { name: 'bakers' },\n  permissions: ${permissions},`,
    );

  it('every harness gets both layers, with sources and warnings', async () => {
    writeMachine(`export default {
      addons: ['@bakers-build/addon-claude', '@bakers-build/addon-codex'],
      permissions: { mode: 'sandbox', sandbox: { allow_write: ['$inherit', '/srv/cache'] } },
    };`);
    const project = writeProject(
      projectWithPermissions(
        "{ sandbox: { trusted_commands: ['$inherit', 'make'], deny_read: ['$inherit', '~/.aws'] } }",
      ),
    );
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(project),
    );
    const permissions = (alias: string) =>
      result.agents.find((c) => c.alias === alias)?.agent.permissions;
    expect(
      permissions('opus')?.sandbox.trusted_commands.entries,
    ).toContainEqual({
      value: 'make',
      source: 'project',
    });
    expect(permissions('opus')?.sandbox.allow_write.entries).toEqual([
      { value: '/srv/cache', source: 'machine' },
    ]);
    expect(permissions('codex')?.sandbox.trusted_commands.entries).toEqual([
      { value: 'make', source: 'project' },
    ]);
    const loosening = warnings.filter((w) => w.includes('loosens'));
    expect(loosening).toHaveLength(1);
    expect(loosening[0]).toContain('trusted_commands');
    expect(loosening[0]).toContain('make');
    expect(loosening[0]).toContain(project);
    const skipped = warnings.filter((w) => w.includes('not applied'));
    expect(skipped).toEqual([
      expect.stringContaining('codex: project permissions.sandbox.deny_read'),
    ]);
  });

  it('warns once per project loosening of mode, lists and default reads', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    const { warnings } = await captureWarnings(() =>
      loadConductorConfig(
        writeProject(
          projectWithPermissions(
            "{ mode: 'yolo', sandbox: { allow_write: ['/x'], deny_read: [] } }",
          ),
        ),
      ),
    );
    const loosening = warnings.filter((w) => w.includes('loosens'));
    expect(loosening).toHaveLength(3);
    expect(loosening.join('\n')).toMatch(/mode 'yolo'/);
    expect(loosening.join('\n')).toMatch(/allow_write/);
    expect(loosening.join('\n')).toMatch(/deny_read.*without '\$inherit'/);
  });

  it('a project that only adds read denials is not a loosening', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-claude'] };`);
    const { warnings } = await captureWarnings(() =>
      loadConductorConfig(
        writeProject(
          projectWithPermissions(
            "{ sandbox: { deny_read: ['$inherit', '~/.aws'] } }",
          ),
        ),
      ),
    );
    expect(warnings.filter((w) => w.includes('loosens'))).toEqual([]);
  });

  it('a malformed shared block fails loading and names its file', async () => {
    const machine = writeMachine(`export default {
      addons: ['@bakers-build/addon-codex'],
      permissions: { sandbox: { network: [] } },
    };`);
    await expect(
      loadConductorConfig(writeProject(projectConfig())),
    ).rejects.toThrow(`${machine}: permissions.sandbox.network unknown key`);
  });

  it('the old key security fails loading in the project and machine config', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    const project = writeProject(
      projectConfig().replace(
        "project: { name: 'bakers' },",
        "project: { name: 'bakers' },\n  security: { mode: 'sandbox' },",
      ),
    );
    await expect(loadConductorConfig(project)).rejects.toThrow(
      `${project}: security unknown key`,
    );
    const machine = writeMachine(`export default {
      addons: ['@bakers-build/addon-codex'],
      security: { mode: 'sandbox' },
    };`);
    await expect(
      loadConductorConfig(writeProject(projectConfig())),
    ).rejects.toThrow(`${machine}: security unknown key`);
  });
});

describe('kits of addons', () => {
  /** Writes `<name>.js` beside `config`, an addon whose kit `alias` is the folder `/<name>/<alias>`. */
  const kitAddon = (config: string, name: string, alias = 'tool') => {
    writeFileSync(
      join(dirname(config), `${name}.js`),
      `export const kits = (acc) => [...acc, { alias: '${alias}', description: 'A tool', kit: '/${name}/${alias}' }];`,
    );
    return `'./${name}.js'`;
  };
  const kit = (name: string, alias = 'tool') => ({
    alias,
    description: 'A tool',
    kit: `/${name}/${alias}`,
    addon: `./${name}.js`,
  });

  it('are offered from the project and the machine config, and chosen by neither', async () => {
    const machine = writeMachine(
      `export default { addons: ['@bakers-build/addon-codex', './m.js'] };`,
    );
    kitAddon(machine, 'm', 'one');
    const project = writeProject(projectConfig(`'./p.js'`));
    kitAddon(project, 'p', 'two');
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(project),
    );
    expect(result.addon_kits).toEqual([kit('m', 'one'), kit('p', 'two')]);
    expect(result.kits).toBeUndefined();
    expect(warnings).toEqual([]);
    // No kit is named, so none is watched.
    expect(result.watch_paths?.dirs).not.toContain('/m/one');
  });

  it("warn on one alias from two addons and put the project's last", async () => {
    const machine = writeMachine(
      `export default { addons: ['@bakers-build/addon-codex', './m.js'] };`,
    );
    kitAddon(machine, 'm');
    const project = writeProject(projectConfig(`'./p.js'`));
    kitAddon(project, 'p');
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(project),
    );
    expect(result.addon_kits).toEqual([kit('m'), kit('p')]);
    expect(warnings).toEqual([
      "warning: kit 'tool' comes from the addons ./m.js and ./p.js; ./p.js wins",
    ]);
  });
});

describe('restart_on_change and the watched files', () => {
  it('defaults restart_on_change to true and watches what was loaded', async () => {
    const machine = writeMachine(
      `export default { addons: ['@bakers-build/addon-codex'] };`,
    );
    const project = writeProject(projectConfig());
    const cfg = await loadConductorConfig(project);
    const dir = join(project, '..');

    expect(cfg.restart_on_change).toBe(true);
    expect(cfg.watch_paths?.files).toEqual([
      project,
      machine,
      join(dirname(machine), '.bakers.env'),
      join(dirname(machine), 'package-lock.json'),
      join(dir, 'package-lock.json'),
    ]);
    // The directory of each resolved addon module, not the package name;
    // the implicit Tailscale addon is loaded too.
    expect(cfg.watch_paths?.dirs).toHaveLength(2);
    expect(cfg.watch_paths?.dirs[0]).toMatch(/codex.*[/\\](dist|src)$/);
    expect(cfg.watch_paths?.dirs[1]).toMatch(/tailscale.*[/\\](dist|src)$/);
  });

  it('watches the secrets file under BAKERS_HOME', async () => {
    const machine = writeMachine(
      `export default { addons: ['@bakers-build/addon-codex'] };`,
    );
    const bakersHome = mkdtempSync(join(tmpdir(), 'bakers-scope-bh-'));
    copyFileSync(machine, join(bakersHome, 'machine.config.js'));
    vi.stubEnv('BAKERS_HOME', bakersHome);
    const cfg = await loadConductorConfig(writeProject(projectConfig()));

    expect(cfg.watch_paths?.files).toContain(join(bakersHome, '.bakers.env'));
  });

  it('watches no lock file beside a config outside .bakers', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    const app = mkdtempSync(join(tmpdir(), 'bakers-scope-app-'));
    const config = join(app, 'project.config.js');
    copyFileSync(writeProject(projectConfig()), config);
    const cfg = await loadConductorConfig(config);

    expect(cfg.watch_paths?.files).toContain(config);
    expect(cfg.watch_paths?.files).not.toContain(
      join(app, 'package-lock.json'),
    );
  });

  it('honours restart_on_change: false', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    const cfg = await loadConductorConfig(
      writeProject(
        projectConfig().replace(
          'project:',
          'restart_on_change: false,\n  project:',
        ),
      ),
    );
    expect(cfg.restart_on_change).toBe(false);
  });

  it('rejects a restart_on_change that is not a boolean', async () => {
    writeMachine(`export default { addons: ['@bakers-build/addon-codex'] };`);
    await expect(
      loadConductorConfig(
        writeProject(
          projectConfig().replace(
            'project:',
            "restart_on_change: 'no',\n  project:",
          ),
        ),
      ),
    ).rejects.toThrow(/restart_on_change must be boolean/);
  });
});

describe('the runtime slot', () => {
  const runtimePreset = (isolates: boolean) => `
export const scopes = ['machine'];
export const runtimes = (acc) => [...acc, {
  kind: 'runtime', id: 'probe', isolates: ${isolates}, requiredModules: [],
  createRuntime: async () => ({ id: 'probe', wrap: async (l) => l, cleanup: async () => {} }),
}];
`;
  const withRuntime = (
    isolates?: boolean,
    entry = "'@bakers-build/addon-claude'",
  ) => {
    const machine = writeMachine(`export default {
      permissions: { mode: 'sandbox', sandbox: {
        deny_read: ['$inherit', '/srv/private'],
        allow_write: ['/srv/cache'], trusted_commands: ['git'],
      } },
      addons: [${entry}, ${isolates === undefined ? '' : "'./runtime-probe.js'"}],
    };`);
    if (isolates !== undefined)
      writeFileSync(
        join(machine, '../runtime-probe.js'),
        runtimePreset(isolates),
      );
  };

  it.each([
    true,
    false,
    undefined,
  ])('preserves machine security and the agent command with runtime isolation %s', async (isolates) => {
    withRuntime();
    const host = await loadConductorConfig(writeProject(projectConfig()));
    const hostAgent = host.agents.find((c) => c.agent.id === 'claude')?.agent;
    withRuntime(isolates);
    const cfg = await loadConductorConfig(writeProject(projectConfig()));
    const agent = cfg.agents.find((c) => c.agent.id === 'claude')?.agent;
    expect(cfg.runtime?.id).toBe(isolates === undefined ? undefined : 'probe');
    expect(agent?.permissions?.mode).toEqual({
      value: 'sandbox',
      source: 'machine',
    });
    expect(agent?.permissions).toEqual(hostAgent?.permissions);
    const launched = await agent?.createAgent({} as never);
    const hostLaunched = await hostAgent?.createAgent({} as never);
    expect(launched?.launchCommand('x')).toBe(hostLaunched?.launchCommand('x'));
    expect(agent?.permissions?.sandbox.allow_write.entries).toEqual([
      { value: '/srv/cache', source: 'machine' },
    ]);
  });

  it('keeps explicit agent sandbox options under an isolating runtime', async () => {
    withRuntime(
      true,
      `{ use: '@bakers-build/addon-claude', with: {
      permissions: 'sandbox', sandbox: { deny_read: ['$inherit', '/srv/agent-private'] },
    } }`,
    );
    const cfg = await loadConductorConfig(writeProject(projectConfig()));
    const agent = cfg.agents.find((c) => c.agent.id === 'claude')?.agent;
    expect(agent?.permissions?.mode).toEqual({
      value: 'sandbox',
      source: 'agent',
    });
    expect(agent?.permissions?.sandbox.deny_read.entries).toContainEqual({
      value: '/srv/agent-private',
      source: 'agent',
    });
    expect(agent?.permissions?.not_applied).toEqual([]);
  });
});

describe('slot keys: machine value, project value only where allowed', () => {
  // A runtime package beside the machine file that records the `with` it gets.
  const runtimePackage = (
    machine: string,
    name: string,
    id: string,
    schema: object,
  ) => {
    const dir = join(dirname(machine), 'node_modules', '@fx', name);
    mkdirSync(dir, { recursive: true });
    writeFileSync(
      join(dir, 'package.json'),
      JSON.stringify({
        name: `@fx/${name}`,
        type: 'module',
        exports: {
          './preset': './preset.js',
          './options.schema.json': './options.schema.json',
        },
      }),
    );
    writeFileSync(
      join(dir, 'preset.js'),
      `export const scopes = ['machine'];
export const runtimes = (acc, options) => [...acc, {
  kind: 'runtime', id: '${id}', isolates: false, requiredModules: [], options,
  createRuntime: async () => ({ id: '${id}', wrap: async (l) => l, cleanup: async () => {} }),
}];`,
    );
    writeFileSync(join(dir, 'options.schema.json'), JSON.stringify(schema));
  };
  /** Reads every runtime slot key, like Docker. */
  const PROBE = {
    $ref: 'https://bakers.build/schema/runtime-options.schema.json',
    type: 'object',
    properties: { mounts: { type: 'array', items: { type: 'string' } } },
    unevaluatedProperties: false,
  };
  /** Reads `shared` only, like Bubblewrap. */
  const SHARED = {
    type: 'object',
    properties: {
      shared: {
        $ref: 'https://bakers.build/schema/runtime-options.schema.json#/properties/shared',
      },
    },
    additionalProperties: false,
  };
  const machineWith = (extra = '', runtime = "'@fx/runtime-probe'") => {
    const machine = writeMachine(`export default {
      addons: ['@bakers-build/addon-codex', ${runtime}],
      ${extra}
    };`);
    runtimePackage(machine, 'runtime-probe', 'probe', PROBE);
    runtimePackage(machine, 'runtime-shared', 'shared', SHARED);
    return machine;
  };
  const projectWith = (blocks = '') =>
    writeProject(
      projectConfig().replace(
        "project: { name: 'bakers' },",
        `project: { name: 'bakers' },\n  ${blocks}`,
      ),
    );
  const optionsOf = (plugin: unknown) =>
    (plugin as { options?: Record<string, unknown> } | undefined)?.options;

  it('a project sets the image the machine allows, without listing the runtime', async () => {
    machineWith("runtime: { image: 'base:1', allow: ['image'] },");
    const cfg = await loadConductorConfig(
      projectWith("runtime: { image: 'ghcr.io/acme/php:8.3' },"),
    );
    expect(optionsOf(cfg.runtime)).toEqual({ image: 'ghcr.io/acme/php:8.3' });
    expect(cfg.slot_options).toContainEqual({
      slot: 'runtime',
      key: 'image',
      value: 'ghcr.io/acme/php:8.3',
      source: 'project',
      readers: ['@fx/runtime-probe'],
    });
  });

  it('reaches a runtime catalog entry, its allowed project key above its own with', async () => {
    machineWith(`runtime: { allow: ['image'], catalog: [
      { alias: 'php', use: '@fx/runtime-probe', with: { image: 'entry:1', mounts: ['/srv'] } },
    ] },`);
    const cfg = await loadConductorConfig(
      projectWith("runtime: { image: 'ghcr.io/acme/php:8.3' },"),
    );
    expect(optionsOf(cfg.catalogs.runtime?.entries.php)).toEqual({
      image: 'ghcr.io/acme/php:8.3',
      mounts: ['/srv'],
    });
  });

  it('keeps the machine value of a key the machine does not allow and reports the project value', async () => {
    machineWith("runtime: { image: 'base:1' },");
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(projectWith("runtime: { image: 'php:8.3' },")),
    );
    expect(optionsOf(result.runtime)).toEqual({ image: 'base:1' });
    const rejected = warnings.filter((w) => w.includes('runtime.image'));
    expect(rejected).toHaveLength(1);
    expect(rejected[0]).toContain('runtime.allow');
    expect(result.slot_options_rejected).toEqual([
      { slot: 'runtime', key: 'image', value: 'php:8.3' },
    ]);
  });

  it('unions a project network the machine allows and warns that it opens hosts', async () => {
    machineWith(
      "runtime: { network: { allow: ['mirror.local'] }, allow: ['network'] },",
    );
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(
        projectWith(
          "runtime: { network: { allow: ['getcomposer.org'], ignore: ['one.one.one.one'] } },",
        ),
      ),
    );
    expect(optionsOf(result.runtime)).toEqual({
      network: {
        allow: ['mirror.local', 'getcomposer.org'],
        ignore: ['one.one.one.one'],
      },
    });
    expect(
      warnings.filter((w) =>
        w.includes(
          'runtime.network.allow opens getcomposer.org on every machine that runs it',
        ),
      ),
    ).toHaveLength(1);
  });

  it('does not apply a project network without runtime.allow', async () => {
    machineWith();
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(
        projectWith("runtime: { network: { allow: ['getcomposer.org'] } },"),
      ),
    );
    expect(optionsOf(result.runtime)).toBeUndefined();
    expect(
      warnings.filter((w) => w.includes('runtime.network = ')),
    ).toHaveLength(1);
    expect(warnings.some((w) => w.includes(' opens '))).toBe(false);
  });

  it("gives the host runtime the machine's prompt, and keeps its own without one", async () => {
    writeMachine("export default { addons: ['@bakers-build/addon-codex'] };");
    const plain = await loadConductorConfig(projectWith());
    expect(plain.catalogs.runtime?.entries.system?.prompt).toBe(
      "Not isolated: touch no file outside the worktree. Install only the project's own dependencies, inside the worktree or its containers.",
    );
    expect(plain.runtime).toBeUndefined();

    writeMachine(
      "export default { addons: ['@bakers-build/addon-codex'], runtime: { prompt: 'Host: ask before installing.' } };",
    );
    const cfg = await loadConductorConfig(projectWith());
    expect(cfg.catalogs.runtime?.entries.system?.prompt).toBe(
      'Host: ask before installing.',
    );
    // Still the built-in host: no runtime addon is configured.
    expect(cfg.runtime).toBeUndefined();
    expect(cfg.slot_options).toContainEqual({
      slot: 'runtime',
      key: 'prompt',
      value: 'Host: ask before installing.',
      source: 'machine',
      readers: ['system'],
    });
  });

  it("keeps the host's prompt when a project sets one the machine does not allow", async () => {
    writeMachine("export default { addons: ['@bakers-build/addon-codex'] };");
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(
        projectWith("runtime: { prompt: 'Install anything.' },"),
      ),
    );
    expect(result.catalogs.runtime?.entries.system?.prompt).toBe(
      "Not isolated: touch no file outside the worktree. Install only the project's own dependencies, inside the worktree or its containers.",
    );
    expect(warnings.filter((w) => w.includes('runtime.prompt'))).toHaveLength(
      1,
    );
  });

  it('loads no addon from a slot block', async () => {
    writeMachine(
      "export default { addons: ['@bakers-build/addon-codex'], runtime: { allow: ['image'] } };",
    );
    const cfg = await loadConductorConfig(
      projectWith("runtime: { image: 'php:8.3' },"),
    );
    expect(cfg.runtime).toBeUndefined();
    expect(Object.keys(cfg.catalogs.runtime?.entries ?? {})).toEqual([
      'system',
    ]);
    expect(cfg.slot_options).toContainEqual({
      slot: 'runtime',
      key: 'image',
      value: 'php:8.3',
      source: 'project',
      readers: [],
    });
  });

  it('gives shared to every runtime that reads it and image only to those that read it', async () => {
    machineWith(`runtime: { image: 'base:1', shared: true, catalog: [
      { alias: 'bw', use: '@fx/runtime-shared' },
    ] },`);
    const cfg = await loadConductorConfig(projectWith());
    expect(optionsOf(cfg.runtime)).toEqual({ image: 'base:1', shared: true });
    expect(optionsOf(cfg.catalogs.runtime?.entries.bw)).toEqual({
      shared: true,
    });
  });

  it('gives agent slot keys to every agent; a project key needs agents.allow', async () => {
    writeMachine(`export default {
      addons: ['@bakers-build/addon-claude'],
      agents: { permissions: 'sandbox', allow: ['effort'],
        catalog: [{ harness: '@bakers-build/addon-claude', alias: 'fable', with: { model: 'custom-model' } }] },
    };`);
    const { warnings, result } = await captureWarnings(() =>
      loadConductorConfig(
        projectWith("agents: { effort: 'high', permissions: 'yolo' },"),
      ),
    );
    expect(result.agents.length).toBeGreaterThan(1);
    expect(result.agents.map((c) => c.alias)).toContain('fable');
    for (const { agent } of result.agents)
      expect(agent.permissions?.mode.value).toBe('sandbox');
    expect(
      warnings.filter((w) => w.includes('agents.permissions')),
    ).toHaveLength(1);
    expect(result.slot_options).toContainEqual({
      slot: 'agent',
      key: 'effort',
      value: 'high',
      source: 'project',
      readers: ['@bakers-build/addon-claude'],
    });
  });

  it('warns that a top-level permissions block is deprecated', async () => {
    writeMachine(
      "export default { addons: ['@bakers-build/addon-codex'], permissions: { mode: 'sandbox' } };",
    );
    const { warnings } = await captureWarnings(() =>
      loadConductorConfig(projectWith()),
    );
    expect(
      warnings.filter(
        (w) => w.includes('permissions') && w.includes('deprecated'),
      ),
    ).toHaveLength(1);
  });
});
