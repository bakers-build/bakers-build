import { readFileSync } from 'node:fs';
import Ajv2020 from 'ajv/dist/2020.js';
import { describe, expect, it } from 'vitest';
import { assertValidConfig, validateConfig } from '../src/index.js';

const project = { project: { name: 'p' }, states: ['todo'] };
const machine = { machine_id: 'm', label: 'M' };

/** A runtime addon's options validator; its schema $refs the runtime slot's. */
const runtimeValidator = (addon: string) =>
  new Ajv2020({ strict: false })
    .addSchema(
      JSON.parse(
        readFileSync(
          new URL('../schema/runtime-options.schema.json', import.meta.url),
          'utf8',
        ),
      ),
    )
    .compile(
      JSON.parse(
        readFileSync(
          new URL(`../../addons/${addon}/options.schema.json`, import.meta.url),
          'utf8',
        ),
      ),
    );

describe('runtime.read_only', () => {
  it('rejects runtime.read_only and names runtime.<alias>.locked', () => {
    const config = { ...project, runtime: { read_only: ['.ddev'] } };
    expect(validateConfig('project', config)).toContainEqual(
      expect.objectContaining({
        key: 'runtime.read_only',
        message: 'removed: set runtime.<alias>.locked per runtime',
      }),
    );
    expect(() => assertValidConfig('project', config, 'config')).toThrow(
      /runtime\.read_only.*runtime\.<alias>\.locked/,
    );
  });

  it.each([
    ['$inherit'],
    ['/etc'],
    ['../x'],
    ['a/../x'],
    [''],
    ['.'],
    ['a\\b'],
    ['C:/x'],
  ])('rejects the locked path %j', (path) => {
    expect(() =>
      assertValidConfig(
        'project',
        { ...project, runtime: { docker: { locked: [path] } } },
        'config',
      ),
    ).toThrow(/runtime/);
  });

  it('rejects an unknown runtime key and a machine-level list', () => {
    expect(() =>
      assertValidConfig('project', { ...project, runtime: { typo: [] } }, 'c'),
    ).toThrow(/runtime/);
    expect(() =>
      assertValidConfig(
        'machine',
        { ...machine, runtime: { read_only: ['.ddev'] } },
        'c',
      ),
    ).toThrow(/runtime/);
  });
});

describe('runtime.<alias>.locked', () => {
  const runtime = (value: object) => () =>
    assertValidConfig('project', { ...project, runtime: value }, 'config');

  it('lists locked paths per runtime alias beside the slot keys', () => {
    expect(
      runtime({ sbx: { locked: ['.github'] }, image: 'php:8.3', shared: true }),
    ).not.toThrow();
  });

  it('rejects an absolute path, an unknown key and a non-list', () => {
    expect(runtime({ sbx: { locked: ['/abs'] } })).toThrow(/runtime/);
    expect(runtime({ sbx: { lockd: ['.github'] } })).toThrow(/runtime/);
    expect(runtime({ sbx: ['.github'] })).toThrow(/runtime/);
  });

  it('names every slot key, so a slot key is never read as an alias', () => {
    const read = (name: string) =>
      JSON.parse(
        readFileSync(new URL(`../schema/${name}`, import.meta.url), 'utf8'),
      );
    expect(
      Object.keys(read('project.schema.json').$defs.runtime.properties),
    ).toEqual(
      expect.arrayContaining(
        Object.keys(read('runtime-options.schema.json').properties),
      ),
    );
  });
});

describe('runtime.kits', () => {
  const kits = (value: unknown) => () =>
    assertValidConfig(
      'project',
      { ...project, runtime: { kits: value } },
      'config',
    );

  it('takes argument values per kit, or none', () => {
    expect(kits({ ddev: { version: '1.25.6' }, 'my-tool': {} })).not.toThrow();
  });

  it.each([
    [['ddev']],
    [{ ddev: '1.25.6' }],
    [{ ddev: { version: 1.25 } }],
    [{ '../x': {} }],
    [{ ddev: { 'a.b': 'x' } }],
  ])('rejects %j', (value) => {
    expect(kits(value)).toThrow(/runtime/);
  });

  it('is no key of the machine config, whose kits are a runtime option', () => {
    expect(() =>
      assertValidConfig(
        'machine',
        { ...machine, runtime: { kits: { ddev: {} } } },
        'config',
      ),
    ).toThrow(/runtime/);
  });
});

describe('slot keys', () => {
  const valid = (kind: 'project' | 'machine', config: object) => () =>
    assertValidConfig(
      kind,
      { ...(kind === 'project' ? project : machine), ...config },
      'c',
    );

  it('takes the runtime and agent slot keys in both files', () => {
    expect(
      valid('project', { runtime: { image: 'php:8.3', shared: true } }),
    ).not.toThrow();
    expect(
      valid('project', { agents: { effort: 'high', permissions: 'sandbox' } }),
    ).not.toThrow();
    expect(
      valid('machine', {
        runtime: { image: 'base:1', allow: ['image', 'shared'], catalog: [] },
        agents: {
          permissions: 'sandbox',
          allow: ['effort'],
          enabled: ['claude'],
        },
      }),
    ).not.toThrow();
  });

  it('rejects an unknown slot key in either file and in allow', () => {
    expect(valid('project', { runtime: { mounts: ['/x'] } })).toThrow(
      /runtime/,
    );
    expect(valid('project', { agents: { modle: 'x' } })).toThrow(/agents/);
    expect(valid('machine', { runtime: { network: 'host' } })).toThrow(
      /runtime/,
    );
    expect(valid('machine', { agents: { modle: 'x' } })).toThrow(/agents/);
    expect(valid('machine', { runtime: { allow: ['mounts'] } })).toThrow(
      /allow/,
    );
    expect(valid('machine', { agents: { allow: ['catalog'] } })).toThrow(
      /allow/,
    );
  });

  it('keeps selection and allow machine-only', () => {
    expect(valid('project', { agents: { catalog: [] } })).toThrow(/agents/);
    expect(valid('project', { agents: { allow: ['model'] } })).toThrow(
      /agents/,
    );
    expect(valid('project', { runtime: { allow: ['image'] } })).toThrow(
      /runtime/,
    );
  });

  it('lists every slot key in allow', () => {
    const read = (name: string) =>
      JSON.parse(
        readFileSync(new URL(`../schema/${name}`, import.meta.url), 'utf8'),
      );
    const file = read('machine.schema.json').properties;
    expect(file.runtime.properties.allow.items.enum).toEqual(
      Object.keys(read('runtime-options.schema.json').properties),
    );
    expect(file.agents.properties.allow.items.enum).toEqual(
      Object.keys(read('harness-options.schema.json').properties),
    );
  });

  it('gives image to Docker and microsandbox, shared to Docker, Bubblewrap and microsandbox', () => {
    expect(
      runtimeValidator('runtime-docker')({ image: 'php:8.3', shared: true }),
    ).toBe(true);
    expect(runtimeValidator('runtime-bwrap')({ shared: true })).toBe(true);
    expect(runtimeValidator('runtime-bwrap')({ image: 'php:8.3' })).toBe(false);
    expect(
      runtimeValidator('runtime-microsandbox')({
        shared: true,
        msbHome: '/srv/msb',
        image: 'php:8.3',
      }),
    ).toBe(true);
  });

  it('takes network allow/ignore in both files, on docker, sbx and microsandbox', () => {
    const network = {
      allow: ['getcomposer.org', '*.drupal.org'],
      ignore: ['one.one.one.one'],
    };
    expect(valid('project', { runtime: { network } })).not.toThrow();
    expect(
      valid('machine', { runtime: { network, allow: ['network'] } }),
    ).not.toThrow();
    expect(
      valid('project', { runtime: { network: { allow: ['https://x'] } } }),
    ).toThrow(/runtime/);
    expect(valid('project', { runtime: { network: { deny: [] } } })).toThrow(
      /runtime/,
    );
    for (const runtime of [
      'runtime-docker',
      'runtime-sbx',
      'runtime-microsandbox',
    ])
      expect(runtimeValidator(runtime)({ network })).toBe(true);
  });

  it('moves runtime-docker egress mode to egress and drops allow', () => {
    const validate = runtimeValidator('runtime-docker');
    expect(validate({ egress: 'allowlist' })).toBe(true);
    expect(validate({ network: 'allowlist' })).toBe(false);
    expect(validate({ allow: ['a.example'] })).toBe(false);
  });

  it('gives prompt to every runtime addon', () => {
    for (const runtime of [
      'runtime-docker',
      'runtime-bwrap',
      'runtime-microsandbox',
      'runtime-sbx',
    ])
      expect(
        runtimeValidator(runtime)({ prompt: 'Sandbox: install freely.' }),
      ).toBe(true);
  });

  it('gives runtime-microsandbox its size, hosts, secrets and warm start', () => {
    const validate = runtimeValidator('runtime-microsandbox');
    expect(
      validate({
        memory: '8g',
        cpus: 4,
        rootDisk: '30g',
        allowHosts: ['ftp.drupal.org', '*.example.com'],
        secrets: { TOKEN: { value: 'v', hosts: ['git.example.com'] } },
        warm: { maxAgeDays: 3 },
      }),
    ).toBe(true);
    for (const bad of [
      { memory: '8 GiB' },
      { cpus: 0 },
      { rootDisk: 'tmpfs:2g' },
      { allowHosts: ['https://x'] },
      { allowHosts: ['*.com'] },
      { secrets: { TOKEN: { value: 'v', hosts: [] } } },
      { secrets: { TOKEN: { value: 'v', hosts: ['a,b'] } } },
      { warm: true },
    ])
      expect(validate(bad), JSON.stringify(bad)).toBe(false);
  });

  it('gives runtime-sbx its host allowlist, sandbox size and image', () => {
    const validate = runtimeValidator('runtime-sbx');
    expect(
      validate({
        allowHosts: ['ftp.drupal.org', 'registry.npmjs.org'],
        memory: '8g',
        cpus: 4,
        shared: true,
      }),
    ).toBe(true);
    expect(validate({ allowHosts: ['https://x'] })).toBe(false);
    expect(validate({ image: 'ghcr.io/acme/sbx:1' })).toBe(true);
    expect(validate({ image: '' })).toBe(false);
  });

  it('takes runtime-sbx secrets as a value and its hosts per variable name', () => {
    const validate = runtimeValidator('runtime-sbx');
    const token = { value: 'glpat-x', hosts: ['git.key-tec.de'] };
    expect(validate({ secrets: { KEYTEC_REGISTRY_TOKEN: token } })).toBe(true);
    expect(validate({ secrets: { 'bad-name': token } })).toBe(false);
    expect(validate({ secrets: { T: { ...token, hosts: [] } } })).toBe(false);
    expect(validate({ secrets: { T: { hosts: ['a.org'] } } })).toBe(false);
    expect(validate({ secrets: { T: { ...token, value: '' } } })).toBe(false);
    expect(
      validate({ secrets: { T: { ...token, hosts: ['https://x'] } } }),
    ).toBe(false);
  });
});

describe('hooks.provision_exec', () => {
  it('accepts named commands and rejects anything else', () => {
    const withExec = (provision_exec: unknown) => ({
      ...project,
      hooks: { provision_exec },
    });
    expect(() =>
      assertValidConfig(
        'project',
        withExec({
          phpcs: 'bash .bakers/provision.sh exec phpcs',
          uli: { command: 'bash .bakers/provision.sh exec uli', args: true },
        }),
        'c',
      ),
    ).not.toThrow();
    for (const bad of [
      'bash x.sh',
      { drush: 1 },
      { 'bad key': 'x' },
      { uli: { command: '' } },
      { uli: { command: 'x', args: 'yes' } },
      { uli: { command: 'x', shell: true } },
    ])
      expect(() => assertValidConfig('project', withExec(bad), 'c')).toThrow(
        /provision_exec/,
      );
  });
});

describe('hooks.links', () => {
  it('accepts described commands with args and rejects anything else', () => {
    const withLinks = (links: unknown) => ({ ...project, hooks: { links } });
    expect(() =>
      assertValidConfig(
        'project',
        withLinks({
          login: {
            command: 'bash .bakers/provision.sh link login',
            description: 'One-time login',
            secret: true,
            args: {
              user: { enum: { lead: 'Lead' } },
              path: { description: 'Path', pattern: '^/', optional: true },
            },
          },
          preview: { command: 'x', description: 'Preview' },
        }),
        'c',
      ),
    ).not.toThrow();
    for (const bad of [
      { Login: { command: 'x', description: 'd' } },
      { login: { command: 'x' } },
      { login: { command: '', description: 'd' } },
      { login: { command: 'x', description: 'd', secret: 'yes' } },
      { login: { command: 'x', description: 'd', args: { User: {} } } },
      { login: { command: 'x', description: 'd', args: { u: { enum: [] } } } },
      {
        login: { command: 'x', description: 'd', args: { u: { enum: {} } } },
      },
      { login: { command: 'x', description: 'd', args: { u: { type: 's' } } } },
      { login: { command: 'x', description: 'd', shell: true } },
    ])
      expect(() => assertValidConfig('project', withLinks(bad), 'c')).toThrow(
        /links/,
      );
  });
});

describe('code_areas', () => {
  const check = (code_areas: unknown) => () =>
    assertValidConfig('project', { ...project, code_areas }, 'c');

  it('accepts names with path lists, up to 36 characters', () => {
    expect(
      check({
        generated: ['src/types.ts'],
        ['a'.repeat(36)]: ['docs', '*.md'],
      }),
    ).not.toThrow();
  });

  it.each([
    { other: ['a'] },
    { root: ['a'] },
    { Docs: ['a'] },
    { 'my-docs': ['a'] },
    { ['a'.repeat(37)]: ['a'] },
    { docs: [] },
    { docs: [''] },
    { docs: 'docs' },
  ])('refuses %j', (areas) => {
    expect(check(areas)).toThrow(/code_areas/);
  });
});

describe('test_accounts', () => {
  it('accepts accounts and rejects anything else', () => {
    const ok = { label: 'Lead', authenticate: 'login' };
    expect(() =>
      assertValidConfig(
        'project',
        {
          ...project,
          hooks: {
            links: {
              login: {
                command: 'x',
                description: 'Login',
                args: { user: { test_account: true } },
              },
            },
          },
          test_accounts: {
            lead: { ...ok, expect: 'read-only', state: 'unconfirmed' },
            'no-bakery': { ...ok, expect: 'denied' },
          },
        },
        'c',
      ),
    ).not.toThrow();
    expect(() =>
      assertValidConfig(
        'project',
        { ...project, test_accounts: { Lead: ok } },
        'c',
      ),
    ).toThrow(/test_accounts must be match \^\[a-z\]/);
    for (const bad of [
      { lead: { authenticate: 'login' } },
      { lead: { label: 'Lead' } },
      { lead: { ...ok, expect: 'allowed' } },
      { lead: { ...ok, extra: 1 } },
    ])
      expect(() =>
        assertValidConfig('project', { ...project, test_accounts: bad }, 'c'),
      ).toThrow(/test_accounts/);
  });
});

it.each([
  'workspace-git',
  'herdr',
])('%s validates the shared option', (addon) => {
  const validate = runtimeValidator(addon);
  expect(validate({ shared: true })).toBe(true);
  expect(validate({ shared: 'yes' })).toBe(false);
});

it.each([
  'runtime-docker',
  'runtime-bwrap',
  'runtime-microsandbox',
  'runtime-sbx',
])('%s no longer takes a read_only list', (addon) => {
  const validate = runtimeValidator(addon);
  expect(validate({ read_only: ['.ddev'] })).toBe(false);
});
