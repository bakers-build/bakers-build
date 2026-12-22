import { chmodSync, mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import {
  addonEnv,
  addonEnvSources,
  envLayerPaths,
  envOptionNames,
  envsDir,
  layeredEnv,
  loadEnvFiles,
  loadSecretsFile,
  parseSecretsFile,
  pickSecrets,
  resolveRunEnv,
  secretsFilePath,
} from '../../src/index.js';

describe('parseSecretsFile', () => {
  it('reads KEY=value lines, export prefixes, comments and blanks', () => {
    expect(
      parseSecretsFile(
        [
          '# token for claude',
          '',
          'CLAUDE_CODE_OAUTH_TOKEN=sk-abc=def',
          'export XAI_API_KEY=xai-1',
          '  ',
        ].join('\n'),
      ),
    ).toEqual({ CLAUDE_CODE_OAUTH_TOKEN: 'sk-abc=def', XAI_API_KEY: 'xai-1' });
  });

  it('unquotes matching quotes and never expands shell syntax', () => {
    expect(
      parseSecretsFile(
        [
          `A='single $HOME'`,
          'B="double"',
          'C=$(id)',
          'D=`id`',
          `E='unmatched"`,
        ].join('\n'),
      ),
    ).toEqual({
      A: 'single $HOME',
      B: 'double',
      C: '$(id)',
      D: '`id`',
      E: `'unmatched"`,
    });
  });

  it('keeps the last duplicate', () => {
    expect(parseSecretsFile('A=1\nA=2')).toEqual({ A: '2' });
  });

  it('reports bad lines by number without their text', () => {
    let message = '';
    try {
      parseSecretsFile('A=1\nnot a pair sk-secret\n1BAD=sk-other\n');
    } catch (err) {
      message = (err as Error).message;
    }
    expect(message).toContain('line 2');
    expect(message).toContain('line 3');
    expect(message).not.toContain('sk-secret');
    expect(message).not.toContain('sk-other');
  });
});

describe('loadSecretsFile', () => {
  const dir = () => mkdtempSync(join(tmpdir(), 'bakers-secrets-'));

  it('loads a 600 file', () => {
    const path = join(dir(), '.bakers.env');
    writeFileSync(path, 'A=sk-1\n', { mode: 0o600 });
    expect(loadSecretsFile(path)).toEqual({ A: 'sk-1' });
  });

  it('treats a missing file as empty', () => {
    expect(loadSecretsFile(join(dir(), '.bakers.env'))).toEqual({});
  });

  it('refuses a file group or others can read, naming the fix and no value', () => {
    const path = join(dir(), '.bakers.env');
    writeFileSync(path, 'A=sk-leak\n');
    chmodSync(path, 0o644);
    let message = '';
    try {
      loadSecretsFile(path);
    } catch (err) {
      message = (err as Error).message;
    }
    expect(message).toContain(path);
    expect(message).toContain(`chmod 600 ${path}`);
    expect(message).not.toContain('sk-leak');
  });

  it('names the file in a parse error', () => {
    const path = join(dir(), '.bakers.env');
    writeFileSync(path, 'oops\n', { mode: 0o600 });
    expect(() => loadSecretsFile(path)).toThrow(`${path}: line 1`);
  });

  it('defaults to .bakers.env beside the machine config', () => {
    expect(secretsFilePath('/h')).toBe('/h/.bakers/.bakers.env');
  });
});

describe('pickSecrets', () => {
  it('hands out declared names only, and the shell wins over the file', () => {
    expect(
      pickSecrets(
        ['A', 'B', 'C'],
        { A: 'file-a', B: 'file-b', UNDECLARED: 'x' },
        { B: 'shell-b', C: 'shell-c', D: 'shell-d' },
      ),
    ).toEqual({ A: 'file-a', B: 'shell-b', C: 'shell-c' });
  });
});

describe('layered env files', () => {
  const key = {
    project: 'bakers',
    runtime: 'system',
    harness: 'claude',
    alias: 'opus',
  };
  const home = () => mkdtempSync(join(tmpdir(), 'bakers-envs-'));
  const put = (path: string, text: string, mode = 0o600) => {
    mkdirSync(join(path, '..'), { recursive: true });
    writeFileSync(path, text, { mode });
    chmodSync(path, mode);
  };

  it('lists the five files from general to specific', () => {
    expect(envsDir('/h')).toBe('/h/.bakers/envs');
    expect(envLayerPaths(key, '/h/.bakers')).toEqual([
      '/h/.bakers/.bakers.env',
      '/h/.bakers/envs/project/.bakers-bakers.env',
      '/h/.bakers/envs/runtime/.bakers-system.env',
      '/h/.bakers/envs/agent/.bakers-claude.env',
      '/h/.bakers/envs/agent/.bakers-opus.env',
    ]);
  });

  it('lists an alias equal to its harness once', () => {
    expect(envLayerPaths({ ...key, alias: 'claude' }, '/h/.bakers')).toEqual([
      '/h/.bakers/.bakers.env',
      '/h/.bakers/envs/project/.bakers-bakers.env',
      '/h/.bakers/envs/runtime/.bakers-system.env',
      '/h/.bakers/envs/agent/.bakers-claude.env',
    ]);
  });

  it('drops a level whose key is empty or holds a path separator', () => {
    expect(
      envLayerPaths(
        { project: '../x', runtime: '', harness: 'a\\b', alias: 'opus' },
        '/h/.bakers',
      ),
    ).toEqual([
      '/h/.bakers/.bakers.env',
      '/h/.bakers/envs/agent/.bakers-opus.env',
    ]);
  });

  it('loads the machine file and every .bakers-*.env in the level folders', () => {
    const h = home();
    put(join(h, '.bakers/.bakers.env'), 'A=m\n');
    put(join(h, '.bakers/envs/project/.bakers-bakers.env'), 'A=p\n');
    put(join(h, '.bakers/envs/agent/notes.txt'), 'ignored');
    expect(loadEnvFiles(h)).toEqual({
      [join(h, '.bakers/.bakers.env')]: { A: 'm' },
      [join(h, '.bakers/envs/project/.bakers-bakers.env')]: { A: 'p' },
    });
  });

  it('treats missing files and folders as empty', () => {
    expect(loadEnvFiles(home())).toEqual({});
  });

  it('refuses a layered file group or others can read, naming the fix and no value', () => {
    const h = home();
    const path = join(h, '.bakers/envs/runtime/.bakers-system.env');
    put(path, 'A=sk-leak\n', 0o644);
    let message = '';
    try {
      loadEnvFiles(h);
    } catch (err) {
      message = (err as Error).message;
    }
    expect(message).toContain(`chmod 600 ${path}`);
    expect(message).not.toContain('sk-leak');
  });

  it('names the layered file and line of a bad line, never its value', () => {
    const h = home();
    const path = join(h, '.bakers/envs/agent/.bakers-opus.env');
    put(path, 'A=1\nsk-secret\n');
    let message = '';
    try {
      loadEnvFiles(h);
    } catch (err) {
      message = (err as Error).message;
    }
    expect(message).toContain(`${path}: line 2`);
    expect(message).not.toContain('sk-secret');
  });

  it('lets each level override the one before it, per variable', () => {
    const h = home();
    put(join(h, '.bakers/.bakers.env'), 'A=m\nB=m\nC=m\nD=m\nE=m\n');
    put(
      join(h, '.bakers/envs/project/.bakers-bakers.env'),
      'B=p\nC=p\nD=p\nE=p\n',
    );
    put(join(h, '.bakers/envs/runtime/.bakers-system.env'), 'C=r\nD=r\nE=r\n');
    put(join(h, '.bakers/envs/agent/.bakers-claude.env'), 'D=h\nE=h\n');
    put(join(h, '.bakers/envs/agent/.bakers-opus.env'), 'E=a\n');
    const { values, sources } = layeredEnv(
      key,
      loadEnvFiles(h),
      join(h, '.bakers'),
    );
    expect(values).toEqual({ A: 'm', B: 'p', C: 'r', D: 'h', E: 'a' });
    expect(sources).toEqual({
      A: join(h, '.bakers/.bakers.env'),
      B: join(h, '.bakers/envs/project/.bakers-bakers.env'),
      C: join(h, '.bakers/envs/runtime/.bakers-system.env'),
      D: join(h, '.bakers/envs/agent/.bakers-claude.env'),
      E: join(h, '.bakers/envs/agent/.bakers-opus.env'),
    });
  });

  it('ignores files of another project, runtime, harness or alias', () => {
    const h = home();
    put(join(h, '.bakers/envs/project/.bakers-other.env'), 'P=x\n');
    put(join(h, '.bakers/envs/runtime/.bakers-docker.env'), 'R=x\n');
    put(join(h, '.bakers/envs/agent/.bakers-codex.env'), 'H=x\n');
    put(join(h, '.bakers/envs/agent/.bakers-sonnet.env'), 'S=x\n');
    expect(layeredEnv(key, loadEnvFiles(h), join(h, '.bakers'))).toEqual({
      values: {},
      sources: {},
    });
  });
});

describe('resolveRunEnv', () => {
  const key = {
    project: 'bakers',
    runtime: 'sbx',
    harness: 'claude',
    alias: 'opus',
  };
  const root = '/bakers';
  const machine = '/bakers/.bakers.env';
  const project = '/bakers/envs/project/.bakers-bakers.env';
  const runtime = '/bakers/envs/runtime/.bakers-sbx.env';
  const harness = '/bakers/envs/agent/.bakers-claude.env';
  const alias = '/bakers/envs/agent/.bakers-opus.env';
  type Input = Parameters<typeof resolveRunEnv>[0];
  const rows: Array<
    [string, Partial<Input>, Partial<ReturnType<typeof resolveRunEnv>>]
  > = [
    [
      'the most specific file wins a declared name, which goes to secrets only',
      {
        isolated: true,
        declared: ['KEY'],
        files: {
          [machine]: { KEY: 'm' },
          [project]: { KEY: 'p' },
          [runtime]: { KEY: 'r' },
          [harness]: { KEY: 'h' },
          [alias]: { KEY: 'a' },
        },
      },
      { secrets: { KEY: 'a' }, env: {}, sources: { KEY: alias } },
    ],
    [
      'files of another project, runtime, harness or alias are ignored',
      {
        files: {
          '/bakers/envs/project/.bakers-other.env': { KEY: 'x' },
          '/bakers/envs/runtime/.bakers-docker.env': { KEY: 'x' },
          '/bakers/envs/agent/.bakers-codex.env': { KEY: 'x' },
          '/bakers/envs/agent/.bakers-sonnet.env': { KEY: 'x' },
        },
      },
      { secrets: {}, env: {}, sources: {} },
    ],
    [
      'files below another root are ignored',
      {
        root: '/other',
        files: { [machine]: { KEY: 'm' }, [alias]: { A: 'a' } },
      },
      { secrets: {}, env: {}, sources: {} },
    ],
    [
      'a non-empty shell value wins, declared or not, and an isolated run gets a copy',
      {
        isolated: true,
        declared: ['KEY'],
        files: { [alias]: { KEY: 'a', OPEN: 'a' } },
        shell: { KEY: 's-key', OPEN: 's-open' },
      },
      {
        secrets: { KEY: 's-key' },
        env: { OPEN: 's-open' },
        sources: { KEY: 'shell', OPEN: 'shell' },
      },
    ],
    [
      'a host run inherits the shell values, so env adds none',
      {
        declared: ['KEY'],
        files: { [alias]: { KEY: 'a', OPEN: 'a' } },
        shell: { KEY: 's-key', OPEN: 's-open' },
      },
      {
        secrets: { KEY: 's-key' },
        env: {},
        sources: { KEY: 'shell', OPEN: 'shell' },
      },
    ],
    [
      'an empty shell value does not win',
      {
        declared: ['KEY'],
        files: { [alias]: { KEY: 'a', OPEN: 'a' } },
        shell: { KEY: '', OPEN: '' },
      },
      { secrets: { KEY: 'a' }, env: { KEY: 'a', OPEN: 'a' } },
    ],
    [
      'an undeclared name reaches env, but not one only the machine file sets',
      {
        isolated: true,
        files: { [machine]: { MACHINE: 'm' }, [project]: { OPEN: 'p' } },
      },
      { secrets: {}, env: { OPEN: 'p' }, sources: { OPEN: project } },
    ],
    [
      'an opted-out runtime file yields only the model credential',
      {
        isolated: true,
        declared: ['MODEL', 'KEY'],
        modelAuthNames: ['MODEL'],
        runtimeOptsOutOfEnvFile: true,
        files: {
          [machine]: { KEY: 'm' },
          [runtime]: { MODEL: 'r-model', KEY: 'r', OPEN: 'r' },
        },
      },
      {
        secrets: { MODEL: 'r-model', KEY: 'm' },
        env: {},
        sources: { MODEL: runtime, KEY: machine },
      },
    ],
    [
      "an undeclared name never replaces the run's own value",
      { own: { OPEN: 'own' }, files: { [project]: { OPEN: 'p' } } },
      { env: {}, sources: {} },
    ],
    [
      "a declared file value replaces the run's own value on a host run",
      {
        own: { KEY: 'own' },
        declared: ['KEY'],
        files: { [project]: { KEY: 'p' } },
      },
      { env: { KEY: 'p' }, sources: { KEY: project } },
    ],
    [
      'a declared name set nowhere is unset',
      { declared: ['KEY'] },
      { secrets: {}, env: {}, sources: { KEY: 'unset' } },
    ],
  ];

  it.each(rows)('%s', (_rule, input, expected) => {
    expect(
      resolveRunEnv({
        key,
        root,
        files: {},
        shell: {},
        declared: [],
        runtimeOptsOutOfEnvFile: false,
        modelAuthNames: [],
        ...input,
      }),
    ).toEqual(expect.objectContaining(expected));
  });
});

describe('addon env', () => {
  const home = () => mkdtempSync(join(tmpdir(), 'bakers-addon-env-'));
  const put = (path: string, text: string) => {
    mkdirSync(join(path, '..'), { recursive: true });
    writeFileSync(path, text, { mode: 0o600 });
    chmodSync(path, 0o600);
  };
  const machine = (h: string) => join(h, '.bakers/.bakers.env');
  const project = (h: string) =>
    join(h, '.bakers/envs/project/.bakers-bakers.env');

  it('names the non-empty string values of *_env keys at any depth', () => {
    expect(
      envOptionNames({
        backend: { with: { token_env: 'A' } },
        x_env: 'B',
        list: [{ y_env: 'A' }],
        y: 'C',
        z_env: '',
        n_env: 1,
      }),
    ).toEqual(['A', 'B']);
    expect(envOptionNames(undefined)).toEqual([]);
  });

  it('takes a machine-file value and names the file as its source', () => {
    const h = home();
    put(machine(h), 'BB_X=m\n');
    const env = addonEnv(['BB_X'], 'bakers', loadEnvFiles(h), {}, h);
    expect(env.values).toEqual({ BB_X: 'm' });
    expect(env.sources).toEqual({ BB_X: machine(h) });
  });

  it('lets the project file win over the machine file, ignoring runtime and agent files', () => {
    const h = home();
    put(machine(h), 'BB_X=m\nBB_Y=m\n');
    put(project(h), 'BB_X=p\n');
    put(join(h, '.bakers/envs/runtime/.bakers-system.env'), 'BB_Y=r\n');
    put(join(h, '.bakers/envs/agent/.bakers-claude.env'), 'BB_Y=h\n');
    const env = addonEnv(['BB_X', 'BB_Y'], 'bakers', loadEnvFiles(h), {}, h);
    expect(env.values).toEqual({ BB_X: 'p', BB_Y: 'm' });
    expect(env.sources).toEqual({ BB_X: project(h), BB_Y: machine(h) });
  });

  it('lets a non-empty shell value win over every file, an empty one not', () => {
    const h = home();
    put(machine(h), 'BB_X=m\nBB_Y=m\n');
    put(project(h), 'BB_X=p\n');
    const env = addonEnv(
      ['BB_X', 'BB_Y'],
      'bakers',
      loadEnvFiles(h),
      { BB_X: 's', BB_Y: '' },
      h,
    );
    expect(env.values).toEqual({ BB_X: 's', BB_Y: 'm' });
    expect(env.sources).toEqual({ BB_X: 'shell', BB_Y: machine(h) });
  });

  it('returns only the requested names and leaves an unset one out', () => {
    const h = home();
    put(machine(h), 'BB_X=m\nOTHER=o\n');
    const env = addonEnv(['BB_X', 'BB_GONE'], 'bakers', loadEnvFiles(h), {}, h);
    expect(env.values).toEqual({ BB_X: 'm' });
    expect(env.sources).toEqual({ BB_X: machine(h) });
  });

  it('lists shell, the project file and the machine file as searched', () => {
    expect(addonEnv([], 'bakers', {}, {}, '/h').searched).toEqual([
      'shell',
      '/h/.bakers/envs/project/.bakers-bakers.env',
      '/h/.bakers/.bakers.env',
    ]);
    expect(addonEnv([], 'a/b', {}, {}, '/h').searched).toEqual([
      'shell',
      '/h/.bakers/.bakers.env',
    ]);
  });

  it('defaults to process.env and never writes it', () => {
    const h = home();
    put(machine(h), 'BB_ADDON_ENV_PROBE=m\n');
    const before = { ...process.env };
    const env = addonEnv(
      ['BB_ADDON_ENV_PROBE'],
      'bakers',
      loadEnvFiles(h),
      undefined,
      h,
    );
    expect(env.values).toEqual({ BB_ADDON_ENV_PROBE: 'm' });
    expect(process.env).toEqual(before);
  });
});

describe('addonEnvSources', () => {
  it('names per addon each variable source, unset when missing, never a value', () => {
    const h = mkdtempSync(join(tmpdir(), 'bakers-addon-sources-'));
    const machine = join(h, '.bakers/.bakers.env');
    mkdirSync(join(machine, '..'), { recursive: true });
    writeFileSync(machine, 'BB_X=sk-value\n', { mode: 0o600 });
    chmodSync(machine, 0o600);
    const report = addonEnvSources(
      { forge: ['BB_X', 'BB_GONE'], other: ['BB_S'] },
      'bakers',
      loadEnvFiles(h),
      { BB_S: 'sk-shell' },
      h,
    );
    expect(report).toEqual({
      forge: { BB_X: machine, BB_GONE: 'unset' },
      other: { BB_S: 'shell' },
    });
    expect(JSON.stringify(report)).not.toContain('sk-');
  });
});
