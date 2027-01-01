import { execFileSync } from 'node:child_process';
import {
  chmodSync,
  existsSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  readlinkSync,
  renameSync,
  rmSync,
  statSync,
  utimesSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { type DispatchBlocked, isDispatchBlocked } from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { pluginRemote } from '../../../conductor/tests/fixtures/plugin-remote.js';
import {
  ClaudeAgent,
  claudeAgent,
  encodeClaudeProjectDir,
} from '../src/index.js';

const probe = {
  url: 'https://probe.invalid/probe.git',
  ref: 'vA',
  plugins: ['probe-plugin'],
};

const login = (expiresAt: number) =>
  JSON.stringify({
    claudeAiOauth: { accessToken: `a${expiresAt}`, expiresAt },
  });

let root: string;
let user: string;
let calls: string;

function stubClaude(fail = '') {
  const bin = join(root, 'bin');
  const stub = fileURLToPath(
    new URL('./fixtures/claude-stub.mjs', import.meta.url),
  );
  mkdirSync(bin, { recursive: true });
  writeFileSync(
    join(bin, 'claude'),
    `#!/bin/sh\nexec "${process.execPath}" "${stub}" "$@"\n`,
  );
  chmodSync(join(bin, 'claude'), 0o755);
  vi.stubEnv('PATH', `${bin}:${process.env.PATH}`);
  vi.stubEnv('STUB_ROOT', root);
  vi.stubEnv('STUB_FAIL', fail);
}

/** The recorded calls that change something, without the config dir. */
const changes = () =>
  readFileSync(calls, 'utf8')
    .trim()
    .split('\n')
    .map((line) => line.replace(/^.* HOME=\S* /, ''))
    .filter((line) => !/^plugin (marketplace )?list/.test(line));
const ID = 'probe-plugin@probe-market';
let remote: ReturnType<typeof pluginRemote>;

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bakers-claude-plugins-'));
  user = join(root, 'user');
  mkdirSync(join(user, '.claude'), { recursive: true });
  writeFileSync(join(user, '.claude', '.credentials.json'), '{"token":"t"}');
  calls = join(root, 'calls.log');
  vi.stubEnv('XDG_CACHE_HOME', join(root, 'cache'));
  vi.stubEnv('CLAUDE_CODE_OAUTH_TOKEN', '');
  vi.stubEnv('ANTHROPIC_API_KEY', '');
  stubClaude();
  remote = pluginRemote(root, 'vA', [
    'https://probe.invalid/probe',
    'https://github.com/o/r',
  ]);
  remote.publish('1.0.0');
});
afterEach(() => vi.unstubAllEnvs());

const agentFor = async (options = {}) => {
  const agent = new ClaudeAgent(
    { permissions: 'yolo', home: 'individual', ...options },
    user,
  );
  agent.useMarketplaces([probe]);
  return agent;
};

describe('ClaudeAgent.installPlugins', () => {
  it('installs with claude plugin commands under CLAUDE_CONFIG_DIR=<home>, once', async () => {
    const agent = await agentFor();
    const home = join(root, 'home');
    const launch = await agent.installPlugins([probe], home);
    const version = `1.0.0 (${remote.git('rev-parse', '--short=8', 'HEAD')})`;
    expect(launch).toEqual({
      env: { CLAUDE_CONFIG_DIR: home },
      args: [],
      home: 'built',
      versions: { [ID]: version },
    });
    for (const line of readFileSync(calls, 'utf8').trim().split('\n'))
      expect(line).toContain(
        `CLAUDE_CONFIG_DIR=${home} HOME=${process.env.HOME} plugin `,
      );
    const install = [
      'plugin marketplace add https://probe.invalid/probe.git#vA --json',
      `plugin install ${ID} --json`,
    ];
    expect(changes()).toEqual(install);
    expect(await agent.installPlugins([probe], home)).toMatchObject({
      home: 'reused',
      versions: { [ID]: version },
    });
    expect(changes()).toEqual(install);
  });

  it('updates an existing home when the branch has a new version, keeping the old files', async () => {
    const agent = await agentFor();
    const home = join(root, 'home');
    await agent.installPlugins([probe], home);
    remote.publish('1.1.0');
    const launch = await agent.installPlugins([probe], home);
    expect(launch.versions?.[ID]).toMatch(/^1\.1\.0 \([0-9a-f]{8}\)$/);
    expect(launch.warnings).toBeUndefined();
    expect(changes().slice(2)).toEqual([
      'plugin marketplace update probe-market --json',
      `plugin update ${ID} -s user --json`,
    ]);
    // A run still using 1.0.0 keeps its files.
    expect(readdirSync(join(home, 'plugins', 'cache', ID))).toEqual([
      '1.0.0',
      '1.1.0',
    ]);
  });

  it('refreshes the files when the branch moved without a new version', async () => {
    const agent = await agentFor();
    const home = join(root, 'home');
    await agent.installPlugins([probe], home);
    remote.publish('1.0.0', 'changed');
    await agent.installPlugins([probe], home);
    expect(
      readFileSync(join(home, 'plugins', 'cache', ID, '1.0.0', 'body'), 'utf8'),
    ).toBe('changed');
    const { plugins } = JSON.parse(
      readFileSync(join(home, 'plugins', 'installed_plugins.json'), 'utf8'),
    );
    expect(plugins[ID]).toMatchObject([{ scope: 'user' }]);
    expect(plugins[ID]).toHaveLength(1);
  });

  it('starts with the installed version and warns when the source is unreachable', async () => {
    const agent = await agentFor();
    const home = join(root, 'home');
    await agent.installPlugins([probe], home);
    remote.cut();
    const launch = await agent.installPlugins([probe], home);
    expect(launch.versions?.[ID]).toContain('1.0.0');
    expect(launch.warnings).toEqual([
      expect.stringContaining('https://probe.invalid/probe.git'),
    ]);
  });

  it('refuses the source at two refs, naming both', async () => {
    remote.git('branch', 'next');
    const other = { ...probe, ref: 'next', plugins: ['other'] };
    await expect(
      (await agentFor()).installPlugins([probe, other], join(root, 'home')),
    ).rejects.toThrow(/probe\.invalid.*vA.*next/);
    expect(existsSync(join(root, 'home'))).toBe(false);
  });

  it.each([
    [['gone', 'probe-plugin']],
    [['probe-plugin', 'gone']],
  ])('updates the other plugins when one of %j fails', async (plugins) => {
    const agent = await agentFor();
    const home = join(root, 'home');
    const declared = { ...probe, plugins };
    const at = () => remote.git('rev-parse', '--short=8', 'HEAD');
    await agent.installPlugins([declared], home);
    const old = at();
    remote.publish('1.1.0');
    stubClaude('plugin update gone@');
    const before = changes().length;
    for (const _ of [1, 2]) {
      const launch = await agent.installPlugins([declared], home);
      expect(launch.versions).toEqual({
        [ID]: `1.1.0 (${at()})`,
        'gone@probe-market': `1.0.0 (${old})`,
      });
      expect(launch.warnings).toEqual([expect.stringContaining('gone')]);
    }
    // The second start leaves the current plugin alone.
    expect(
      changes()
        .slice(before)
        .filter((line) => line.startsWith(`plugin update ${ID}`)),
    ).toHaveLength(1);
  });

  it('links only the credential file and seeds a completed onboarding', async () => {
    const agent = await agentFor();
    const home = join(root, 'home');
    await agent.installPlugins([probe], home);
    const links = readdirSync(home).filter((name) =>
      lstatSync(join(home, name)).isSymbolicLink(),
    );
    expect(links).toEqual(['.credentials.json']);
    expect(readlinkSync(join(home, '.credentials.json'))).toBe(
      join(user, '.claude', '.credentials.json'),
    );
    expect(
      JSON.parse(readFileSync(join(home, '.claude.json'), 'utf8')),
    ).toMatchObject({ hasCompletedOnboarding: true });
    // The user's own agent home is untouched.
    expect(readdirSync(join(user, '.claude'))).toEqual(['.credentials.json']);
    expect(existsSync(join(user, '.claude.json'))).toBe(false);
  });

  it('keeps a token refreshed inside the home as the host login and relinks on the next use', async () => {
    const agent = await agentFor();
    const home = join(root, 'home');
    const host = join(user, '.claude', '.credentials.json');
    await agent.installPlugins([probe], home);
    // Claude Code refreshes by writing a temp file and renaming it over the path.
    writeFileSync(join(home, 'tmp'), login(3000));
    renameSync(join(home, 'tmp'), join(home, '.credentials.json'));
    expect((await agent.installPlugins([probe], home)).home).toBe('reused');
    expect(readlinkSync(join(home, '.credentials.json'))).toBe(host);
    expect(readFileSync(host, 'utf8')).toBe(login(3000));
  });

  it('a home drifted before the host login was renewed uses the renewed login on its next use', async () => {
    const agent = await agentFor();
    const home = join(root, 'home');
    const host = join(user, '.claude', '.credentials.json');
    await agent.installPlugins([probe], home);
    rmSync(join(home, '.credentials.json'));
    writeFileSync(join(home, '.credentials.json'), login(2000));
    writeFileSync(host, login(3000));
    await agent.installPlugins([probe], home);
    expect(readlinkSync(join(home, '.credentials.json'))).toBe(host);
    expect(readFileSync(host, 'utf8')).toBe(login(3000));
  });

  it('fails, naming the credential file and both token variables, without any login', async () => {
    const agent = await agentFor();
    rmSync(join(user, '.claude', '.credentials.json'));
    await expect(
      agent.installPlugins([probe], join(root, 'home')),
    ).rejects.toThrow(
      /\.credentials\.json.*CLAUDE_CODE_OAUTH_TOKEN.*ANTHROPIC_API_KEY/,
    );
    expect(existsSync(join(root, 'home'))).toBe(false);
  });

  it('blocks the dispatch without any login until a login file appears', async () => {
    const agent = await agentFor();
    const credentials = join(user, '.claude', '.credentials.json');
    rmSync(credentials);
    const refusal = await agent
      .installPlugins([probe], join(root, 'home'))
      .catch((err: unknown) => err);
    expect(isDispatchBlocked(refusal)).toBe(true);
    const { recheck } = refusal as DispatchBlocked;
    expect(await recheck()).toBe(false);

    writeFileSync(credentials, login(1000));
    expect(await recheck()).toBe(true);
  });

  it('ignores a shell token without handed secrets and names the env files generically', async () => {
    const agent = await agentFor();
    rmSync(join(user, '.claude', '.credentials.json'));
    const saved = process.env.CLAUDE_CODE_OAUTH_TOKEN;
    process.env.CLAUDE_CODE_OAUTH_TOKEN = 'shell-token';
    try {
      await expect(
        agent.installPlugins([probe], join(root, 'home')),
      ).rejects.toThrow(/set in the shell or a bakers env file$/);
    } finally {
      if (saved === undefined) delete process.env.CLAUDE_CODE_OAUTH_TOKEN;
      else process.env.CLAUDE_CODE_OAUTH_TOKEN = saved;
    }
  });

  it('logs in with an OAuth token from the secrets and makes no credential file', async () => {
    const agent = await agentFor();
    rmSync(join(user, '.claude', '.credentials.json'));
    const home = join(root, 'home');
    const launch = await agent.installPlugins([probe], home, {
      CLAUDE_CODE_OAUTH_TOKEN: 'oauth-token',
    });
    expect(launch.home).toBe('built');
    expect(existsSync(join(home, '.credentials.json'))).toBe(false);
    expect(existsSync(join(user, '.claude', '.credentials.json'))).toBe(false);
  });

  it('approves an API key from the secrets in the home, so the run does not ask', async () => {
    const agent = await agentFor();
    rmSync(join(user, '.claude', '.credentials.json'));
    const home = join(root, 'home');
    const key = 'sk-ant-0123456789-abcdefghijklmnopqrst';
    await agent.installPlugins([probe], home, { ANTHROPIC_API_KEY: key });
    expect(
      JSON.parse(readFileSync(join(home, '.claude.json'), 'utf8')),
    ).toMatchObject({
      hasCompletedOnboarding: true,
      customApiKeyResponses: { approved: [key.slice(-20)] },
    });
    expect(existsSync(join(home, '.credentials.json'))).toBe(false);
  });

  it('leaves the home state file alone when onboarding and the API key are already recorded', async () => {
    const agent = await agentFor();
    const home = join(root, 'home');
    const key = 'sk-ant-0123456789-abcdefghijklmnopqrst';
    await agent.installPlugins([probe], home, { ANTHROPIC_API_KEY: key });
    const state = join(home, '.claude.json');
    const past = new Date('2020-01-01T00:00:00Z');
    utimesSync(state, past, past);
    await agent.installPlugins([probe], home, { ANTHROPIC_API_KEY: key });
    expect(statSync(state).mtime).toEqual(past);
    expect(existsSync(`${home}.lock`)).toBe(false);
  });

  it('fails, naming the plugin and the harness output, when an install fails', async () => {
    stubClaude('plugin install');
    const agent = await agentFor();
    await expect(
      agent.installPlugins([probe], join(root, 'home')),
    ).rejects.toThrow(/probe-plugin.*not found in marketplace/);
  });
});

describe('ClaudeAgent with plugins on', () => {
  it('launches without the sync-install variable', async () => {
    const agent = await agentFor();
    expect(agent.launchCommand('go')).toBe(
      "claude 'go' --dangerously-skip-permissions",
    );
  });

  it('reads the agent home settings, where the plugins are enabled, in sandbox mode', async () => {
    const agent = new ClaudeAgent({ permissions: 'sandbox' }, user);
    agent.useMarketplaces([probe]);
    expect(agent.launchCommand('go', undefined, root)).toContain(
      "--setting-sources 'user,project,local'",
    );
    expect(
      new ClaudeAgent({ permissions: 'sandbox' }, user).launchCommand(
        'go',
        undefined,
        root,
      ),
    ).toContain("--setting-sources 'project,local'");
  });

  it('lets a sandbox run read its agent home plugins and nothing more', () => {
    const permissions = (agent: ClaudeAgent) =>
      JSON.parse(
        agent
          .launchCommand('go', undefined, root)
          .match(/--settings '([^']*)'/)![1]!,
      ).permissions;
    const base = ['Bash', 'Edit(./**)', 'AskUserQuestion', 'mcp__bakers'];
    const deny = [
      'Read(~/.ssh)',
      'Read(~/.ssh/**)',
      'Read(~/.bakers)',
      'Read(~/.bakers/**)',
    ];
    const on = new ClaudeAgent({ permissions: 'sandbox' }, user);
    on.useMarketplaces([probe]);
    // `//` is Claude's absolute form; the home's `.credentials.json` stays outside the rule.
    expect(on.configDir.startsWith(join(root, 'cache', 'bakers'))).toBe(true);
    expect(permissions(on)).toEqual({
      allow: [...base, `Read(/${on.configDir}/plugins/**)`],
      deny,
    });
    expect(
      permissions(new ClaudeAgent({ permissions: 'sandbox' }, user)),
    ).toEqual({ allow: base, deny });
  });

  it('reads transcripts from the agent home it installed into', async () => {
    const agent = await agentFor();
    expect(agent.configDir).toMatch(
      new RegExp(
        `^${join(root, 'cache', 'bakers', 'agent-homes', 'claude')}/[0-9a-f]{16}$`,
      ),
    );
    const dir = join(
      agent.configDir,
      'projects',
      encodeClaudeProjectDir('/srv/ws/BB-1'),
    );
    mkdirSync(dir, { recursive: true });
    writeFileSync(join(dir, 'r-1.jsonl'), '{"x":1}\n');
    expect(await agent.sessionExists('/srv/ws/BB-1', 'r-1')).toBe(true);
    expect(await agent.getRunLog('/srv/ws/BB-1', { sessionId: 'r-1' })).toBe(
      '{"x":1}\n',
    );
  });

  it('plugins: false keeps the user home and reports plugins disabled', async () => {
    const agent = await agentFor({ plugins: false });
    expect(agent.pluginsDisabled).toBe(true);
    expect(agent.configDir).toBe(join(user, '.claude'));
    expect(agent.launchCommand('go')).toMatch(
      /^CLAUDE_CODE_SYNC_PLUGIN_INSTALL=1 /,
    );
  });
});

const inAgentHome = (agent: ClaudeAgent) =>
  expect(agent.configDir.startsWith(join(root, 'cache', 'bakers'))).toBe(true);

describe('ClaudeAgent home selection', () => {
  it.each([
    'system',
    'yolo',
  ] as const)('%s mode runs in the host ~/.claude even when marketplaces are declared', (permissions) => {
    const agent = new ClaudeAgent({ permissions }, user);
    agent.useMarketplaces([probe]);
    expect(agent.configDir).toBe(join(user, '.claude'));
    // The conductor's own CLAUDE_CONFIG_DIR never reaches the run; project-declared
    // plugins still install before the first turn.
    expect(agent.launchCommand('go')).toMatch(
      /^env -u CLAUDE_CONFIG_DIR CLAUDE_CODE_SYNC_PLUGIN_INSTALL=1 /,
    );
  });

  it("home: 'individual' opts into the per-marketplace agent home in system mode", () => {
    const agent = new ClaudeAgent(
      { permissions: 'system', home: 'individual' },
      user,
    );
    agent.useMarketplaces([probe]);
    inAgentHome(agent);
  });

  it('an unknown home value fails, naming the option and its values', () => {
    expect(
      () =>
        new ClaudeAgent({ permissions: 'system', home: 'x' as never }, user),
    ).toThrow(/home.*'host'.*'individual'/);
  });

  it.each([
    ['sandbox', false],
    ['custom', false],
    ['system', true],
  ] as const)('%s mode (isolating runtime: %s) keeps the agent home', async (permissions, isolates) => {
    const plugin = claudeAgent({
      permissions,
      ...(permissions === 'custom' ? { config: {} } : {}),
    });
    const agent = (await plugin.createAgent({
      marketplaces: [probe],
      runtime: { isolates },
    } as never)) as ClaudeAgent;
    inAgentHome(agent);
    expect(agent.launchCommand('go')).not.toContain('env -u');
  });

  it("an explicit home: 'host' where only the agent home works fails, naming the option", () => {
    const agent = new ClaudeAgent(
      { permissions: 'sandbox', home: 'host' },
      user,
    );
    expect(() => agent.useMarketplaces([probe])).toThrow(/home: 'host'/);
    const isolated = new ClaudeAgent(
      { permissions: 'yolo', home: 'host' },
      user,
    );
    expect(() => isolated.useMarketplaces([probe], true)).toThrow(
      /home: 'host'/,
    );
  });
});

describe('ClaudeAgent.installPlugins in the host ~/.claude', () => {
  const start = (declared = probe, workspace?: string) => {
    const agent = new ClaudeAgent({ permissions: 'system' }, user);
    agent.useMarketplaces([declared]);
    return agent.installPlugins([declared], join(root, 'home'), {}, workspace);
  };
  const state = () => join(user, '.claude', 'plugins');
  const market = (over = {}) => ({
    name: 'probe-market',
    source: 'git',
    url: 'https://probe.invalid/probe.git',
    ref: 'vA',
    ...over,
  });
  /** A `~/.claude` with the marketplace and these entries, all at 1.0.0. */
  const listed = (
    marketplace: object,
    entries: { scope: string; projectPath?: string; enabled?: boolean }[],
  ) => {
    mkdirSync(join(state(), 'market'), { recursive: true });
    writeFileSync(join(state(), 'market', 'version'), '1.0.0');
    writeFileSync(join(state(), 'markets.json'), JSON.stringify([marketplace]));
    writeFileSync(
      join(state(), 'installed_plugins.json'),
      JSON.stringify({
        version: 2,
        plugins: { [ID]: entries.map((e) => ({ version: '1.0.0', ...e })) },
      }),
    );
  };
  const entries = () =>
    JSON.parse(
      readFileSync(join(state(), 'installed_plugins.json'), 'utf8'),
    ).plugins[ID].map((e: { projectPath?: string; version: string }) => [
      e.projectPath ?? 'user',
      e.version,
    ]);

  it('adds the missing marketplace and plugin with Claude commands, without a credential file', async () => {
    vi.stubEnv('CLAUDE_CONFIG_DIR', join(root, 'elsewhere'));
    rmSync(join(user, '.claude', '.credentials.json'));
    expect(await start()).toEqual({
      env: {},
      args: [],
      home: 'host',
      versions: { [ID]: expect.stringMatching(/^1\.0\.0 \([0-9a-f]{8}\)$/) },
    });
    for (const line of readFileSync(calls, 'utf8').trim().split('\n'))
      expect(line).toContain(`CLAUDE_CONFIG_DIR= HOME=${user} plugin `);
    expect(changes()).toEqual([
      'plugin marketplace add https://probe.invalid/probe.git#vA --json',
      `plugin install ${ID} --json`,
    ]);
    expect(existsSync(join(root, 'home'))).toBe(false);
  });

  it('changes nothing that is installed at the recorded commit of the pinned ref and enabled', async () => {
    listed(market({ url: 'https://probe.invalid/probe/' }), [
      { scope: 'project', projectPath: '/elsewhere', enabled: false },
      { scope: 'user' },
    ]);
    await start();
    const before = changes().length;
    const launch = await start();
    expect(launch.versions?.[ID]).toMatch(/^1\.0\.0 \([0-9a-f]{8}\)$/);
    expect(launch.warnings).toBeUndefined();
    expect(changes()).toHaveLength(before);
  });

  it('brings the user entry and every entry of the run project to the new version', async () => {
    const checkout = join(root, 'checkout');
    const linked = join(root, 'linked');
    const git = (...args: string[]) =>
      execFileSync('git', [
        ...['-C', checkout, '-c', 'user.name=t', '-c', 'user.email=t@invalid'],
        ...args,
      ]);
    mkdirSync(checkout);
    git('init', '-q');
    git('commit', '-q', '--allow-empty', '-m', 'x');
    git('worktree', 'add', '-q', linked);
    const removed = join(checkout, '.worktrees', 'removed');
    listed(market(), [
      // Claude loads the first entry of the repository, also a removed worktree's.
      { scope: 'project', projectPath: removed },
      { scope: 'user' },
      { scope: 'project', projectPath: checkout },
      { scope: 'local', projectPath: linked },
      { scope: 'project', projectPath: '/elsewhere' },
    ]);
    remote.publish('1.1.0');
    const launch = await start(probe, linked);
    expect(launch.versions?.[ID]).toMatch(/^1\.1\.0 \([0-9a-f]{8}\)$/);
    expect(entries()).toEqual([
      [removed, '1.1.0'],
      ['user', '1.1.0'],
      [checkout, '1.1.0'],
      [linked, '1.1.0'],
      ['/elsewhere', '1.0.0'],
    ]);
  });

  it('updates the entry of a second project although the first one recorded the commit', async () => {
    const second = join(root, 'second');
    mkdirSync(second);
    listed(market(), [
      { scope: 'user' },
      { scope: 'project', projectPath: second },
    ]);
    remote.publish('1.1.0');
    await start(probe, user);
    expect(entries()[1]).toEqual([second, '1.0.0']);
    await start(probe, second);
    expect(entries()).toEqual([
      ['user', '1.1.0'],
      [second, '1.1.0'],
    ]);
  });

  it.each([
    ['a new version', '1.1.0'],
    ['the same version', '1.0.0'],
  ])('updates the plugin of a second project after the first one updated its own to %s', async (_, version) => {
    const other = { ...probe, plugins: ['other-plugin'] };
    const id = 'other-plugin@probe-market';
    await start();
    await start(other);
    const commit = remote.publish(version, 'changed');
    await start();
    const launch = await start(other);
    expect(launch.versions).toEqual({
      [id]: `${version} (${commit.slice(0, 8)})`,
    });
    expect(
      readFileSync(join(state(), 'cache', id, version, 'body'), 'utf8'),
    ).toBe('changed');
    const before = changes().length;
    await start(other);
    await start();
    expect(changes()).toHaveLength(before);
  });

  it('warns, leaving them unchanged, about a marketplace at another ref and a disabled plugin', async () => {
    listed(market({ ref: 'vB' }), [{ scope: 'user', enabled: false }]);
    remote.publish('1.1.0');
    const launch = await start();
    expect(launch.warnings).toEqual([
      'marketplace probe-market (https://probe.invalid/probe.git): installed ref vB, pinned vA; left unchanged (plugins: probe-plugin)',
      `plugin ${ID} is installed but disabled; left disabled`,
    ]);
    expect(launch.versions).toEqual({ [ID]: '1.0.0' });
    expect(changes()).toEqual([]);
  });

  it('leaves a disabled plugin of a marketplace at the pinned ref unchanged', async () => {
    listed(market(), [{ scope: 'user', enabled: false }]);
    remote.publish('1.1.0');
    const launch = await start();
    expect(launch.warnings).toEqual([
      `plugin ${ID} is installed but disabled; left disabled`,
    ]);
    expect(launch.versions).toEqual({ [ID]: '1.0.0' });
    expect(changes()).toEqual([]);
  });

  it.each([
    [
      'a github repo',
      { source: 'github', url: undefined, repo: 'o/r' },
      'https://github.com/o/r.git',
    ],
    [
      'an ssh url',
      { source: 'git', url: 'git@github.com:o/r.git' },
      'https://github.com/o/r',
    ],
  ])('matches a marketplace listed as %s to the declared https url', async (_, source, url) => {
    listed(market(source), [{ scope: 'user' }]);
    const launch = await start({ ...probe, url });
    expect(launch.warnings).toBeUndefined();
    expect(launch.versions).toHaveProperty([ID]);
    expect(changes().join()).not.toContain('marketplace add');
  });

  it('installs a missing plugin from a marketplace already added without a ref', async () => {
    listed(market({ ref: undefined }), []);
    const launch = await start();
    expect(launch.warnings?.[0]).toContain('installed ref default, pinned vA');
    expect(launch.versions).toEqual({ [ID]: '1.0.0' });
    expect(changes()).toEqual([`plugin install ${ID} --json`]);
  });
});

describe('plugins: false', () => {
  it.each([
    'system',
    'yolo',
    'sandbox',
    'custom',
  ] as const)('skips every plugin install in %s mode', async (permissions) => {
    const agent = await claudeAgent({
      permissions,
      ...(permissions === 'custom' ? { config: {} } : {}),
      plugins: false,
    }).createAgent({ marketplaces: [probe] } as never);
    expect(agent.pluginsDisabled).toBe(true);
    expect((agent as ClaudeAgent).configDir).toBe(
      join(process.env.HOME ?? '', '.claude'),
    );
  });
});
