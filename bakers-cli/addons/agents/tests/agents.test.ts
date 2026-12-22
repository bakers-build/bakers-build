import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import type { AgentCandidate } from '@bakers-build/conductor/contract';
import { Command } from 'commander';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { agentReport } from '../src/agents.js';
import agentsCommand, { catalogReport } from '../src/index.js';
import * as preset from '../src/preset.js';

const loaded = vi.hoisted(() => ({ config: {} as unknown }));
vi.mock('@bakers-build/conductor', () => ({
  loadConductorConfig: async () => loaded.config,
}));

const candidate = (alias?: string): AgentCandidate => ({
  alias,
  description: 'Implementation',
  model: 'model-test',
  agent: {
    kind: 'agent',
    id: 'test-harness',
    requiredModules: [],
    createAgent: async () => {
      throw new Error('Catalog must not construct agents');
    },
  },
});

describe('agent catalog report', () => {
  it('exports a parameterless tool returning the loaded catalog without permissions', async () => {
    const agent = candidate('fast');
    const permissions = {
      mode: { value: 'system', source: 'machine' },
      sandbox: {
        allow_write: {
          entries: [{ value: '/home/operator/private', source: 'machine' }],
          removed: [],
        },
      },
    };
    const catalog = {
      agents: [
        {
          ...agent,
          agent: { ...agent.agent, permissions: permissions as never },
        },
        candidate('careful'),
      ],
      enabled_agents: ['fast'],
      disabled_agents: ['careful'],
      default_agent: 'fast',
      routes: { default: { '*': 'fast' }, careful: { '*': 'careful' } },
    };
    expect(preset.scopes).toEqual(['machine', 'project']);
    expect(preset.tools.contract).toBe(1);
    expect(preset.tools.tools.agents_catalog).toEqual({
      description: expect.stringMatching(/catalog/i),
    });
    const handlers = await preset.tools.handlers(undefined, {
      agentCatalog: () => catalog,
    });
    const report = JSON.parse(
      (await handlers.agents_catalog({} as never)).text,
    );
    expect(report).toEqual({
      agents: ['fast', 'careful'].map((alias) => ({
        alias,
        description: 'Implementation',
        harness: 'test-harness',
        model: 'model-test',
      })),
      enabled_agents: ['fast'],
      disabled_agents: ['careful'],
      default_agent: 'fast',
      routes: { default: { '*': 'fast' }, careful: { '*': 'careful' } },
    });
    expect(catalogReport(catalog)).toEqual(report);
    expect(agentReport(catalog).agents[0].permissions).toEqual(permissions);
  });

  it('projects the normalized effective policy without retired keys', () => {
    const report = agentReport({
      agents: [candidate('fast')],
      enabled_agents: ['fast'],
      disabled_agents: ['careful'],
      default_agent: 'fast',
      routes: {
        default: { '*': 'fast' },
        cheap: { '*': 'fast', review: 'careful' },
      },
    });
    expect(report).toEqual({
      agents: [
        {
          alias: 'fast',
          description: 'Implementation',
          harness: 'test-harness',
          model: 'model-test',
          permissions: null,
        },
      ],
      enabled_agents: ['fast'],
      disabled_agents: ['careful'],
      default_agent: 'fast',
      routes: {
        default: { '*': 'fast' },
        cheap: { '*': 'fast', review: 'careful' },
      },
    });
    expect(report).not.toHaveProperty('agent');
    expect(report).not.toHaveProperty('agent_routes');
  });

  it('reports a zero-config inferred default and synthesized default route', () => {
    expect(
      agentReport({
        agents: [candidate('local')],
        enabled_agents: ['local'],
        disabled_agents: [],
        default_agent: 'local',
        routes: { default: { '*': 'local' } },
      }),
    ).toMatchObject({
      enabled_agents: ['local'],
      disabled_agents: [],
      default_agent: 'local',
      routes: { default: { '*': 'local' } },
    });
  });

  it('shows the effective run security of every alias with its source layers', () => {
    const security = {
      mode: { value: 'sandbox', source: 'default' },
      sandbox: {
        deny_read: { entries: [], removed: [] },
        allow_write: { entries: [], removed: [] },
        trusted_commands: {
          entries: [{ value: 'make', source: 'project' }],
          removed: ['bakers', 'git'],
        },
      },
      not_applied: [],
    } as const;
    const withSecurity = candidate('fast');
    const report = agentReport({
      agents: [
        {
          ...withSecurity,
          agent: { ...withSecurity.agent, permissions: security },
        },
      ],
      enabled_agents: ['fast'],
      disabled_agents: [],
      default_agent: 'fast',
      routes: { default: { '*': 'fast' } },
    });
    expect(report.agents[0]?.permissions).toEqual(security);
  });
});

describe('secret_env', () => {
  let home: string;
  const path = (file: string) => join(home, file);
  const put = (file: string, text: string) => {
    mkdirSync(dirname(path(file)), { recursive: true });
    writeFileSync(path(file), text, { mode: 0o600 });
    return path(file);
  };
  beforeEach(() => {
    home = mkdtempSync(join(tmpdir(), 'bakers-agents-'));
    vi.stubEnv('BAKERS_HOME', home);
  });
  afterEach(() => {
    vi.unstubAllEnvs();
    vi.restoreAllMocks();
    rmSync(home, { recursive: true, force: true });
  });

  const report = async (runtimeEnvFile?: false) => {
    const fast = candidate('fast');
    loaded.config = {
      project: 'p',
      agents: [
        {
          ...fast,
          agent: {
            ...fast.agent,
            secretEnv: ['PROBE_MODEL', 'PROBE_TOKEN', 'PROBE_GONE'],
            createAgent: async () => ({
              modelApi: { auth: { PROBE_MODEL: {} } },
            }),
          },
        },
      ],
      enabled_agents: ['fast'],
      disabled_agents: [],
      default_agent: 'fast',
      routes: {},
      catalogs: {
        runtime: {
          default: 'box',
          entries: { box: { id: 'box', runtimeEnvFile } },
        },
      },
    };
    let out = '';
    vi.spyOn(process.stdout, 'write').mockImplementation((chunk) => {
      out += chunk;
      return true;
    });
    const program = new Command();
    agentsCommand.register(program, undefined as never);
    await program.parseAsync(['agents'], { from: 'user' });
    expect(out).not.toContain('-value');
    return JSON.parse(out).agents[0].secret_env;
  };

  it('names each declared and handed-out variable with its source, never its value', async () => {
    vi.stubEnv('PROBE_SHELL', 'shell-value');
    const machine = put(
      '.bakers.env',
      'PROBE_TOKEN=m-value\nPROBE_MACHINE=m-value\n',
    );
    const project = put(
      'envs/project/.bakers-p.env',
      'PROBE_PROJECT=p-value\nPROBE_SHELL=p-value\n',
    );
    const runtime = put('envs/runtime/.bakers-box.env', 'PROBE_BOX=r-value\n');
    expect(await report()).toEqual({
      PROBE_MODEL: 'unset',
      PROBE_TOKEN: machine,
      PROBE_GONE: 'unset',
      PROBE_PROJECT: project,
      PROBE_SHELL: 'shell',
      PROBE_BOX: runtime,
    });
  });

  it('names the env file of a default runtime that opts out only for the model credential', async () => {
    const machine = put('.bakers.env', 'PROBE_TOKEN=m-value\n');
    const runtime = put(
      'envs/runtime/.bakers-box.env',
      'PROBE_MODEL=r-value\nPROBE_TOKEN=r-value\nPROBE_BOX=r-value\n',
    );
    expect(await report(false)).toEqual({
      PROBE_MODEL: runtime,
      PROBE_TOKEN: machine,
      PROBE_GONE: 'unset',
    });
  });

  it('leaves the key out without variables or sources', () => {
    const catalog = {
      agents: [candidate('plain')],
      enabled_agents: ['plain'],
      disabled_agents: [],
      default_agent: 'plain',
      routes: {},
    };
    expect(agentReport(catalog, () => ({})).agents[0]).not.toHaveProperty(
      'secret_env',
    );
    expect(catalogReport(catalog).agents[0]).not.toHaveProperty('secret_env');
  });
});

describe('addon_env', () => {
  const catalog = {
    agents: [candidate('fast')],
    enabled_agents: ['fast'],
    disabled_agents: [],
    default_agent: 'fast',
    routes: {},
  };

  it('names each addon *_env variable with its source', () => {
    const addonEnv = {
      '@bakers-build/addon-forge': {
        BB_DRUPALCODE_TOKEN: '/h/.bakers/.bakers.env',
        BB_SHELL: 'shell',
        BB_GONE: 'unset',
      },
    };
    expect(agentReport(catalog, undefined, addonEnv).addon_env).toEqual(
      addonEnv,
    );
  });

  it('leaves the key out without addon variables', () => {
    expect(agentReport(catalog)).not.toHaveProperty('addon_env');
    expect(agentReport(catalog, undefined, {})).not.toHaveProperty('addon_env');
    expect(catalogReport(catalog)).not.toHaveProperty('addon_env');
  });
});
