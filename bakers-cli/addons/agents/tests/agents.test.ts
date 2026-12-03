import type { AgentCandidate } from '@bakers-build/conductor/contract';
import { describe, expect, it } from 'vitest';
import { agentReport } from '../src/agents.js';
import { catalogReport } from '../src/index.js';
import * as preset from '../src/preset.js';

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
  it('names each declared and handed-out variable with its source, never its value', () => {
    const plain = candidate('plain');
    const agent = candidate('fast');
    const catalog = {
      agents: [
        { ...agent, agent: { ...agent.agent, secretEnv: ['TOKEN', 'KEY'] } },
        plain,
      ],
      enabled_agents: ['fast', 'plain'],
      disabled_agents: [],
      default_agent: 'fast',
      routes: {},
    };
    const report = agentReport(catalog, {
      sources: (c) =>
        c.alias === 'fast'
          ? {
              TOKEN: '/h/.bakers/.bakers.env',
              MACHINE_ONLY: '/h/.bakers/.bakers.env',
              PROJECT_ONLY: '/h/.bakers/envs/project/.bakers-p.env',
              SHELL_TOO: '/h/.bakers/envs/agent/.bakers-fast.env',
            }
          : {},
      shell: { SHELL_TOO: 'shell-value', KEY_UNUSED: 'x' },
      machineFile: '/h/.bakers/.bakers.env',
    });
    expect(report.agents[0]?.secret_env).toEqual({
      TOKEN: '/h/.bakers/.bakers.env',
      KEY: 'unset',
      PROJECT_ONLY: '/h/.bakers/envs/project/.bakers-p.env',
      SHELL_TOO: 'shell',
    });
    expect(JSON.stringify(report)).not.toContain('shell-value');
    expect(report.agents[1]).not.toHaveProperty('secret_env');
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
