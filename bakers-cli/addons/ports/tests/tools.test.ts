import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import type { ToolRequest } from '@bakers-build/conductor/contract';
import { DispatchBlocked } from '@bakers-build/core';
import { describe, expect, it } from 'vitest';
import type { ClaimedService } from '../src/claims.js';
import type { TunnelDesiredRecord } from '../src/core.js';
import {
  type PortsToolDeps,
  portsTools,
  shareLinkService,
} from '../src/tools.js';

function service(
  overrides: Partial<ClaimedService> & { key: string },
): ClaimedService {
  return {
    claim: 'container',
    status: 'healthy',
    local: `https://${overrides.key}.site.test`,
    rawPorts: [],
    rules: [{ key: overrides.key, service: 'https://127.0.0.1:443' }],
    ...overrides,
  };
}

const transport = {
  id: 'test-transport',
  identity: 'test-transport',
  zone: 'example.test',
  validateData: () => {},
  reconcile: async (records: readonly TunnelDesiredRecord[]) => ({
    records,
    ok: true,
  }),
};

function fixture(
  services: ClaimedService[],
  access?: TunnelDesiredRecord['access'],
  protectedKey?: string,
) {
  const calls: string[] = [];
  let records: TunnelDesiredRecord[] = [];
  const deps: PortsToolDeps = {
    loadTransport: async () => ({ ok: true, transport }),
    discover: async (worktree, ticket) => {
      calls.push(`discover:${worktree}:${ticket}`);
      return { services, unclaimed: [], diagnostics: [] };
    },
    readRecords: async () => records,
    bringUp: async (rule, ctx) => {
      calls.push(`up:${ctx.worktree}:${rule.key}`);
      const hostname = `${ctx.ticket.toLowerCase()}-${rule.key}.example.test`;
      records = [
        ...records.filter((r) => r.key !== rule.key),
        {
          worktree: ctx.worktree,
          ticket: ctx.ticket,
          key: rule.key,
          hostname,
          url: `https://${hostname}`,
          service: rule.service,
          ...(rule.hostHeader ? { hostHeader: rule.hostHeader } : {}),
          ...(rule.insecureTls ? { insecureTls: rule.insecureTls } : {}),
          ...(rule.discovered ? { discovered: rule.discovered } : {}),
          ...(rule.direct ? { direct: rule.direct } : {}),
          ...(access && (protectedKey ?? rule.key) === rule.key
            ? { access }
            : {}),
          desired: 'present',
          applied: 'applied',
        },
      ];
      return {
        ok: true,
        message: `shared at https://${hostname}`,
        url: `https://${hostname}`,
      };
    },
    takeDown: async (worktree, key) => {
      calls.push(`down:${worktree}:${key}`);
      records = records.filter((r) => key !== undefined && r.key !== key);
      return { ok: true, message: 'stopped 1 tunnel(s)' };
    },
    reap: async () => ({ ok: true, removedRecords: 0, message: 'nothing' }),
    branch: () => 'feat/bb-7-some-work',
    home: () => '/home/.bakers',
  };
  return {
    tools: portsTools(deps),
    deps,
    calls,
    records: () => records,
    setRecords: (next: TunnelDesiredRecord[]) => {
      records = next;
    },
  };
}

function request(args: Record<string, unknown>, ticket?: string): ToolRequest {
  return {
    worktreePath: '/nonexistent/wt',
    ...(ticket ? { ticket: { identifier: ticket } } : {}),
    args,
    signal: new AbortController().signal,
    logger: { debug() {}, info() {}, warn() {}, error() {} },
    callTool: async () => ({ text: '' }),
  };
}

describe('ports tools', () => {
  it("ports_up shares a claimed service of the run's worktree and returns its URL", async () => {
    const { tools, calls } = fixture([service({ key: 'web' })]);
    const result = await tools.ports_up!(request({ service: 'web' }, 'BB-7'));
    expect(result.text).toContain('https://bb-7-web.example.test');
    expect(calls).toContain('up:/nonexistent/wt:web');
  });

  it('ports_up without a service answers one named link per shared service', async () => {
    const { tools } = fixture([
      service({ key: 'web' }),
      service({ key: 'mail' }),
    ]);
    const result = await tools.ports_up!(request({}, 'BB-7'));
    expect(result.text).toBe(
      '## Preview links\n\n- [web](https://bb-7-web.example.test)\n- [mail](https://bb-7-mail.example.test)',
    );
  });

  it('ports_up with access adds user and password of a protected tunnel', async () => {
    const { tools } = fixture(
      [service({ key: 'web' }), service({ key: 'mail' })],
      { user: 'preview', password: 'pw-example' },
      'web',
    );
    const result = await tools.ports_up!(request({ access: true }, 'BB-7'));
    expect(result.text).toBe(
      '## Preview links\n\n- [web](https://bb-7-web.example.test) — user `preview` · password `pw-example`\n- [mail](https://bb-7-mail.example.test)',
    );
  });

  it('ports_up without access never returns credentials', async () => {
    const { tools } = fixture([service({ key: 'web' })], {
      user: 'preview',
      password: 'pw-example',
    });
    const result = await tools.ports_up!(request({}, 'BB-7'));
    expect(result.text).not.toContain('pw-example');
  });

  it('ports_up refuses an unclaimed service, a URL or an IP and lists the claimed keys', async () => {
    const { tools, calls } = fixture([
      service({ key: 'web' }),
      service({ key: 'mailpit' }),
    ]);
    for (const target of ['other', 'http://10.0.0.5:8080', '10.0.0.5']) {
      await expect(
        tools.ports_up!(request({ service: target }, 'BB-7')),
      ).rejects.toThrow(/no claimed service .*Known services: web, mailpit/);
    }
    expect(calls.filter((c) => c.startsWith('up:'))).toEqual([]);
  });

  it('takes the ticket from the branch when the binding has none', async () => {
    const { tools, calls } = fixture([service({ key: 'web' })]);
    await tools.ports_up!(request({ service: 'web' }));
    expect(calls).toContain('discover:/nonexistent/wt:BB-7');
  });

  it('ports_status answers JSON rows; ports_down stops the key', async () => {
    const { tools, calls } = fixture([service({ key: 'web' })]);
    await tools.ports_up!(request({ service: 'web' }, 'BB-7'));
    const status = JSON.parse((await tools.ports_status!(request({}))).text);
    expect(status).toEqual([
      {
        service: 'web',
        status: 'applied',
        local: 'https://127.0.0.1:443',
        url: 'https://bb-7-web.example.test',
      },
    ]);
    await tools.ports_down!(request({ service: 'web' }));
    expect(calls).toContain('down:/nonexistent/wt:web');
  });

  it('ports_status rows never carry the preview credentials of a protected route', async () => {
    const { tools } = fixture([service({ key: 'web' })], {
      user: 'preview',
      password: 'pw-example',
    });
    await tools.ports_up!(request({ service: 'web' }, 'BB-7'));
    const status = JSON.parse((await tools.ports_status!(request({}))).text);
    expect(status[0]).not.toHaveProperty('user');
    expect(JSON.stringify(status)).not.toContain('pw-example');
  });

  it('fails naming the cause when the transport cannot load', async () => {
    const { tools } = fixture([]);
    const broken = portsTools({
      ...({} as PortsToolDeps),
      loadTransport: async () => ({ ok: false, message: 'no ports entry' }),
    });
    expect(tools.ports_up).toBeDefined();
    await expect(
      broken.ports_up!(request({ service: 'web' }, 'BB-7')),
    ).rejects.toThrow('no ports entry');
  });
});

describe('shareLinkService', () => {
  const link = (url: string) => ({
    url,
    worktreePath: '/nonexistent/wt',
    signal: new AbortController().signal,
  });

  it('shares only the service whose origin matches the link', async () => {
    const { deps, calls } = fixture([
      service({ key: 'web' }),
      service({
        key: 'mailpit',
        rules: [{ key: 'mailpit', service: 'http://127.0.0.1:8025' }],
      }),
    ]);
    expect(
      await shareLinkService(deps, link('http://127.0.0.1:8025/inbox?a=1')),
    ).toBe(true);
    expect(calls.filter((c) => c.startsWith('up:'))).toEqual([
      'up:/nonexistent/wt:mailpit',
    ]);
    expect(calls).toContain('discover:/nonexistent/wt:BB-7');
  });

  it('shares through the placed run and the exposed target, like ports_up', async () => {
    const { deps, records } = fixture([service({ key: 'web' })]);
    let placed: unknown;
    const discover = deps.discover;
    deps.discover = async (worktree, ticket, zone, run) => {
      placed = run;
      return discover(worktree, ticket, zone);
    };
    expect(
      await shareLinkService(deps, link('https://127.0.0.1:443/user/1'), {
        run: async () => ({ exitCode: 0, output: '' }),
        exposePort: async () => ({ service: 'https://127.0.0.1:32770' }),
      }),
    ).toBe(true);
    expect(placed).toBeTypeOf('function');
    expect(records()[0]).toMatchObject({
      service: 'https://127.0.0.1:32770',
      discovered: 'https://127.0.0.1:443',
    });
  });

  it('matches by host header when the port differs', async () => {
    const { deps, calls } = fixture([
      service({
        key: 'web',
        rules: [
          {
            key: 'web',
            service: 'https://127.0.0.1:32768',
            hostHeader: 'site.ddev.site',
          },
        ],
      }),
    ]);
    expect(
      await shareLinkService(deps, link('https://site.ddev.site/user/1')),
    ).toBe(true);
    expect(calls).toContain('up:/nonexistent/wt:web');
  });

  it('shares the service on the link port under a shared host header', async () => {
    const rule = (key: string, port: number) => ({
      key,
      service: `https://127.0.0.1:${port}`,
      hostHeader: 'site.ddev.site',
    });
    const { deps, calls } = fixture([
      service({ key: 'web', rules: [rule('web', 443)] }),
      service({ key: 'storybook', rules: [rule('storybook', 6007)] }),
    ]);
    expect(
      await shareLinkService(deps, link('https://site.ddev.site:6007/')),
    ).toBe(true);
    expect(calls.filter((c) => c.startsWith('up:'))).toEqual([
      'up:/nonexistent/wt:storybook',
    ]);
  });

  it('shares web for a link without port when storybook is discovered first', async () => {
    const rule = (key: string, port: number) => ({
      key,
      service: `https://127.0.0.1:${port}`,
      hostHeader: 'site.ddev.site',
    });
    const { deps, calls } = fixture([
      service({ key: 'storybook', rules: [rule('storybook', 6007)] }),
      service({ key: 'web', rules: [rule('web', 443)] }),
    ]);
    expect(await shareLinkService(deps, link('https://site.ddev.site/'))).toBe(
      true,
    );
    expect(calls.filter((c) => c.startsWith('up:'))).toEqual([
      'up:/nonexistent/wt:web',
    ]);
  });

  it('returns false and brings nothing up when no service matches', async () => {
    const { deps, calls } = fixture([
      service({ key: 'web' }),
      service({ key: 'cli', rules: [] }),
    ]);
    expect(await shareLinkService(deps, link('https://elsewhere.test/x'))).toBe(
      false,
    );
    expect(calls.filter((c) => c.startsWith('up:'))).toEqual([]);
  });

  it('throws the bring-up message on failure', async () => {
    const { deps } = fixture([service({ key: 'web' })]);
    await expect(
      shareLinkService(
        {
          ...deps,
          bringUp: async () => ({ ok: false, message: 'frp refused web' }),
        },
        link('https://127.0.0.1:443/'),
      ),
    ).rejects.toThrow('frp refused web');
  });

  it('throws when no transport is configured', async () => {
    const { deps, calls } = fixture([service({ key: 'web' })]);
    await expect(
      shareLinkService(
        {
          ...deps,
          loadTransport: async () => ({ ok: false, message: 'no transport' }),
        },
        link('https://127.0.0.1:443/'),
      ),
    ).rejects.toThrow('no transport');
    expect(calls).toEqual([]);
  });
});

describe('placed discovery', () => {
  const ran: string[] = [];
  const placed =
    (gone: string): NonNullable<ToolRequest['run']> =>
    async (command, options = {}) => {
      const at = options.worktreePath ?? '/nonexistent/wt';
      if (at === gone) throw new Error(`runtime of ${at} unknown`);
      ran.push(`${at}:${(options.args ?? []).slice(1).join(' ')}`);
      return { exitCode: 0, output: '' };
    };

  it("discovers through the caller's placed run, bound to its worktree", async () => {
    const { tools, deps } = fixture([service({ key: 'web' })]);
    const seen: unknown[] = [];
    const discover = deps.discover;
    deps.discover = async (worktree, ticket, zone, run) => {
      seen.push(run);
      await run?.('true', { args: ['/x', 'docker', 'ps'] });
      return discover(worktree, ticket, zone);
    };
    ran.length = 0;
    await tools.ports_up!({
      ...request({ service: 'web' }, 'BB-7'),
      run: placed('/none'),
    });
    expect(seen.at(-1)).toBeTypeOf('function');
    expect(ran).toContain('/nonexistent/wt:docker ps');
  });

  it('reap drops a record whose worktree can no longer be placed (sandbox gone), keeps the others', async () => {
    const gone = mkdtempSync(join(tmpdir(), 'bb-gone-'));
    const kept = mkdtempSync(join(tmpdir(), 'bb-kept-'));
    const { tools, deps } = fixture([service({ key: 'web' })]);
    const record = (worktree: string): TunnelDesiredRecord => ({
      worktree,
      ticket: 'BB-7',
      key: 'web',
      service: 'https://127.0.0.1:443',
      desired: 'present',
      applied: 'applied',
    });
    const verdicts: Array<[string, boolean]> = [];
    deps.reap = async (_ctx, isLive) => {
      for (const r of [record(gone), record(kept)])
        verdicts.push([r.worktree, (await isLive(r)).live]);
      return { ok: true, removedRecords: 0, message: 'reaped' };
    };
    await tools.ports_reap!({ ...request({}), run: placed(gone) });
    expect(verdicts).toEqual([
      [gone, false],
      [kept, true],
    ]);
  });

  it('reap keeps a record whose runtime could not be asked', async () => {
    const wt = mkdtempSync(join(tmpdir(), 'bb-unasked-'));
    const { tools, deps } = fixture([service({ key: 'web' })]);
    let verdict: unknown;
    deps.reap = async (_ctx, isLive) => {
      verdict = await isLive({
        worktree: wt,
        ticket: 'BB-7',
        key: 'web',
        service: 'https://127.0.0.1:443',
        desired: 'present',
        applied: 'applied',
      });
      return { ok: true, removedRecords: 0, message: 'reaped' };
    };
    await tools.ports_reap!({
      ...request({}),
      run: async () => {
        throw new DispatchBlocked('sbx ls failed', () => false);
      },
    });
    expect(verdict).toEqual({ live: true });
  });

  it('bounds the reap liveness probe, so a hung runtime cannot stall reap for the provision timeout', async () => {
    const wt = mkdtempSync(join(tmpdir(), 'bb-hung-'));
    const { tools, deps } = fixture([service({ key: 'web' })]);
    const probes: Array<number | undefined> = [];
    deps.reap = async (_ctx, isLive) => {
      await isLive({
        worktree: wt,
        ticket: 'BB-7',
        key: 'web',
        service: 'https://127.0.0.1:443',
        desired: 'present',
        applied: 'applied',
      });
      return { ok: true, removedRecords: 0, message: 'reaped' };
    };
    await tools.ports_reap!({
      ...request({}),
      run: async (command, options = {}) => {
        if (command === 'true') probes.push(options.timeoutMs);
        return { exitCode: 0, output: '' };
      },
    });
    expect(probes).toEqual([30_000]);
  });
});

describe('exposed services', () => {
  const sandboxed = service({
    key: 'web',
    rules: [
      {
        key: 'web',
        service: 'https://127.0.0.1:443',
        hostHeader: 'site.ddev.site',
        insecureTls: true,
        direct: 'http://172.18.0.4:80',
      },
    ],
  });
  const hooks = () => {
    const unexposed: unknown[] = [];
    return {
      unexposed,
      exposePort: async (ctx: { service: string }) =>
        ctx.service === 'https://127.0.0.1:443'
          ? { service: 'https://127.0.0.1:32770' }
          : undefined,
      unexposePort: async (ctx: unknown) => {
        unexposed.push(ctx);
      },
    };
  };

  it('tunnels the exposed target, keeps the discovered one and drops the container origin', async () => {
    const { tools, records } = fixture([sandboxed]);
    await tools.ports_up!({
      ...request({ service: 'web' }, 'BB-7'),
      ...hooks(),
    });
    expect(records()[0]).toMatchObject({
      service: 'https://127.0.0.1:32770',
      discovered: 'https://127.0.0.1:443',
    });
    expect(records()[0]).not.toHaveProperty('direct');
  });

  it('hands the runtime the container origin and keeps the host-reachable one it returns', async () => {
    const { tools, records } = fixture([sandboxed]);
    const seen: unknown[] = [];
    await tools.ports_up!({
      ...request({ service: 'web' }, 'BB-7'),
      exposePort: async (ctx) => {
        seen.push(ctx.direct);
        return {
          service: 'https://127.0.0.1:32770',
          direct: 'http://127.0.0.1:32771',
        };
      },
    });
    expect(seen).toEqual(['http://172.18.0.4:80']);
    expect(records()[0]).toMatchObject({
      service: 'https://127.0.0.1:32770',
      discovered: 'https://127.0.0.1:443',
      direct: 'http://127.0.0.1:32771',
    });
  });

  it('ports_down hands the runtime the exposed direct origin to end', async () => {
    const { tools } = fixture([sandboxed]);
    const h = hooks();
    await tools.ports_up!({
      ...request({ service: 'web' }, 'BB-7'),
      ...h,
      exposePort: async () => ({
        service: 'https://127.0.0.1:32770',
        direct: 'http://127.0.0.1:32771',
      }),
    });
    await tools.ports_down!({ ...request({ service: 'web' }), ...h });
    expect(h.unexposed).toEqual([
      expect.objectContaining({ direct: 'http://127.0.0.1:32771' }),
    ]);
  });

  it('keeps the discovered rule unchanged without a listener', async () => {
    const { tools, records } = fixture([sandboxed]);
    await tools.ports_up!(request({ service: 'web' }, 'BB-7'));
    expect(records()[0]).toMatchObject({
      service: 'https://127.0.0.1:443',
      direct: 'http://172.18.0.4:80',
    });
    expect(records()[0]).not.toHaveProperty('discovered');
  });

  it('an exposed record is not stale against its discovered rule', async () => {
    const { tools } = fixture([sandboxed]);
    await tools.ports_up!({
      ...request({ service: 'web' }, 'BB-7'),
      ...hooks(),
    });
    const [row] = JSON.parse((await tools.ports_status!(request({}))).text);
    expect(row).not.toHaveProperty('stale');
  });

  it('ports_down ends the exposure of the services it took down', async () => {
    const { tools } = fixture([sandboxed]);
    const h = hooks();
    await tools.ports_up!({ ...request({ service: 'web' }, 'BB-7'), ...h });
    await tools.ports_down!({ ...request({ service: 'web' }), ...h });
    expect(h.unexposed).toEqual([
      expect.objectContaining({
        worktreePath: '/nonexistent/wt',
        key: 'web',
        service: 'https://127.0.0.1:443',
      }),
    ]);
  });

  it('reap ends the exposure of a record it drops', async () => {
    const gone = mkdtempSync(join(tmpdir(), 'bb-gone-'));
    const { tools, deps } = fixture([]);
    const h = hooks();
    deps.reap = async (_ctx, isLive) => {
      await isLive({
        worktree: gone,
        ticket: 'BB-7',
        key: 'web',
        service: 'https://127.0.0.1:32770',
        discovered: 'https://127.0.0.1:443',
        desired: 'present',
        applied: 'applied',
      });
      return { ok: true, removedRecords: 1, message: 'reaped' };
    };
    await tools.ports_reap!({
      ...request({}),
      ...h,
      run: async () => {
        throw new Error('no sandbox');
      },
    });
    expect(h.unexposed).toEqual([
      expect.objectContaining({
        worktreePath: gone,
        key: 'web',
        service: 'https://127.0.0.1:443',
      }),
    ]);
  });
});

describe('exposure lifecycle', () => {
  const sandboxed = service({
    key: 'web',
    rules: [{ key: 'web', service: 'https://127.0.0.1:443' }],
  });
  const exposedRecord = (
    worktree: string,
    key: string,
    discovered: string,
  ): TunnelDesiredRecord => ({
    worktree,
    ticket: 'BB-7',
    key,
    service: 'https://127.0.0.1:32770',
    discovered,
    desired: 'present',
    applied: 'applied',
  });
  const hooks = (expose: ToolRequest['exposePort']) => {
    const unexposed: Array<{ key: string; service: string }> = [];
    return {
      unexposed,
      exposePort: expose,
      unexposePort: async (ctx: { key: string; service: string }) => {
        unexposed.push({ key: ctx.key, service: ctx.service });
      },
    };
  };
  const exposing = async () => ({ service: 'https://127.0.0.1:32770' });

  it('ports_up refuses a service no runtime could expose and brings nothing up', async () => {
    const { tools, calls } = fixture([sandboxed]);
    await expect(
      tools.ports_up!({
        ...request({ service: 'web' }, 'BB-7'),
        ...hooks(async () => {
          throw new Error('web is not reachable from the host');
        }),
      }),
    ).rejects.toThrow(/not reachable/);
    expect(calls.some((c) => c.startsWith('up:'))).toBe(false);
  });

  it('a bare ports_up still shares the other services when one cannot be exposed', async () => {
    const mail = service({
      key: 'mail',
      rules: [{ key: 'mail', service: 'http://127.0.0.1:8025' }],
    });
    const { tools, calls } = fixture([sandboxed, mail]);
    const up = tools.ports_up!({
      ...request({}, 'BB-7'),
      ...hooks(async (ctx) => {
        if (ctx.key === 'web') throw new Error('web refused');
        return { service: 'http://127.0.0.1:32771' };
      }),
    });
    await expect(up).rejects.toThrow(
      /web: web refused[\s\S]*- \[mail\]\(https:/,
    );
    expect(calls).toContain('up:/nonexistent/wt:mail');
  });

  it('ports_down keeps the exposure another record of the worktree still tunnels', async () => {
    const { tools, setRecords } = fixture([]);
    setRecords([
      exposedRecord('/nonexistent/wt', 'web', 'https://127.0.0.1:443'),
      exposedRecord('/nonexistent/wt', 'web-shop', 'https://127.0.0.1:443'),
    ]);
    const h = hooks(exposing);
    await tools.ports_down!({ ...request({ service: 'web' }), ...h });
    expect(h.unexposed).toEqual([]);
    await tools.ports_down!({ ...request({ service: 'web-shop' }), ...h });
    expect(h.unexposed).toEqual([
      { key: 'web-shop', service: 'https://127.0.0.1:443' },
    ]);
  });

  it('a refresh to a changed origin ends the exposure of the old one', async () => {
    const wt = mkdtempSync(join(tmpdir(), 'bb-refresh-'));
    const { tools, deps, setRecords } = fixture([sandboxed]);
    const h = hooks(exposing);
    deps.reap = async (_ctx, isLive) => {
      const verdict = await isLive(
        exposedRecord(wt, 'web', 'https://127.0.0.1:8443'),
      );
      expect(verdict.rule?.discovered).toBe('https://127.0.0.1:443');
      setRecords([exposedRecord(wt, 'web', 'https://127.0.0.1:443')]);
      return {
        ok: true,
        removedRecords: 0,
        refreshedRecords: 1,
        message: 'refreshed',
      };
    };
    await tools.ports_reap!({ ...request({}), ...h });
    expect(h.unexposed).toEqual([
      { key: 'web', service: 'https://127.0.0.1:8443' },
    ]);
  });

  it('a refresh whose new origin cannot be exposed keeps the record', async () => {
    const wt = mkdtempSync(join(tmpdir(), 'bb-refresh-'));
    const { tools, deps } = fixture([sandboxed]);
    const verdicts: unknown[] = [];
    deps.reap = async (_ctx, isLive) => {
      verdicts.push(
        await isLive(exposedRecord(wt, 'web', 'https://127.0.0.1:8443')),
      );
      return { ok: true, removedRecords: 0, message: 'nothing' };
    };
    await tools.ports_reap!({
      ...request({}),
      ...hooks(async () => {
        throw new Error('sbx down');
      }),
    });
    expect(verdicts).toEqual([{ live: true }]);
  });

  it('ends the exposure when the bring-up fails or throws', async () => {
    for (const bringUp of [
      async () => ({ ok: false, message: 'transport refused' }),
      async () => {
        throw new Error('transport crashed');
      },
    ]) {
      const { tools, deps } = fixture([sandboxed]);
      deps.bringUp = bringUp;
      const h = hooks(exposing);
      await expect(
        tools.ports_up!({ ...request({ service: 'web' }, 'BB-7'), ...h }),
      ).rejects.toThrow(/transport/);
      expect(h.unexposed).toEqual([
        { key: 'web', service: 'https://127.0.0.1:443' },
      ]);
    }
  });
});

describe('ports_list', () => {
  it('lists the claimed and unclaimed services of the worktree, discovered through its placed run', async () => {
    const { tools, deps } = fixture([service({ key: 'web' })]);
    let placed: unknown;
    const discover = deps.discover;
    deps.discover = async (worktree, ticket, zone, run) => {
      placed = run;
      return {
        ...(await discover(worktree, ticket, zone)),
        unclaimed: [{ containerId: 'abc', containerPort: 5432 } as never],
      };
    };
    const { text } = await tools.ports_list!({
      ...request({}, 'BB-7'),
      run: async () => ({ exitCode: 0, output: '' }),
    });
    expect(text).toBe(
      'web\tcontainer\thttps://web.site.test\t[healthy]\ncontainer:abc:5432\tno addon',
    );
    expect(placed).toBeTypeOf('function');
  });

  it('says when nothing is claimed, and when sharing is off', async () => {
    const { tools, deps } = fixture([]);
    deps.loadTransport = async () => ({ ok: false, message: 'no transport' });
    expect((await tools.ports_list!(request({}, 'BB-7'))).text).toBe(
      'tunnel sharing off (no transport) — listing only\nNo claimed services for this worktree.',
    );
  });
});

describe('a withheld service', () => {
  const reason = 'processes that could not be checked are not shared: timeout';
  const withheld = (services: ClaimedService[] = []) =>
    portsTools({
      ...fixture(services).deps,
      discover: async () => ({
        services,
        unclaimed: [],
        diagnostics: [
          { source: 'host', wholePass: true, message: reason },
          { source: 'host', message: 'port 1 has no visible owner' },
        ],
      }),
    });

  it('is explained by ports_list', async () => {
    const { text } = await withheld().ports_list!(request({}, 'BB-7'));
    expect(text).toContain(reason);
    expect(text).not.toContain('no visible owner');
  });

  it('is explained by ports_up, with and without a service', async () => {
    await expect(
      withheld().ports_up!(request({ service: 'storybook' }, 'BB-7')),
    ).rejects.toThrow(reason);
    expect((await withheld().ports_up!(request({}, 'BB-7'))).text).toContain(
      reason,
    );
    const { text } = await withheld([service({ key: 'web' })]).ports_up!(
      request({}, 'BB-7'),
    );
    expect(text).toContain('- [web](https://bb-7-web.example.test)');
    expect(text).toContain(reason);
  });
});
