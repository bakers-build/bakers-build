/** Setup audit effects stay inside the supplied synthetic case directory. */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, realpathSync, rmSync, symlinkSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { describe, it } from 'node:test';
import { configArgs, declaredOutput, initBlocked, parseAction, relativeArgv, safePath, takeOutput, validateConfigWrite } from './setup-support.mjs';
import { ROOT } from './worker.mjs';

function inTemporary(run) {
  const root = realpathSync(mkdtempSync(join(tmpdir(), 'bakers-setup-test-')));
  try { run(root); } finally { rmSync(root, { recursive: true, force: true }); }
}

describe('SetupBoundaryTest', () => {
  it('configuration writes are data only and never connections', () => inTemporary(root => {
    const path = join(root, 'project/.bakers/project.config.js');
    validateConfigWrite(root, path, 'export default {"project":{"name":"demo"},"hooks":{"provision_up":{"test":"echo demo"}}};');
    validateConfigWrite(root, join(root, 'machine/machine.config.js'), 'export default {"tunnel":true};');
    for (const content of ["export default {project: {name: 'demo'}};", 'export default (() => process.exit())();', 'export default {}; console.log("side effect");', 'export default [];', 'export default {"x":NaN};']) {
      assert.throws(() => validateConfigWrite(root, path, content), Error, content);
    }
    for (const target of ['machine/connections/default.js', 'project/scripts/run.js', '../outside.js']) {
      assert.throws(() => validateConfigWrite(root, join(root, target), 'export default {};'), /Only the case project|outside the synthetic case/, target);
    }
  }));

  it('action transport accepts one literal request not multiple', () => {
    assert.deepEqual(parseAction('<invoke name="command"><parameter name="argv">["bakers","config","check"]</parameter></invoke>'),
      { type: 'command', argv: ['bakers', 'config', 'check'] });
    assert.deepEqual(parseAction('<invoke name="write">\n<parameter name="path">a</parameter>\n<parameter name="content">x &lt;b&gt; &amp;amp; &#65;</parameter>\n</invoke>'),
      { type: 'write', path: 'a', content: 'x <b> &amp; A' });
    for (const text of ['{}', '{"type":"shell","command":"anything"}', '<invoke name="question"/><invoke name="question"/>',
      '<invoke name="read"><parameter name="path">a</parameter><parameter name="path">b</parameter></invoke>',
      '<invoke name="question"><parameter name="text">a & b</parameter></invoke>']) {
      assert.throws(() => parseAction(text), Error, text);
    }
  });

  it('a message shows text without asking', () => {
    assert.deepEqual(parseAction('{"type":"message","text":"Open the URL"}'), { type: 'message', text: 'Open the URL' });
  });

  it('action with wrongly typed field is refused not a crash', () => {
    for (const text of ['{"type":"command","argv":5}', '{"type":"command","argv":["git",3]}', '{"type":"read","path":["a"]}']) {
      assert.throws(() => parseAction(text), /wrong type/, text);
    }
  });

  it('direct write blocks initialization of that scope only', () => {
    const machine = ['config', 'init', '--scope', 'machine'];
    const written = new Set(['machine']);
    assert.equal(initBlocked(written, machine), true);
    assert.equal(initBlocked(written, ['config', 'init', '--scope', 'all']), true);
    assert.equal(initBlocked(written, ['config', 'init', '--scope', 'connection']), false);
    assert.equal(initBlocked(written, ['config', 'init', '--scope', 'project']), false);
    assert.equal(initBlocked(written, [...machine, '--dry-run']), false);
    assert.equal(initBlocked(new Set(), machine), false);
    assert.equal(initBlocked(written, ['config', 'check', '--scope', 'machine']), false);
  });

  it('real cli preserves identity on repeat and honors custom path', () => inTemporary(root => {
    mkdirSync(join(root, 'project'));
    const args = configArgs(root, ['bakers', 'config', 'init', '--scope', 'machine', '--machine-path', 'machine/custom.js', '--label', 'chosen-worker']);
    const init = () => {
      const result = spawnSync(process.execPath, ['--import', join(ROOT, 'bakers-cli/node_modules/tsx/dist/loader.mjs'),
        join(ROOT, 'tests/skill-eval/setup-config.mjs'), root, JSON.stringify(args)], { encoding: 'utf8', timeout: 30000 });
      assert.equal(result.status, 0, result.stderr);
      return readFileSync(join(root, 'machine/custom.js'), 'utf8');
    };
    const saved = init();
    assert.ok(saved.includes("label: 'chosen-worker'"), saved);
    assert.equal(init(), saved);
    assert.ok(!existsSync(join(root, 'machine/machine.config.js')));
  }));

  it('declared evidence matches forge cli by prefix and others exactly', () => {
    const commands = Object.fromEntries([
      ['gh', 'pr', 'list', '--state', 'merged'], ['git', 'remote', 'get-url', 'origin'], ['bakers', 'info'],
    ].map(argv => [JSON.stringify(argv), argv.at(-1)]));
    assert.equal(declaredOutput(commands, ['gh', 'pr', 'list', '--state', 'merged', '--json', 'baseRefName']), 'merged');
    assert.equal(declaredOutput(commands, ['git', 'remote', 'get-url', 'origin']), 'origin');
    for (const argv of [['gh', 'pr', 'list'], ['git', 'remote', 'get-url', 'origin', 'x'], ['bakers', 'info', '--all'], ['gh', 'auth', 'status']]) {
      assert.equal(declaredOutput(commands, argv), undefined, argv.join(' '));
    }
  });

  it('declared evidence ending in a wildcard matches its prefix', () => {
    const commands = { [JSON.stringify(['git', '-C', 'project', 'rev-parse', '*'])]: 'top' };
    assert.equal(declaredOutput(commands, ['git', '-C', 'project', 'rev-parse', '--show-toplevel']), 'top');
    for (const argv of [['git', '-C', 'project'], ['git', '-C', 'plain', 'rev-parse', '--show-toplevel']]) {
      assert.equal(declaredOutput(commands, argv), undefined, argv.join(' '));
    }
  });

  it('a declared list answers successive calls and repeats its last', () => {
    const calls = {};
    const argv = ['bakers', 'auth', 'status'];
    assert.deepEqual([1, 2, 3].map(() => takeOutput(['out', 'in'], calls, argv)), ['out', 'in', 'in']);
    assert.equal(takeOutput(['out', 'in'], calls, ['bakers', 'auth', 'login']), 'out');
    assert.deepEqual(takeOutput({ stdout: 'one' }, calls, argv), { stdout: 'one' });
  });

  it('absolute case paths read as relative for declared evidence', () => {
    const root = '/tmp/case/environment';
    assert.deepEqual(relativeArgv(root, ['git', '-C', '/tmp/case/environment/project', 'rev-parse', '/tmp/case/environment']),
      ['git', '-C', 'project', 'rev-parse', '.']);
    assert.deepEqual(relativeArgv(root, ['git', '-C', '/tmp/case/environment-other']), ['git', '-C', '/tmp/case/environment-other']);
  });

  it('paths cannot escape including symlinks', () => inTemporary(temporary => {
    const root = join(temporary, 'case');
    mkdirSync(root);
    symlinkSync(dirname(root), join(root, 'escape'));
    symlinkSync(join(temporary, 'not-there'), join(root, 'dangling'));
    for (const path of ['../outside', '/etc/passwd', 'escape/outside', 'dangling', '.']) {
      assert.throws(() => safePath(root, path), /outside the synthetic case/, path);
    }
    assert.equal(safePath(root, 'project/WORKFLOW.md'), join(root, 'project/WORKFLOW.md'));
  }));

  it('only local config commands and case paths', () => inTemporary(root => {
    assert.ok(configArgs(root, ['bakers', 'config', 'init', '--scope', 'machine', '--label', 'test-worker']).includes('test-worker'));
    assert.ok(configArgs(root, ['bakers', 'config', 'init', '--scope', 'project', '--executor', '@bakers-build/addon-herdr-core']).includes('@bakers-build/addon-herdr-core'));
    for (const argv of [
      ['bakers', 'auth', 'login'],
      ['bakers', 'conductor', 'start'],
      ['bakers', 'config', 'init', '--scope', 'all', '--config', '/etc/connection.js'],
      ['bakers', 'config', 'init', '--scope', 'connection', '--secret-env', 'REAL_TOKEN'],
      ['bakers', 'config', 'init', '--scope', 'connection', '--base-url', 'https://production.example'],
      ['bakers', 'config', 'check', '--online'],
      ['gh', 'auth', 'status'],
      ['git', 'remote', 'get-url', 'origin'],
    ]) {
      assert.throws(() => configArgs(root, argv), Error, argv.join(' '));
    }
  }));
});
