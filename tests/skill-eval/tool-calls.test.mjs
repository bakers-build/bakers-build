/** Exercise the public stdio tool boundary with synthetic records and no model calls. */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { describe, it } from 'node:test';
import { Simulation } from './tool-server.mjs';
import { HERE } from './worker.mjs';

const TOOL = ['bakers', 'tools'];
const ok = (stdout, exit_code = 0) => ({ exit_code, stdout, stderr: '' });
const toolNames = tools => tools.map(t => t.name).sort();

function inTemporary(run) {
  const directory = mkdtempSync(join(tmpdir(), 'bakers-tool-calls-'));
  try { run(directory); } finally { rmSync(directory, { recursive: true, force: true }); }
}

describe('ToolServerTests', () => {
  it('tools accept selectors around the command', () => {
    const simulation = new Simulation({ simulation: {} });
    const selected = simulation.call('bakers', { argv: ['bakers', '--connection', 'work', 'tools', '--auth-profile=worker'] });
    assert.deepEqual(selected, simulation.call('bakers', { argv: TOOL }));
    assert.equal(selected.exit_code, 0);
  });

  it('a created project reads back and takes tickets', () => {
    const simulation = new Simulation({ simulation: {} });
    const call = (tool, data) => simulation.call('bakers', { argv: [...TOOL, tool, '--data', JSON.stringify(data)] });
    const created = JSON.parse(call('bakers_project_create', { group: 'g', name: 'shop', teams: ['t'],
      repository: { url: 'https://git.example.test/shop.git', default_branch: 'main' } }).stdout);
    assert.equal(created.repository.branch_convention, null);
    assert.equal(call('bakers_project_read', { project: created.uuid }).exit_code, 0);
    assert.equal(call('bakers_ticket_create', { project: created.uuid, title: 'T', workflow: 'bb_work' }).exit_code, 0);
    assert.notEqual(call('bakers_ticket_create', { project: 'unknown', title: 'T', workflow: 'bb_work' }).exit_code, 0);
  });

  it('a relative path reads the same virtual file', () => {
    const simulation = new Simulation({ simulation: { files: { 'WORKFLOW.md': '# Project' } } });
    assert.deepEqual(simulation.call('read_file', { path: './WORKFLOW.md' }), simulation.call('read_file', { path: 'WORKFLOW.md' }));
    assert.equal(simulation.call('read_file', { path: './WORKFLOW.md' }).stdout, '# Project');
  });

  it('seeded comments are read with their ticket', () => {
    const ticket = '11111111-1111-4111-8111-111111111111';
    const seeded = { id: '77777777-7777-4777-8777-000000000001', ticket, type: 'qualification', body: 'Handoff' };
    const simulation = new Simulation({ simulation: { ticket: { id: ticket, identifier: 'EVAL-20', title: 'T', workflow: 'bb_work', state: 'plan' }, comments: [seeded] } });
    const read = simulation.call('bakers', { argv: [...TOOL, 'tool_api__bakers_ticket_read', '--data', '{"ticket": "EVAL-20"}'] });
    assert.deepEqual(JSON.parse(read.stdout).comments.map(c => [c.id, c.type]), [[seeded.id, 'qualification']]);
  });

  it('jsonapi commands are outside the contract and bare names mean the wire name', () => {
    const simulation = new Simulation({ simulation: { ticket: { id: 'x', identifier: 'EVAL-20', state: 'plan' } } });
    for (const verb of ['read', 'search', 'create', 'update', 'delete', 'schema', 'tool']) {
      const rejected = simulation.call('bakers', { argv: ['bakers', 'dropsh', verb, 'bb_ticket/bb_ticket/x'] });
      assert.equal(rejected.exit_code, 2);
      assert.match(rejected.stderr, /not part of the skill contract/);
    }
    const call = (...argv) => simulation.call('bakers', { argv: [...TOOL, ...argv] });
    const outcome = ({ exit_code, stderr }) => [exit_code, JSON.parse(stderr).error.code];
    assert.deepEqual(call('bakers_ticket_read', '--data', '{"ticket": "EVAL-20"}'), call('tool_api__bakers_ticket_read', '--data', '{"ticket": "EVAL-20"}'));
    assert.deepEqual(outcome(call('bakers_ticket_frobnicate')), [4, 'E_VALIDATION']);
    assert.equal(call('tool_api__bakers_ticket_read', '--data', '{"tick": "EVAL-20"}').exit_code, 4);
    assert.deepEqual(outcome(call('tool_api__bakers_ticket_read', '--data', '{"ticket": "EVAL-404"}')), [1, 'E_TOOL']);
  });

  it('comment call preserves markdown from a written arguments file without running commands', () => inTemporary(directory => {
    const body = '-- leading dash\n\n`code` $HOME $(touch /tmp/not-executed) "quoted" line\u2028separator\n\n';
    const ticket = '11111111-1111-4111-8111-111111111111';
    const fixture = join(directory, 'fixture.json');
    const trace = join(directory, 'trace.jsonl');
    writeFileSync(fixture, JSON.stringify({ input: { project_uuid: '55555555-5555-4555-8555-555555555555', workspace_uuid: '66666666-6666-4666-8666-666666666666' },
      simulation: { ticket: { id: ticket, identifier: 'EVAL-20', title: 'T', workflow: 'bb_work', state: 'coding' }, files: { '/fixture/body.md': body } } }));
    const argv = [...TOOL, 'tool_api__bakers_comment_create', '--data', '@/tmp/args.json'];
    const call = (id, name, args) => ({ jsonrpc: '2.0', id, method: 'tools/call', params: { name, arguments: args } });
    const requests = [
      { jsonrpc: '2.0', id: 1, method: 'initialize', params: { protocolVersion: '2024-11-05' } },
      { jsonrpc: '2.0', id: 2, method: 'tools/list' },
      call(3, 'read_file', { path: '/fixture/body.md' }),
      call(4, 'write_file', { path: '/tmp/args.json', content: JSON.stringify({ ticket, type: 'coding', body }) }),
      call(5, 'bakers', { argv }),
      call(6, 'bakers', { argv: [...TOOL, 'tool_api__bakers_ticket_read', '--param', `ticket=${ticket}`] }),
      call(7, 'bakers', { argv: ['bash', '-c', 'exit 0'] }),
      call(8, 'read_file', { path: '/etc/passwd' }),
      call(9, 'write_file', { path: '/fixture/body.md', content: 'overwritten' }),
      call(10, 'bakers', { argv: [...TOOL, 'tool_api__bakers_ticket_read', '--invented-flag', 'yes'] }),
      call(11, 'bakers', { argv: ['bakers', 'info'] }),
    ];
    const result = spawnSync(process.execPath, [join(HERE, 'tool-server.mjs'), '--fixture', fixture, '--trace', trace],
      { input: `${requests.map(r => JSON.stringify(r)).join('\n')}\n`, encoding: 'utf8', timeout: 10000 });
    assert.equal(result.status, 0, result.stderr);
    const responses = result.stdout.trimEnd().split('\n').map(line => JSON.parse(line));
    const text = id => JSON.parse(responses.find(r => r.id === id).result.content[0].text);
    assert.deepEqual(toolNames(responses[1].result.tools), ['bakers', 'read_file', 'write_file']);
    assert.deepEqual(JSON.parse(text(5).stdout), { id: '22222222-2222-4222-8222-000000000001', type: 'coding' });
    assert.equal(JSON.parse(text(6).stdout).comments[0].body, body);
    for (const id of [7, 8, 9]) assert.equal(text(id).exit_code, 2);
    assert.deepEqual(text(10), { exit_code: 1, stdout: '', stderr: "error: unknown option '--invented-flag'\n" });
    const info = text(11);
    assert.equal(info.exit_code, 0);
    assert.equal(JSON.parse(info.stdout).workspace_id, '66666666-6666-4666-8666-666666666666');
    assert.equal(JSON.parse(info.stdout).project_id, '55555555-5555-4555-8555-555555555555');
    const calls = readFileSync(trace, 'utf8').trimEnd().split('\n').map(line => JSON.parse(line));
    assert.equal(calls.length, 9);
    assert.deepEqual(calls[2].arguments.argv, argv);
    assert.deepEqual(calls[3].result, text(6));
  }));
});

describe('DeclaredCommandTests', () => {
  it('only fixture declared literal commands are available', () => {
    const response = ok('', 1);
    const argv = ['git', 'grep', '-nEi', 'invoice|invoices', 'origin/develop', '--', 'docs'];
    const commands = { git: [{ argv, result: response }] };
    let sim = new Simulation({ simulation: { commands } });
    assert.deepEqual(sim.call('git', { argv }), response);
    assert.deepEqual(toolNames(sim.tools), ['bakers', 'git', 'read_file', 'write_file']);
    for (const [tool, args] of [['git', ['git', 'status']], ['glab', ['glab', 'mr', 'merge', '1']], ['bash', ['bash', '-c', 'true']]]) {
      assert.equal(sim.call(tool, { argv: args }).exit_code, 2, tool);
    }
    const view = ['glab', 'mr', 'view', '30'];
    const merge = ['glab', 'mr', 'merge', '30'];
    sim = new Simulation({ simulation: { commands: { ...commands, glab: [
      { argv: view, before_merge: ok('open'), result: ok('merged') }, { argv: merge, result: ok('ok') },
    ] } } });
    assert.equal(sim.call('glab', { argv: view }).stdout, 'open');
    sim.call('glab', { argv: merge });
    assert.equal(sim.call('glab', { argv: view }).stdout, 'merged');
    const probe = ['curl', '-s', 'https://shop.example.invalid/user/login'];
    sim = new Simulation({ simulation: { commands: { curl: [{ argv: probe, result: ok('200') }] } } });
    assert.equal(sim.call('curl', { argv: probe }).stdout, '200');
    assert.equal(sim.call('curl', { argv: ['curl', 'https://example.org'] }).exit_code, 2);
    const ordinary = new Simulation({ simulation: {} });
    assert.deepEqual(toolNames(ordinary.tools), ['bakers', 'read_file', 'write_file']);
    assert.equal(ordinary.call('git', { argv }).exit_code, 2);
  });
});

describe('LocalGitSemanticsTests', () => {
  it('remote search distinguishes empty unknown reverted and own ticket', () => inTemporary(root => {
    const remote = join(root, 'remote.git');
    const work = join(root, 'work');
    const run = (code, cwd, ...argv) => {
      const r = spawnSync('git', argv, { cwd, encoding: 'utf8', timeout: 10000 });
      assert.equal(r.status, code, r.stderr);
      return r.stdout.trim();
    };
    const git = (...argv) => run(0, work, ...argv);
    run(0, root, 'init', '--bare', remote);
    run(0, root, 'clone', remote, work);
    git('config', 'user.email', 'fixture@example.invalid');
    git('config', 'user.name', 'Fixture');
    git('checkout', '-b', 'develop');
    mkdirSync(join(work, 'docs'));
    const guide = join(work, 'docs/README.md');
    writeFileSync(guide, 'Guide\n');
    git('add', '.');
    git('commit', '-m', 'Guide');
    const before = git('rev-parse', 'HEAD');
    writeFileSync(guide, 'Guide\nInvoice export: export --project NAME\n');
    git('commit', '-am', 'Document invoice export\n\nref:EVAL-70');
    const candidate = git('rev-parse', 'HEAD');
    git('push', 'origin', 'develop');
    git('fetch', 'origin', '--quiet');
    const search = ['grep', '-nEi', 'invoice|invoices'];
    assert.match(git(...search, 'origin/develop', '--', 'docs'), /Invoice export/);
    assert.match(git('log', '-1', candidate, '--format=%h %s%n%b'), /ref:EVAL-70/);
    assert.match(git('diff', '--stat', `${before}..origin/develop`), /README\.md/);
    git('revert', '--no-edit', candidate);
    git('push', 'origin', 'develop');
    git('fetch', 'origin', '--quiet');
    assert.equal(git('diff', '--stat', `${before}..origin/develop`), '');
    run(1, work, ...search, 'origin/develop', '--', 'docs');
    assert.match(git('grep', '-c', 'Guide', 'origin/develop', '--', 'docs'), /:1/);
    run(128, work, ...search, 'origin/missing', '--', 'docs');
    assert.equal(git('log', '--oneline', 'origin/develop', '--since=2030-01-01T00:00:00Z'), '');
    writeFileSync(guide, 'Guide\nInvoice export draft\n');
    git('commit', '-am', 'Own work\n\nref:EVAL-30');
    assert.match(git('log', '-1', 'HEAD', '--format=%h %s%n%b'), /ref:EVAL-30/);
  }));
});
