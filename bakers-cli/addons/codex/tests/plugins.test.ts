import {
  chmodSync,
  existsSync,
  lstatSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  readlinkSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { pluginRemote } from '../../../conductor/tests/fixtures/plugin-remote.js';
import { CodexAgent } from '../src/index.js';

const probe = {
  url: 'https://probe.invalid/probe.git',
  ref: 'vA',
  plugins: ['probe-plugin'],
};

let root: string;
let user: string;
let calls: string;

function stubCodex(fail = '') {
  const bin = join(root, 'bin');
  const stub = fileURLToPath(
    new URL('./fixtures/codex-stub.mjs', import.meta.url),
  );
  mkdirSync(bin, { recursive: true });
  writeFileSync(
    join(bin, 'codex'),
    `#!/bin/sh\nexec "${process.execPath}" "${stub}" "$@"\n`,
  );
  chmodSync(join(bin, 'codex'), 0o755);
  vi.stubEnv('PATH', `${bin}:${process.env.PATH}`);
  vi.stubEnv('STUB_ROOT', root);
  vi.stubEnv('STUB_FAIL', fail);
}

/** The recorded calls that change something. */
const changes = () =>
  readFileSync(calls, 'utf8')
    .trim()
    .split('\n')
    .filter((line) => !/ plugin (marketplace )?list/.test(line));
const ID = 'probe-plugin@probe-market';
let remote: ReturnType<typeof pluginRemote>;

beforeEach(() => {
  root = mkdtempSync(join(tmpdir(), 'bakers-codex-plugins-'));
  user = join(root, 'user');
  mkdirSync(join(user, '.codex', 'sessions'), { recursive: true });
  writeFileSync(join(user, '.codex', 'auth.json'), '{"token":"t"}');
  calls = join(root, 'calls.log');
  vi.stubEnv('XDG_CACHE_HOME', join(root, 'cache'));
  vi.stubEnv('CODEX_HOME', '');
  stubCodex();
  remote = pluginRemote(root, 'vA', ['https://probe.invalid/probe']);
  remote.publish('1.0.0');
});
afterEach(() => vi.unstubAllEnvs());

const agentFor = (options = {}) => {
  const agent = new CodexAgent({ permissions: 'sandbox', ...options }, user);
  agent.useMarketplaces([probe]);
  return agent;
};

describe('CodexAgent.installPlugins', () => {
  it('installs with codex plugin commands under CODEX_HOME=<home>, once, and bypasses hook trust', async () => {
    const agent = agentFor();
    const home = join(root, 'home');
    const launch = await agent.installPlugins([probe], home);
    expect(launch).toEqual({
      env: { CODEX_HOME: home },
      args: ['--dangerously-bypass-hook-trust'],
      home: 'built',
      trust_bypass: ['hook trust'],
      versions: { [ID]: expect.stringMatching(/^1\.0\.0 \([0-9a-f]{8}\)$/) },
    });
    expect(changes()).toEqual([
      `CODEX_HOME=${home} HOME=${process.env.HOME} plugin marketplace add https://probe.invalid/probe.git --ref vA`,
      `CODEX_HOME=${home} HOME=${process.env.HOME} plugin add ${ID}`,
    ]);
    expect((await agent.installPlugins([probe], home)).home).toBe('reused');
    expect(changes()).toHaveLength(2);
  });

  describe('when the branch moved', () => {
    const home = () => join(root, 'home');
    const cache = () =>
      join(home(), 'plugins', 'cache', 'probe-market', 'probe-plugin');
    const start = () => agentFor().installPlugins([probe], home());

    it('upgrades the marketplace and keeps the older version folders', async () => {
      await start();
      remote.publish('1.1.0');
      expect((await start()).versions?.[ID]).toContain('1.1.0');
      expect(changes().slice(2)).toEqual([
        expect.stringMatching(/ plugin marketplace upgrade probe-market$/),
      ]);
      // A run still using 1.0.0 reads its files again.
      expect(readdirSync(cache()).sort()).toEqual(['1.0.0', '1.1.0']);
      expect(readFileSync(join(cache(), '1.0.0', 'body'), 'utf8')).toBe(
        '1.0.0',
      );
    });

    it('takes the files of a commit without a new version', async () => {
      await start();
      remote.publish('1.0.0', 'changed');
      await start();
      expect(readFileSync(join(cache(), '1.0.0', 'body'), 'utf8')).toBe(
        'changed',
      );
    });

    it('puts no higher version back, which Codex would load instead', async () => {
      remote.publish('1.10.0');
      await start();
      remote.publish('1.9.0');
      expect((await start()).versions?.[ID]).toContain('1.9.0');
      expect(readdirSync(cache())).toEqual(['1.9.0']);
    });

    it('puts back the copies an interrupted upgrade left', async () => {
      await start();
      const kept = join(home(), '.bakers-keep', 'probe-market');
      mkdirSync(join(kept, 'probe-plugin', '0.9.0'), { recursive: true });
      remote.publish('1.1.0');
      await start();
      expect(readdirSync(cache()).sort()).toEqual(['0.9.0', '1.0.0', '1.1.0']);
      expect(existsSync(kept)).toBe(false);
    });

    it('keeps the installed version and warns when the upgrade fails', async () => {
      await start();
      remote.publish('1.1.0');
      stubCodex('marketplace upgrade');
      const launch = await start();
      expect(launch.versions?.[ID]).toContain('1.0.0');
      expect(launch.warnings).toEqual([
        expect.stringContaining('marketplace upgrade'),
      ]);
    });
  });

  it('refuses the source at two refs, naming both', async () => {
    remote.git('branch', 'next');
    const other = { ...probe, ref: 'next', plugins: ['other'] };
    await expect(
      agentFor().installPlugins([probe, other], join(root, 'home')),
    ).rejects.toThrow(/probe\.invalid.*vA.*next/);
    expect(existsSync(join(root, 'home'))).toBe(false);
  });

  it('links only auth.json and leaves the user home untouched', async () => {
    const agent = agentFor();
    const home = join(root, 'home');
    await agent.installPlugins([probe], home);
    const links = readdirSync(home).filter((name) =>
      lstatSync(join(home, name)).isSymbolicLink(),
    );
    expect(links).toEqual(['auth.json']);
    expect(readlinkSync(join(home, 'auth.json'))).toBe(
      join(user, '.codex', 'auth.json'),
    );
    expect(readdirSync(join(user, '.codex')).sort()).toEqual([
      'auth.json',
      'sessions',
    ]);
  });

  it('fails, naming the missing auth.json', async () => {
    rmSync(join(user, '.codex', 'auth.json'));
    await expect(
      agentFor().installPlugins([probe], join(root, 'home')),
    ).rejects.toThrow(/auth\.json/);
    expect(existsSync(join(root, 'home'))).toBe(false);
  });

  it('fails, naming the plugin and the harness output, when an install fails', async () => {
    stubCodex('plugin add');
    await expect(
      agentFor().installPlugins([probe], join(root, 'home')),
    ).rejects.toThrow(/probe-plugin.*plugin probe-plugin not found/);
  });
});

describe('CodexAgent with plugins on', () => {
  it('trusts the worktree and passes the plugin args once', () => {
    const cmd = agentFor({ permissions: 'system' }).launchCommand(
      'go',
      undefined,
      '/srv/ws/BB-1',
      undefined,
      {},
      ['--dangerously-bypass-hook-trust'],
    );
    expect(cmd).toContain(`-c 'projects."/srv/ws/BB-1".trust_level="trusted"'`);
    expect(cmd.match(/--dangerously-bypass-hook-trust/g)).toHaveLength(1);
    const yolo = agentFor({ permissions: 'yolo' }).launchCommand(
      'go',
      undefined,
      '/srv/ws/BB-1',
      undefined,
      {},
      ['--dangerously-bypass-hook-trust'],
    );
    expect(yolo.match(/--dangerously-bypass-hook-trust/g)).toHaveLength(1);
  });

  it('reads transcripts from <agent home>/sessions', async () => {
    const agent = agentFor();
    const dir = join(agent.configDir, 'sessions', '2026', '11', '10');
    mkdirSync(dir, { recursive: true });
    const log = `${JSON.stringify({ type: 'session_meta', payload: { cwd: '/srv/ws/BB-1' } })}\n`;
    writeFileSync(join(dir, 'rollout.jsonl'), log);
    expect(await agent.getRunLog('/srv/ws/BB-1')).toBe(log);
  });

  it('reads transcripts from $CODEX_HOME/sessions with plugins off', async () => {
    const own = join(root, 'own-codex');
    vi.stubEnv('CODEX_HOME', own);
    const agent = new CodexAgent({ plugins: false }, user);
    agent.useMarketplaces([probe]);
    expect(agent.pluginsDisabled).toBe(true);
    expect(agent.configDir).toBe(own);
  });
});
