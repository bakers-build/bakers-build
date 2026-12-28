import { execFileSync } from 'node:child_process';
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  sandboxFor,
  sandboxPrefix,
  type VmDeps,
  type VmOptions,
} from '@bakers-build/addon-runtime-vm';
import type {
  BbRuntime,
  RuntimeLaunch,
} from '@bakers-build/conductor/contract';
import { createRunClone, DispatchBlocked } from '@bakers-build/core';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/** The host a backend under test runs on: a stand-in for its client, and what it knows. */
export interface VmHost {
  runtime(options: VmOptions, deps: VmDeps): BbRuntime;
  exec: VmDeps['exec'];
  /** Existing sandboxes; true while running. */
  vms: Map<string, boolean>;
  /** Host command lines `ps` prints. */
  processes: string[];
  /** The client whose `exec` marks a sandbox as busy. */
  cli: string;
  /** Makes removing a sandbox fail while true. */
  failRemove: boolean;
  /** It replaces an unused sandbox that no longer fits, instead of holding the run. */
  replaces?: boolean;
  /** Options it refuses at start. */
  unsupported: (keyof VmOptions)[];
}

const VALUE = 'contract-secret-value';
const OAUTH = 'contract-oauth-value';
const TOKEN = 'contract-run-token';
/** What a thread's copy is called in place of a ticket; its branch exists in the copy only. */
const THREAD = 'thread-1a2b3c4d';

/** What holds for every backend of the base addon; each one runs it in its own tests. */
export function vmContract(id: string, makeHost: () => VmHost) {
  describe(`the VM runtime contract on ${id}`, () => {
    let root: string;
    let parent: string;
    let host: VmHost;
    /** Every host command with its arguments, as a process listing would show it. */
    let argv: string[];
    let warnings: string[];
    const cache = () => join(root, `runtime-${id}`);

    beforeEach(() => {
      root = mkdtempSync(join(tmpdir(), 'bb-vm-contract-'));
      // Run clones keep their Git directories in the user's cache.
      vi.stubEnv('XDG_CACHE_HOME', join(root, 'xdg'));
      parent = join(root, 'parent');
      mkdirSync(parent);
      mkdirSync(join(root, 'cli'));
      const git = (...args: string[]) =>
        execFileSync(
          'git',
          ['-c', 'user.name=t', '-c', 'user.email=t@t', ...args],
          {
            cwd: parent,
            stdio: 'pipe',
          },
        );
      git('init', '-q', '-b', 'main');
      writeFileSync(join(parent, 'file'), 'base');
      git('add', '.');
      git('commit', '-qm', 'base');
      git('branch', 'bb-7');
      git('branch', 'bb-70');
      git('branch', 'bb-700');
      host = makeHost();
      argv = [];
      warnings = [];
    });
    afterEach(() => {
      vi.unstubAllEnvs();
      rmSync(root, { recursive: true, force: true });
    });

    const runtime = (options: VmOptions = {}) =>
      host.runtime(options, {
        exec: (file, args, opts) => {
          argv.push([file, ...args].join(' '));
          return file === 'ps'
            ? Promise.resolve({ stdout: host.processes.join('\n') })
            : host.exec(file, args, opts);
        },
        logger: {
          debug() {},
          info() {},
          warn: (_, message) => warnings.push(String(message)),
          error() {},
        },
        cachePath: cache(),
        cliRoot: join(root, 'cli'),
      });
    const worktree = (key: string) => join(parent, '.bakers-worktrees', key);
    const ticket = (key: string) => ({
      uuid: `t-${key}`,
      identifier: key.toUpperCase(),
      worktreePath: worktree(key),
    });
    const nameOf = (key: string) => `${sandboxPrefix(cache())}${key}`;
    const agent = {
      installCommand: 'npm i -g claude',
      secrets: { CLAUDE_CODE_OAUTH_TOKEN: OAUTH },
      modelApi: {
        target: 'https://api.anthropic.com',
        baseUrlEnv: 'ANTHROPIC_BASE_URL',
        keyEnv: 'ANTHROPIC_API_KEY',
        auth: { CLAUDE_CODE_OAUTH_TOKEN: { set: {} } },
        credentialHint: 'set CLAUDE_CODE_OAUTH_TOKEN',
      },
    };
    const start = async (
      rt: BbRuntime,
      uuid: string,
      key = 'bb-7',
      more: Partial<RuntimeLaunch> = {},
    ) => {
      createRunClone({
        parent,
        workspace: worktree(key),
        branch: key,
        ...(key === THREAD ? { commit: 'HEAD' } : { shared: false }),
      });
      const run = { uuid, id: 1, ticket: ticket(key) };
      const prepared = await rt.prepareRun?.(run, agent);
      const url = rt.toolsUrl?.('http://127.0.0.1:4711/') as string;
      const wrapped = await rt.wrap({
        command: 'claude --go',
        env: {
          BAKERS_CONDUCTOR_URL: url,
          BAKERS_CONDUCTOR_TOKEN: TOKEN,
          ...prepared?.env,
        },
        workspacePath: worktree(key),
        run,
        harness: 'claude',
        homePath: prepared?.homePath as string,
        ...agent,
        ...more,
      });
      return { run, wrapped, homePath: prepared?.homePath as string };
    };
    const files = (dir: string): string[] =>
      existsSync(dir)
        ? readdirSync(dir, { recursive: true, encoding: 'utf8' })
            .map((f) => join(dir, f))
            .filter((f) => statSync(f).isFile())
        : [];

    it('keeps one sandbox per ticket for all its runs, also after a runner restart', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      await start(rt, 'run-2');
      await start(runtime(), 'run-3');
      expect([...host.vms.keys()]).toEqual([nameOf('bb-7')]);
      await start(rt, 'run-4', 'bb-70');
      expect(host.vms.size).toBe(2);
    });

    it('replaces a sandbox that lacks a mount, or holds the run and names the command that removes it', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      const added = join(root, 'cli/new');
      mkdirSync(added);
      const again = start(rt, 'run-2', 'bb-7', { readPaths: [added] });
      if (host.replaces) {
        const creates = () => argv.filter((a) => a.includes(' create ')).length;
        const before = creates();
        await again;
        expect(creates()).toBe(before + 1);
        expect([...host.vms.keys()]).toEqual([nameOf('bb-7')]);
        return;
      }
      await expect(again).rejects.toThrow(DispatchBlocked);
      await expect(again).rejects.toThrow(
        /lacks \S+\/cli\/new:ro; remove it with `.*bb-7` to recreate it/,
      );
    });

    it('holds a run of another agent on the same sandbox', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      await expect(
        start(rt, 'run-2', 'bb-7', { harness: 'codex' }),
      ).rejects.toThrow(/runs the claude workload, this run needs codex/);
    });

    it('stops no idle sandbox when another ticket starts', async () => {
      const rt = runtime({ maxSandboxes: 1 });
      for (const [uuid, key] of [
        ['run-1', 'bb-7'],
        ['run-2', 'bb-70'],
      ] as const)
        await rt.cleanup((await start(rt, uuid, key)).run);
      await start(rt, 'run-3', 'bb-700');
      expect([...host.vms.values()]).toEqual([true, true, true]);
    });

    it('warns once that maxSandboxes has no effect, naming max_parallel', () => {
      runtime();
      expect(warnings).toEqual([]);
      runtime({ maxSandboxes: 2 });
      expect(warnings).toHaveLength(1);
      expect(warnings[0]).toMatch(/maxSandboxes has no effect.*max_parallel/);
    });

    it('stops only the sandbox of the frozen ticket and starts it again with its next run', async () => {
      const rt = runtime();
      const first = await start(rt, 'run-1');
      await start(rt, 'run-2', 'bb-70');
      await rt.cleanup(first.run);
      await rt.stopTicket?.(ticket('bb-7'));
      expect([...host.vms]).toEqual([
        [nameOf('bb-7'), false],
        [nameOf('bb-70'), true],
      ]);
      // Nothing left to stop, or never there: no error.
      await rt.stopTicket?.(ticket('bb-7'));
      await rt.stopTicket?.(ticket('bb-700'));

      argv = [];
      await start(rt, 'run-3');
      expect(host.vms.get(nameOf('bb-7'))).toBe(true);
      expect(argv.filter((a) => / (create|remove) /.test(a))).toEqual([]);
    });

    it('cleans a run up while another one is wrapped but not started yet', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      const other = await start(rt, 'run-2', 'bb-70');
      await rt.cleanup(other.run);
      expect(existsSync(other.homePath)).toBe(false);
      expect([...host.vms.values()]).toEqual([true, true]);
    });

    it('removes exactly the closed ticket with its files', async () => {
      const rt = runtime();
      const { homePath } = await start(rt, 'run-1');
      await start(rt, 'run-2', 'bb-70');
      await rt.removeTicket?.(ticket('bb-7'));
      expect([...host.vms.keys()]).toEqual([nameOf('bb-70')]);
      expect(existsSync(homePath)).toBe(false);
      await expect(rt.envCommand?.(worktree('bb-7'), 'up', [])).rejects.toThrow(
        'no sandbox for',
      );
    });

    it('starts a thread in a sandbox of its own and ends it without touching a ticket', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      const { run, homePath } = await start(rt, 'run-2', THREAD);
      expect([...host.vms]).toEqual([
        [nameOf('bb-7'), true],
        [nameOf(THREAD), true],
      ]);
      // Another process: the runner may have restarted meanwhile.
      const later = runtime();
      await later.cleanup({ uuid: run.uuid, id: run.id });
      await later.removeTicket?.(ticket(THREAD));
      expect([...host.vms]).toEqual([[nameOf('bb-7'), true]]);
      expect(existsSync(homePath)).toBe(false);
      expect(files(cache()).filter((f) => f.includes(THREAD))).toEqual([]);
    });

    it('leaves no file of a closed ticket whose sandbox was removed by hand', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      host.vms.delete(nameOf('bb-7'));
      await rt.removeTicket?.(ticket('bb-7'));
      expect(
        readdirSync(cache()).filter((f) => f.startsWith(nameOf('bb-7'))),
      ).toEqual([]);
    });

    it('keeps the record of a sandbox it could not remove, for the retry', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      host.failRemove = true;
      await expect(rt.removeTicket?.(ticket('bb-7'))).rejects.toThrow(
        `runtime-${id}: could not remove sandbox ${nameOf('bb-7')}`,
      );
      expect(sandboxFor(cache(), worktree('bb-7'))).toBe(nameOf('bb-7'));
      host.failRemove = false;
      await rt.removeTicket?.(ticket('bb-7'));
      expect(host.vms.size).toBe(0);
    });

    it('lists only idle sandboxes as leftovers', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      await start(rt, 'run-2', 'bb-70');
      host.processes = [`${host.cli} exec -it ${nameOf('bb-70')} sh`];
      expect(await rt.sweepLeftovers?.()).toEqual([
        { identifier: 'bb-7', worktreePath: worktree('bb-7') },
      ]);
    });

    it('removes the home of a finished run and keeps the sandbox', async () => {
      const rt = runtime();
      const { run, homePath } = await start(rt, 'run-1');
      expect(existsSync(homePath)).toBe(true);
      await rt.cleanup(run);
      expect(existsSync(homePath)).toBe(false);
      expect(host.vms.get(nameOf('bb-7'))).toBe(true);
    });

    it('runs worktree commands in the sandbox, forwarding arguments and names, not values', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      const line = await rt.envCommand?.(
        worktree('bb-7'),
        'ddev start',
        ['PROFILE'],
        'provision_up',
      );
      expect(line).toContain(nameOf('bb-7'));
      expect(line).toContain('"$@"');
      expect(line).toContain('PROFILE');
      expect(line).toContain('drop_caches');
    });

    it('starts no stopped sandbox for a ports command', async () => {
      const rt = runtime();
      await start(rt, 'run-1');
      host.vms.set(nameOf('bb-7'), false);
      await expect(
        rt.envCommand?.(worktree('bb-7'), 'ports', [], 'ports'),
      ).rejects.toThrow('is not running; start its site first (provision_up)');
      expect(host.vms.get(nameOf('bb-7'))).toBe(false);
    });

    it('puts no secret, credential or run token in a command line or a host record', async () => {
      const secrets = { API_KEY: { value: VALUE, hosts: ['api.example.com'] } };
      const rt = runtime(
        host.unsupported.includes('secrets') ? {} : { secrets },
      );
      const { wrapped, homePath } = await start(rt, 'run-1');
      const line = await rt.envCommand?.(worktree('bb-7'), 'up', []);
      const shown = [...argv, wrapped.command, line].join('\n');
      const kept = files(cache())
        // A run's private home may hold what this run alone gets; it goes with the run.
        .filter((file) => !file.startsWith(homePath))
        .map((file) => readFileSync(file, 'utf8'))
        .join('\n');
      for (const value of [VALUE, OAUTH, TOKEN]) {
        expect(shown).not.toContain(value);
        expect(kept).not.toContain(value);
      }
      expect(Object.values(wrapped.env)).not.toContain(VALUE);
    });

    // A backend that honours every option has nothing to refuse; the bare stand-in covers the rule.
    it.skipIf(!makeHost().unsupported.length)(
      'refuses each option it cannot honour, by name',
      () => {
        const set: VmOptions = {
          secrets: {},
          warm: {},
          allowHosts: ['a.example'],
          network: {},
          image: 'x',
        };
        for (const key of host.unsupported)
          expect(() => runtime({ [key]: set[key] })).toThrow(
            `runtime-${id}: the option ${key} is not supported here`,
          );
      },
    );
  });
}
