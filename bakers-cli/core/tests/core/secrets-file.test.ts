import { chmodSync, mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import {
  envLayerPaths,
  envsDir,
  layeredEnv,
  loadEnvFiles,
  loadSecretsFile,
  parseSecretsFile,
  pickSecrets,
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
    expect(envLayerPaths(key, '/h')).toEqual([
      '/h/.bakers/.bakers.env',
      '/h/.bakers/envs/project/.bakers-bakers.env',
      '/h/.bakers/envs/runtime/.bakers-system.env',
      '/h/.bakers/envs/agent/.bakers-claude.env',
      '/h/.bakers/envs/agent/.bakers-opus.env',
    ]);
  });

  it('lists an alias equal to its harness once', () => {
    expect(envLayerPaths({ ...key, alias: 'claude' }, '/h')).toEqual([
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
        '/h',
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
    const { values, sources } = layeredEnv(key, loadEnvFiles(h), h);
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
    expect(layeredEnv(key, loadEnvFiles(h), h)).toEqual({
      values: {},
      sources: {},
    });
  });
});
