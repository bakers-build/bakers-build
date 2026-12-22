import {
  mkdirSync,
  mkdtempSync,
  realpathSync,
  rmSync,
  symlinkSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import {
  type MountPlan,
  MountPlanError,
  validateMountPlan,
} from '../../src/core/mount-plan.js';

let root: string;
const at = (path: string) => join(root, path);

beforeEach(() => {
  root = realpathSync(mkdtempSync(join(tmpdir(), 'bb-mount-plan-')));
  for (const path of [
    'operator/data',
    'tree/.git',
    'tree/inner.git',
    'state/run',
    'cli/sub',
    'run.git',
    'objects',
    'tools',
    'read',
    'write',
    'login',
    'co:lon',
    'parent/read',
  ])
    mkdirSync(at(path), { recursive: true });
  // Aliases: every rule looks at the real path.
  symlinkSync(at('run.git'), at('git-alias'));
  symlinkSync(at('operator'), at('home-alias'));
  symlinkSync(at('tree/inner.git'), at('inner-alias'));
  symlinkSync(at('tree'), at('tree-alias'));
});
afterEach(() => rmSync(root, { recursive: true, force: true }));

const plan = (over: Partial<MountPlan> = {}): MountPlan => ({
  workspace: at('tree'),
  home: at('state/run'),
  privateState: at('state'),
  cliRoot: at('cli'),
  gitDir: at('run.git'),
  sharedObjects: at('objects'),
  mounts: [at('tools')],
  readPaths: [at('read')],
  writePaths: [at('write')],
  binds: [{ source: at('login'), target: at('state/run/login') }],
  hostHome: at('operator'),
  ...over,
});
const refusal = (over: Partial<MountPlan>) => {
  try {
    validateMountPlan(plan(over));
  } catch (err) {
    return err as MountPlanError;
  }
  throw new Error('the plan was accepted');
};

it('returns the paths of a valid plan as given and in mount order', () => {
  // An alias keeps its spelling.
  symlinkSync(at('read'), at('read-alias'));
  expect(
    validateMountPlan(
      plan({
        toolPaths: ['/usr'],
        readPaths: [at('read-alias'), at('parent/read')],
      }),
    ),
  ).toEqual({
    ro: [
      '/usr',
      at('cli'),
      at('objects'),
      at('tools'),
      at('read-alias'),
      at('parent/read'),
    ],
    rw: [at('tree'), at('state/run'), at('write')],
    binds: [{ source: at('login'), target: at('state/run/login') }],
  });
});

it('needs neither a run Git directory nor any extra path', () => {
  expect(
    validateMountPlan({
      workspace: at('tree'),
      home: at('state/run'),
      privateState: at('state'),
      cliRoot: at('cli'),
    }),
  ).toEqual({ ro: [at('cli')], rw: [at('tree'), at('state/run')], binds: [] });
});

it('checks a tool path but does not protect it from writes', () => {
  const toolPaths = [at('write')];
  expect(validateMountPlan(plan({ toolPaths })).rw).toContain(at('write'));
});

describe('refuses', () => {
  const bind =
    (source: string, target = 'state/run/login') =>
    () => ({
      binds: [{ source: at(source), target: at(target) }],
    });
  const write = (path: string) => () => ({ writePaths: [at(path)] });

  it.each<[string, string, () => Partial<MountPlan>, () => string]>([
    // 1. relative, missing or `:`-containing
    [
      'a relative path',
      'InvalidPath',
      () => ({ readPaths: ['relative'] }),
      () => 'relative',
    ],
    ['a missing path', 'InvalidPath', write('gone'), () => at('gone')],
    ['a colon', 'InvalidPath', write('co:lon'), () => at('co:lon')],
    [
      'a colon in the workspace',
      'InvalidPath',
      () => ({ workspace: at('co:lon') }),
      () => at('co:lon'),
    ],
    [
      'a missing configured mount',
      'InvalidPath',
      () => ({ mounts: [at('gone')] }),
      () => at('gone'),
    ],
    [
      'a missing tool path',
      'InvalidPath',
      () => ({ toolPaths: [at('gone')] }),
      () => at('gone'),
    ],
    ['a missing bind source', 'InvalidPath', bind('gone'), () => at('gone')],
    [
      'a colon in a bind target',
      'InvalidPath',
      bind('login', 'state/run/a:b'),
      () => at('state/run/a:b'),
    ],
    // 2. broad
    ['the root', 'BroadPath', () => ({ readPaths: ['/'] }), () => '/'],
    [
      'the host home',
      'BroadPath',
      () => ({ mounts: [at('operator')] }),
      () => at('operator'),
    ],
    ['a parent of the host home', 'BroadPath', write('.'), () => at('.')],
    [
      'an alias of the host home',
      'BroadPath',
      () => ({ readPaths: [at('home-alias')] }),
      () => at('home-alias'),
    ],
    [
      'the directory that holds a linked host home',
      'BroadPath',
      () => {
        symlinkSync(at('operator'), at('parent/home'));
        return { hostHome: at('parent/home'), readPaths: [at('parent')] };
      },
      () => at('parent'),
    ],
    [
      'the host home as a tool path',
      'BroadPath',
      () => ({ toolPaths: [at('operator')] }),
      () => at('operator'),
    ],
    // 3. bind target
    [
      'a bind target outside the run home',
      'BindTargetOutsideHome',
      bind('login', 'tree/login'),
      () => at('tree/login'),
    ],
    [
      'a bind target that climbs out of the run home',
      'BindTargetOutsideHome',
      () => ({
        binds: [{ source: at('login'), target: `${at('state/run')}/../other` }],
      }),
      () => `${at('state/run')}/../other`,
    ],
    // 4. protected
    [
      'writes to the run Git directory',
      'ProtectedPath',
      write('run.git'),
      () => at('run.git'),
    ],
    [
      'writes to an alias of the run Git directory',
      'ProtectedPath',
      write('git-alias'),
      () => at('git-alias'),
    ],
    [
      'writes to the shared objects',
      'ProtectedPath',
      write('objects'),
      () => at('objects'),
    ],
    [
      'writes to the .git of the workspace',
      'ProtectedPath',
      write('tree/.git'),
      () => at('tree/.git'),
    ],
    [
      'writes to private state',
      'ProtectedPath',
      write('state'),
      () => at('state'),
    ],
    [
      'writes inside the CLI build',
      'ProtectedPath',
      write('cli/sub'),
      () => at('cli/sub'),
    ],
    [
      'writes to a directory that contains a read path',
      'ProtectedPath',
      () => ({
        readPaths: [at('parent/read')],
        writePaths: [at('parent')],
      }),
      () => at('parent'),
    ],
    [
      'writes to a configured mount',
      'ProtectedPath',
      write('tools'),
      () => at('tools'),
    ],
    [
      'a bind from a protected path',
      'ProtectedPath',
      bind('git-alias'),
      () => at('git-alias'),
    ],
    [
      'writes around a .git that does not exist yet, through a linked workspace',
      'ProtectedPath',
      () => {
        rmSync(at('tree/.git'), { recursive: true });
        return { workspace: at('tree-alias'), writePaths: [at('tree')] };
      },
      () => at('tree'),
    ],
    // 5. and 6. inside the workspace
    [
      'a run Git directory inside the workspace',
      'GitDirInWorkspace',
      () => ({ gitDir: at('inner-alias') }),
      () => at('inner-alias'),
    ],
    [
      'private state inside the workspace',
      'PrivateStateInWorkspace',
      () => {
        mkdirSync(at('tree/state/run'), { recursive: true });
        return {
          privateState: at('tree/state'),
          home: at('tree/state/run'),
          binds: [],
        };
      },
      () => at('tree/state'),
    ],
  ])('%s', (_what, rule, over, path) => {
    const err = refusal(over());
    expect(err).toBeInstanceOf(MountPlanError);
    expect(err.name).toBe(rule);
    expect(err.message).toContain(path());
  });
});
