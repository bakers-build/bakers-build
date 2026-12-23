import { existsSync } from 'node:fs';
import { mkdtemp, readFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setImmediate } from 'node:timers/promises';
import { validateMessageDefinition } from '@bakers-build/message';
import { describe, expect, it, vi } from 'vitest';
import { commandRunner, type EnvCommand } from '../../src/plugins/commands.js';
import {
  entryPoint,
  LINK_TIMEOUT_MS,
  linkInput,
  linkTools,
  resolveLinkWith,
  runLink,
  testAccountsInbox,
} from '../../src/plugins/links.js';
import { loadInbox } from '../../src/plugins/message.js';
import { loadTools } from '../../src/plugins/tools.js';
import type { LinkDefinition } from '../../src/types.js';

const login = (command: string): LinkDefinition => ({
  command,
  description: 'One-time login',
  secret: true,
  args: {
    user: { description: 'Persona', enum: { lead: 'Lead', guest: 'Guest' } },
    path: { pattern: '^/', optional: true },
  },
});

const local = async () => undefined;

// Like `sbx exec -e NAME … sh -c <command> sh "$@"`: a fresh environment with only the named variables.
const sbxLike: EnvCommand = (_, command, names) =>
  `env -i PATH="$PATH" ${names.map((n) => `${n}="$${n}"`).join(' ')} sh -c '${command.replaceAll("'", "'\\''")}' sh "$@"`;

const accounts = {
  'north-lead': { label: 'Northside lead', authenticate: 'login' },
  'no-bakery': {
    label: 'No bakery',
    authenticate: 'login',
    expect: 'denied' as const,
    state: 'unconfirmed',
  },
};

const loginAs = (command: string): LinkDefinition => ({
  command,
  description: 'One-time login',
  args: { user: { test_account: true } },
});

async function ctx(resolve = local) {
  const worktreePath = await mkdtemp(join(tmpdir(), 'bb-links-'));
  return { worktreePath, signal: new AbortController().signal, resolve };
}

describe('linkInput', () => {
  it('maps args to a valid message input with enum labels', () => {
    const input = linkInput(login('x'));
    expect(input).toEqual({
      type: 'object',
      required: ['user'],
      properties: {
        user: {
          type: 'string',
          description: 'Persona',
          enum: ['lead', 'guest'],
          enumLabels: { lead: 'Lead', guest: 'Guest' },
        },
        path: { type: 'string', maxLength: 2048, pattern: '^/' },
      },
    });
    expect(validateMessageDefinition({ label: 'l', input })).toEqual({
      ok: true,
    });
  });
});

describe('test accounts', () => {
  it('maps a test_account arg to the account names with labels', () => {
    expect(linkInput(loginAs('x'), accounts).properties.user).toEqual({
      type: 'string',
      enum: ['north-lead', 'no-bakery'],
      enumLabels: {
        'north-lead': 'Northside lead',
        'no-bakery': 'No bakery',
      },
    });
  });

  it('refuses an account outside the list without running the command', async () => {
    const c = await ctx();
    const marker = join(c.worktreePath, 'ran');
    await expect(
      runLink(
        loginAs(`touch ${marker}`),
        'login',
        { user: 'stranger' },
        { ...c, accounts },
      ),
    ).rejects.toThrow(/invalid arguments/);
    await expect(readFile(marker)).rejects.toThrow(/ENOENT/);
  });

  it('passes a listed account as BAKERS_LINK_USER', async () => {
    const c = await ctx();
    await expect(
      runLink(
        loginAs('echo "https://site.test/$BAKERS_LINK_USER"'),
        'login',
        { user: 'no-bakery' },
        { ...c, accounts },
      ),
    ).resolves.toEqual({ url: 'https://site.test/no-bakery', shared: false });
  });

  it('lists the accounts in the tool description', async () => {
    const links = { login: loginAs('x') };
    const [tool] = (await loadTools(linkTools(links, accounts))).list();
    expect(tool?.description).toContain('user (north-lead (Northside lead)');
    expect(tool?.description).toContain(
      'no-bakery (No bakery) via login, expect denied, state unconfirmed',
    );
    expect(tool?.description).toContain(
      'north-lead (Northside lead) via login\n',
    );
  });

  it('fails closed to an empty enum for a test_account arg without accounts', () => {
    expect(linkInput(loginAs('x')).properties.user).toMatchObject({
      enum: [],
    });
  });

  it('never runs a test_account link without accounts', async () => {
    const c = await ctx();
    const marker = join(c.worktreePath, 'ran');
    await expect(
      runLink(loginAs(`touch ${marker}`), 'login', { user: 'anyone' }, c),
    ).rejects.toThrow();
    await expect(readFile(marker)).rejects.toThrow(/ENOENT/);
  });

  it.each([
    undefined,
    {},
  ])('leaves the output unchanged without accounts (%j)', async (none) => {
    const links = { login: login('x') };
    const describeWith = async (list?: object) =>
      (await loadTools(linkTools(links, list))).list()[0]?.description;
    expect(await describeWith(none)).toBe(await describeWith());
    expect(await describeWith()).not.toContain('Test accounts');
    expect(linkInput(links.login, none)).toEqual(linkInput(links.login));
  });
});

describe('testAccountsInbox', () => {
  const run = async (
    acc: Record<string, { label: string; authenticate: string }>,
    command: string,
    payload: unknown,
    resolve = local,
  ) => {
    const c = await ctx(resolve);
    const loaded = await loadInbox(
      testAccountsInbox(acc, { login: loginAs(command) }, '1', resolve),
    );
    return {
      c,
      answer: loaded.handlers.test_as?.({
        payload,
        worktreePath: c.worktreePath,
        signal: c.signal,
      } as never),
    };
  };

  it('registers test_as as an update message over the account names', async () => {
    const inbox = testAccountsInbox(
      accounts,
      { login: loginAs('x') },
      '1',
      local,
    );
    expect(inbox).toMatchObject({
      name: 'test_accounts',
      inbox: {
        label: 'Test as',
        messages: {
          test_as: {
            label: 'Test as',
            access: 'update',
            input: {
              required: ['account'],
              properties: {
                account: {
                  enum: ['north-lead', 'no-bakery'],
                  enumLabels: {
                    'north-lead': 'Northside lead',
                    'no-bakery': 'No bakery',
                  },
                },
              },
            },
          },
        },
      },
    });
  });

  it('answers with the exact login-link copy and the local-only note', async () => {
    const { answer } = await run(
      accounts,
      'echo "https://site.test/$BAKERS_LINK_USER"',
      { account: 'no-bakery' },
    );
    await expect(answer).resolves.toEqual({
      markdown:
        'Test here as No bakery (`no-bakery`) with this login link: [One-time login](<https://site.test/no-bakery>)\n\n_local only — no tunnel runs_',
    });
  });

  it('omits the note for a shared URL and escapes the label', async () => {
    const { answer } = await run(
      { x: { label: 'A [x] \\ b', authenticate: 'login' } },
      'echo https://a.test/',
      { account: 'x' },
      async () => ({ url: 'https://t.test/y', shared: true }),
    );
    await expect(answer).resolves.toEqual({
      markdown:
        'Test here as A \\[x\\] \\\\ b (`x`) with this login link: [One-time login](<https://t.test/y>)',
    });
  });

  it('refuses an unknown account without running the command', async () => {
    const worktree = await mkdtemp(join(tmpdir(), 'bb-links-'));
    const marker = join(worktree, 'ran');
    const { answer } = await run(accounts, `touch ${marker}`, {
      account: 'stranger',
    });
    await expect(answer).rejects.toThrow(/invalid arguments/);
    await expect(readFile(marker)).rejects.toThrow(/ENOENT/);
  });
});

describe('runLink', () => {
  it.each([
    ['an unlisted enum value', { user: 'admin' }, /user/],
    ['an unknown arg', { user: 'lead', role: 'x' }, /additional/],
    ['a missing required arg', {}, /user/],
    ['a path off its pattern', { user: 'lead', path: 'evil' }, /path/],
    [
      'an overlong text',
      { user: 'lead', path: `/${'a'.repeat(2048)}` },
      /path/,
    ],
  ])('refuses %s without running the command', async (_, args, message) => {
    const c = await ctx();
    const marker = join(c.worktreePath, 'ran');
    await expect(
      runLink(login(`touch ${marker}`), 'login', args, c),
    ).rejects.toThrow(message);
    await expect(readFile(marker)).rejects.toThrow(/ENOENT/);
  });

  it('passes args as env and returns the last URL line', async () => {
    const c = await ctx();
    const command =
      'echo "https://first.test/"; echo "https://site.test/u/$BAKERS_LINK_USER$BAKERS_LINK_PATH"; echo done';
    await expect(
      runLink(login(command), 'login', { user: 'lead', path: '/x' }, c),
    ).resolves.toEqual({ url: 'https://site.test/u/lead/x', shared: false });
  });

  it.each([
    ['/a;touch $MARKER'],
    ['/$(touch $MARKER)'],
    ['/`touch $MARKER`'],
  ])('keeps %s literal, never as shell text', async (template) => {
    const c = await ctx();
    const marker = join(c.worktreePath, 'pwned');
    const path = template.replaceAll('$MARKER', marker);
    const out = await runLink(
      login('echo "https://site.test$BAKERS_LINK_PATH"'),
      'login',
      { user: 'lead', path },
      c,
    );
    expect(out.url).toBe(`https://site.test${path}`);
    await expect(readFile(marker)).rejects.toThrow(/ENOENT/);
  });

  it('passes the args through a runtime wrapper by env name, never as shell text', async () => {
    const c = await ctx();
    const marker = join(c.worktreePath, 'pwned');
    const path = `/a;touch ${marker}`;
    const envCommand = vi.fn(sbxLike);
    const out = await runLink(
      login('echo "https://site.test/u/$BAKERS_LINK_USER$BAKERS_LINK_PATH"'),
      'login',
      { user: 'lead', path },
      { ...c, runner: commandRunner({ envCommand: () => envCommand }) },
    );
    expect(envCommand).toHaveBeenCalledOnce();
    expect(envCommand.mock.calls[0]?.[1]).not.toContain(path);
    expect(out.url).toBe(`https://site.test/u/lead${path}`);
    await expect(readFile(marker)).rejects.toThrow(/ENOENT/);
  });

  it('passes a tenth arg through the wrapper as itself, not as the first arg', async () => {
    const c = await ctx();
    const names = Array.from({ length: 10 }, (_, i) => `a${i + 1}`);
    const def: LinkDefinition = {
      command: 'echo "https://site.test/$BAKERS_LINK_A10"',
      description: 'Ten args',
      args: Object.fromEntries(names.map((name) => [name, {}])),
    };
    const out = await runLink(
      def,
      'ten',
      Object.fromEntries(names.map((name, i) => [name, `v${i}`])),
      { ...c, runner: commandRunner({ envCommand: () => sbxLike }) },
    );
    expect(out.url).toBe('https://site.test/v9');
  });

  it('sets an absent optional arg empty, not from the conductor env', async () => {
    vi.stubEnv('BAKERS_LINK_PATH', '/stale');
    try {
      await expect(
        runLink(
          login('echo "https://site.test/[$BAKERS_LINK_PATH]"'),
          'login',
          { user: 'lead' },
          await ctx(),
        ),
      ).resolves.toEqual({ url: 'https://site.test/[]', shared: false });
    } finally {
      vi.unstubAllEnvs();
    }
  });

  it.each([
    [
      'echo "see https://host.example/login?token=SECRET now"; exit 3',
      /exit 3/,
    ],
    ['echo "ftp://x https://host.example/a?t=SECRET."', /no URL/],
  ])('redacts URLs in the error of %j', async (command, message) => {
    const err = await runLink(
      login(command),
      'login',
      { user: 'lead' },
      await ctx(),
    ).catch((e: Error) => e.message);
    expect(err).toMatch(message);
    expect(err).toContain('https://host.example/…');
    expect(err).not.toContain('SECRET');
  });

  it('redacts URLs in the error of a timeout', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout'] });
    try {
      const where = await ctx();
      const running = runLink(
        login(
          'echo "https://host.example/a?t=SECRET"; touch printed; sleep 60',
        ),
        'login',
        { user: 'lead' },
        where,
      ).catch((e: Error) => e.message);
      // On a busy machine the shell prints late; a kill before that leaves no URL to redact.
      const printed = join(where.worktreePath, 'printed');
      while (!existsSync(printed)) await setImmediate();
      await vi.advanceTimersByTimeAsync(LINK_TIMEOUT_MS);
      const err = await running;
      expect(err).toMatch(/killed/);
      expect(err).toContain('https://host.example/…');
      expect(err).not.toContain('SECRET');
    } finally {
      vi.useRealTimers();
    }
  });

  it('returns what resolve rewrites', async () => {
    const resolve = vi.fn(async () => ({
      url: 'https://t.example/u',
      shared: true as const,
    }));
    const c = await ctx(resolve);
    await expect(
      runLink(login('echo http://site.test/u'), 'login', { user: 'lead' }, c),
    ).resolves.toEqual({ url: 'https://t.example/u', shared: true });
    expect(resolve).toHaveBeenCalledWith({
      url: 'http://site.test/u',
      worktreePath: c.worktreePath,
      signal: c.signal,
    });
  });

  it.each([
    ['echo no url here', /no URL/],
    ['echo https://site.test/; exit 3', /exit 3/],
    ["echo 'javascript:alert(1)'", /no URL/],
  ])('fails on %j', async (command, message) => {
    await expect(
      runLink(login(command), 'login', { user: 'lead' }, await ctx()),
    ).rejects.toThrow(message);
  });

  it('fails when the command outlasts the timeout', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout'] });
    try {
      const running = runLink(
        login('sleep 60'),
        'login',
        { user: 'lead' },
        await ctx(),
      );
      const failed = expect(running).rejects.toThrow(/killed/);
      await vi.advanceTimersByTimeAsync(LINK_TIMEOUT_MS);
      await failed;
    } finally {
      vi.useRealTimers();
    }
  });
});

describe('linkTools', () => {
  const ENTRY =
    'Entry point (for people: comments, outtakes, questions and testing instructions): ';
  const NONE =
    'Entry point: none — this call knows no ticket URL; do not build one by hand.';
  const ticket = {
    identifier: 'ACME-7',
    url: 'https://app.example/acme/ticket/acme-7',
  };

  it('offers no tool without links', () => {
    expect(linkTools({})).toEqual([]);
  });

  it('offers link(key, args) listing keys, args and labels', async () => {
    const c = await ctx();
    const tools = await loadTools(
      linkTools({
        login: login('echo "https://site.test/$BAKERS_LINK_USER"'),
        preview: { command: 'echo https://site.test/', description: 'Home' },
      }),
    );
    const [tool] = tools.list();
    expect(tool?.name).toBe('link');
    expect(tool?.description).toContain('login: One-time login');
    expect(tool?.description).toContain('lead (Lead)');
    expect(tool?.description).toContain('preview: Home');
    await expect(
      tools.call(
        'link',
        { key: 'login', args: { user: 'guest' } },
        { worktreePath: c.worktreePath },
      ),
    ).resolves.toEqual({ text: NONE });
    await expect(
      tools.call('link', { key: 'nope' }, { worktreePath: c.worktreePath }),
    ).rejects.toThrow(/invalid arguments/);
  });

  it('returns only the entry point', async () => {
    const c = await ctx();
    const tools = await loadTools(
      linkTools({ login: login('echo "http://site.test/one-time/SECRET"') }),
    );
    const { text } = await tools.call(
      'link',
      { key: 'login', args: { user: 'lead' } },
      { worktreePath: c.worktreePath, ticket },
    );
    expect(text).toBe(
      `${ENTRY}https://app.example/acme/ticket/acme-7/link/login?user=lead`,
    );
  });

  it('never runs the command', async () => {
    const c = await ctx();
    const marker = join(c.worktreePath, 'ran');
    const tools = await loadTools(
      linkTools({ login: login(`touch ${marker}; echo http://site.test/x`) }),
    );
    await tools.call(
      'link',
      { key: 'login', args: { user: 'lead' } },
      { worktreePath: c.worktreePath, ticket },
    );
    await expect(readFile(marker)).rejects.toThrow(/ENOENT/);
  });

  it('rejects invalid args without running anything', async () => {
    const c = await ctx();
    const marker = join(c.worktreePath, 'ran');
    const tools = await loadTools(
      linkTools({ login: login(`touch ${marker}`) }),
    );
    await expect(
      tools.call(
        'link',
        { key: 'login', args: { user: 'stranger' } },
        { worktreePath: c.worktreePath, ticket },
      ),
    ).rejects.toThrow(/^link login: invalid arguments: /);
    await expect(readFile(marker)).rejects.toThrow(/ENOENT/);
  });

  it("a secret link's entry point holds no token", async () => {
    const c = await ctx();
    const tools = await loadTools(
      linkTools({ login: login('echo "http://site.test/one-time/SECRET"') }),
    );
    const { text } = await tools.call(
      'link',
      { key: 'login', args: { user: 'lead', path: '/x' } },
      {
        worktreePath: c.worktreePath,
        ticket: { identifier: 'ACME-7', url: 'https://app.example/t/acme-7' },
      },
    );
    expect(text).toContain('https://app.example/t/acme-7/link/login?');
    expect(text).not.toMatch(/SECRET|one-time|site\.test/);
  });

  it('says no entry point exists without a ticket URL', async () => {
    const c = await ctx();
    const tools = await loadTools(
      linkTools({ login: login('echo "http://site.test/x"') }),
    );
    for (const binding of [
      { worktreePath: c.worktreePath },
      { worktreePath: c.worktreePath, ticket: { identifier: 'ACME-7' } },
    ]) {
      const { text } = await tools.call(
        'link',
        { key: 'login', args: { user: 'lead' } },
        binding,
      );
      expect(text).toBe(NONE);
    }
  });

  it('loads the ticket when the binding has no url', async () => {
    const c = await ctx();
    const tools = await loadTools(
      linkTools({ login: login('echo "http://site.test/x"') }),
    );
    const call = (currentTicket: () => Promise<{ identifier: string }>) =>
      tools.call(
        'link',
        { key: 'login', args: { user: 'lead' } },
        {
          worktreePath: c.worktreePath,
          ticket: { identifier: 'ACME-7' },
          currentTicket,
        },
      );
    expect((await call(async () => ticket)).text).toBe(
      `${ENTRY}https://app.example/acme/ticket/acme-7/link/login?user=lead`,
    );
    expect(
      (
        await call(async () => {
          throw new Error('server down');
        })
      ).text,
    ).toBe(NONE);
    expect((await call(async () => ({ identifier: 'ACME-7' }))).text).toBe(
      NONE,
    );
  });

  describe('save', () => {
    const links = {
      login: loginAs('echo "http://localhost:8080/one-time/SECRET"'),
      preview: { command: 'echo http://localhost/', description: 'Home' },
    };
    const saving = async (
      addTicketLinks = vi.fn(async (_: { uri: string; title: string }[]) => {}),
      bound: object = { ticket },
    ) => {
      const c = await ctx();
      const tools = await loadTools(linkTools(links, accounts));
      const warn = vi.fn();
      const call = (args: Record<string, unknown>) =>
        tools.call(
          'link',
          args,
          { worktreePath: c.worktreePath, ...bound, addTicketLinks },
          { logger: { warn } as never },
        );
      return { call, addTicketLinks, warn };
    };
    const ENTRY_URI =
      'https://app.example/acme/ticket/acme-7/link/login?user=north-lead';

    it('stores the login entry point titled with the account label, the same URI each time', async () => {
      const { call, addTicketLinks } = await saving();
      const args = { key: 'login', args: { user: 'north-lead' }, save: true };
      const first = await call(args);
      await call(args);
      expect(first.text).toBe(`${ENTRY}${ENTRY_URI}`);
      expect(addTicketLinks.mock.calls).toEqual([
        [[{ uri: ENTRY_URI, title: 'Log in as Northside lead' }]],
        [[{ uri: ENTRY_URI, title: 'Log in as Northside lead' }]],
      ]);
    });

    it('titles a link without a test account by its key', async () => {
      const { call, addTicketLinks } = await saving();
      await call({ key: 'preview', save: true });
      expect(addTicketLinks).toHaveBeenCalledWith([
        {
          uri: 'https://app.example/acme/ticket/acme-7/link/preview',
          title: 'Preview',
        },
      ]);
    });

    it('stores nothing without the flag or without a ticket URL', async () => {
      const unflagged = await saving();
      await unflagged.call({ key: 'login', args: { user: 'north-lead' } });
      expect(unflagged.addTicketLinks).not.toHaveBeenCalled();
      const urlless = await saving(undefined, {
        ticket: { identifier: 'ACME-7' },
      });
      const { text } = await urlless.call({ key: 'preview', save: true });
      expect(text).toBe(NONE);
      expect(urlless.addTicketLinks).not.toHaveBeenCalled();
    });

    it('a failed write warns and keeps the result', async () => {
      const { call, warn } = await saving(
        vi.fn(async () => {
          throw new Error('refused at https://app.example/x?token=T');
        }),
      );
      const { text } = await call({
        key: 'login',
        args: { user: 'north-lead' },
        save: true,
      });
      expect(text).toBe(`${ENTRY}${ENTRY_URI}`);
      expect(warn).toHaveBeenCalledTimes(1);
      expect(JSON.stringify(warn.mock.calls)).not.toContain('token=T');
    });

    it('the description offers save for people-facing entry points', async () => {
      const [tool] = (await loadTools(linkTools(links, accounts))).list();
      expect(tool?.description).toContain('save: true');
      expect(JSON.stringify(tool?.inputSchema)).toContain('"save"');
    });
  });

  it('the description names the entry point only', async () => {
    const [tool] = (
      await loadTools(linkTools({ login: login('echo x') }))
    ).list();
    expect(tool?.description).toContain(
      'entry point for people (comments, outtakes, questions and testing instructions)',
    );
    expect(tool?.description).not.toMatch(/own checks only|direct URL/i);
  });
});

describe('entryPoint', () => {
  it('encodes args in declared order and drops unset optional ones', () => {
    const def = login('echo x');
    expect(
      entryPoint('https://app.example/acme/ticket/acme-7/', 'login', def, {
        path: '/a b&c/ü',
        user: 'lead',
      }),
    ).toBe(
      'https://app.example/acme/ticket/acme-7/link/login?user=lead&path=%2Fa+b%26c%2F%C3%BC',
    );
    expect(
      entryPoint('https://app.example/acme/ticket/acme-7', 'login', def, {
        user: 'lead',
        path: '',
      }),
    ).toBe('https://app.example/acme/ticket/acme-7/link/login?user=lead');
    expect(
      entryPoint(
        'https://app.example/t/1',
        'preview',
        { command: 'x', description: 'Home' },
        {},
      ),
    ).toBe('https://app.example/t/1/link/preview');
  });
});

describe('resolveLinkWith', () => {
  const ctx = {
    url: 'https://site.ddev.site/x',
    worktreePath: '/w',
    signal: new AbortController().signal,
  };
  const off = async () => false;

  it('asks listeners in order, skips a failing one and returns the first result', async () => {
    const warn = vi.fn();
    const later = vi.fn();
    const resolve = resolveLinkWith(
      [
        { id: 'none' },
        { id: 'local', resolve_link: async () => undefined },
        {
          id: 'broken',
          resolve_link: async () => {
            throw new Error('down at https://site.ddev.site/secret');
          },
        },
        {
          resolve_link: async ({ url }) => ({
            url: url.replace('site.ddev.site', 't.example'),
            shared: true,
          }),
        },
        { resolve_link: later },
      ],
      off,
      warn,
    );
    expect(await resolve(ctx)).toEqual({
      url: 'https://t.example/x',
      shared: true,
    });
    expect(later).not.toHaveBeenCalled();
    expect(warn).toHaveBeenCalledOnce();
    expect(warn.mock.calls[0]?.[0]).toMatch(/broken/);
    expect(warn.mock.calls[0]?.[0]).not.toMatch(/secret/);
  });

  it("hands listeners the worktree's placed ports run and the expose hooks", async () => {
    const listener = vi.fn(async () => undefined);
    const exposePort = vi.fn(async () => undefined);
    const unexposePort = vi.fn(async () => {});
    const runs: string[] = [];
    await resolveLinkWith([{ resolve_link: listener }], off, vi.fn(), {
      run: (worktreePath) => async (command) => {
        runs.push(`${worktreePath}:${command}`);
        return { exitCode: 0, output: '' };
      },
      exposePort,
      unexposePort,
    })(ctx);
    const seen = listener.mock.calls[0]?.[0] as unknown as Record<
      string,
      unknown
    >;
    expect(seen).toMatchObject({
      ...ctx,
      tunnel: false,
      exposePort,
      unexposePort,
    });
    await (seen.run as (c: string) => Promise<unknown>)('docker ps');
    expect(runs).toEqual(['/w:docker ps']);
  });

  it('keeps the link local without a result', async () => {
    expect(await resolveLinkWith([], off)(ctx)).toBeUndefined();
  });

  it.each([
    true,
    false,
  ])('passes the machine tunnel policy %s to every listener', async (policy) => {
    const first = vi.fn(async () => undefined);
    const second = vi.fn(async () => undefined);
    await resolveLinkWith(
      [{ resolve_link: first }, { resolve_link: second }],
      async () => policy,
    )(ctx);
    expect(first).toHaveBeenCalledWith({ ...ctx, tunnel: policy });
    expect(second).toHaveBeenCalledWith({ ...ctx, tunnel: policy });
  });

  it('reads the policy once per request', async () => {
    const tunnel = vi
      .fn<() => Promise<boolean>>()
      .mockResolvedValueOnce(false)
      .mockResolvedValueOnce(true);
    const listener = vi.fn(async (_: { tunnel: boolean }) => undefined);
    const resolve = resolveLinkWith(
      [{ resolve_link: listener }, { resolve_link: listener }],
      tunnel,
    );
    await resolve(ctx);
    await resolve(ctx);
    expect(tunnel).toHaveBeenCalledTimes(2);
    expect(listener.mock.calls.map(([c]) => c.tunnel)).toEqual([
      false,
      false,
      true,
      true,
    ]);
  });

  it('a failing policy read counts as false', async () => {
    const listener = vi.fn(async () => undefined);
    await resolveLinkWith([{ resolve_link: listener }], async () => {
      throw new Error('machine.config.js unreadable');
    })(ctx);
    expect(listener).toHaveBeenCalledWith({ ...ctx, tunnel: false });
  });
});
