/** Protect the harness's isolation and fail-closed verdict handling, without model calls. */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { delimiter, join } from 'node:path';
import { describe, it } from 'node:test';
import { command, HERE, parseGrade, readStream } from './worker.mjs';

const FIXTURE_TOOLS = ['mcp__fixture__bakers', 'mcp__fixture__read_file', 'mcp__fixture__write_file'];
const CONNECTED = [{ name: 'fixture', status: 'connected' }];

function stream({ tools = [], blocks = [], servers = [], model = 'test-model', isError = false, result = 'artifact' } = {}) {
  return [
    { type: 'system', subtype: 'init', tools, mcp_servers: servers,
      skills: [], permissionMode: 'dontAsk', model, claude_code_version: 'test-version' },
    { type: 'assistant', message: { content: blocks } },
    { type: 'result', subtype: 'success', is_error: isError, result },
  ].map(event => JSON.stringify(event)).join('\n');
}

/** Run the bridge with `script` as the `claude` on PATH, on a maintained fixture. */
function generate(script, fixture, inspect) {
  const directory = mkdtempSync(join(tmpdir(), 'bakers-runner-test-'));
  try {
    writeFileSync(join(directory, 'claude'), `#!${process.execPath}\n${script}\n`, { mode: 0o755 });
    const output = join(directory, 'attempt');
    mkdirSync(output);
    const result = spawnSync(process.execPath, [join(HERE, 'skill-worker.mjs'), 'generate',
      '--input', join(HERE, 'fixtures', fixture), '--output', output],
    { encoding: 'utf8', env: { ...process.env, PATH: `${directory}${delimiter}${process.env.PATH}` } });
    inspect(result, JSON.parse(readFileSync(join(output, 'generation.json'), 'utf8')), output);
  } finally {
    rmSync(directory, { recursive: true, force: true });
  }
}

describe('RunnerTests', () => {
  it('worker has no tools or discovered customizations', () => {
    const args = command('system');
    for (const flag of ['--tools', '--setting-sources']) assert.equal(args[args.indexOf(flag) + 1], '');
    for (const flag of ['--tools', '--setting-sources', '--safe-mode', '--strict-mcp-config', '--no-session-persistence']) assert.ok(args.includes(flag), flag);
  });

  it('rejects tool availability and calls', () => {
    assert.equal(readStream(stream())[0], 'artifact');
    assert.throws(() => readStream(stream({ tools: ['Bash'] })), /unexpected tools/);
    assert.throws(() => readStream(stream({ blocks: [{ type: 'tool_use' }] })), /Unexpected tool use/);
    assert.throws(() => readStream(''), /unexpected tools/);
  });

  it('rubric requires complete unique boolean checks', () => {
    const criteria = [{ id: 'actor' }, { id: 'mode' }];
    const good = criteria.map(({ id }) => ({ id, met: true, reason: 'observed', quote: 'actor' }));
    const grade = checks => parseGrade(JSON.stringify({ checks }), criteria, 'actor');
    assert.deepEqual(grade(good), good);
    assert.throws(() => grade(good.slice(0, 1)), /exactly once/);
    assert.throws(() => grade([good[0], good[0]]), /exactly once/);
    assert.throws(() => grade([{ ...good[0], met: 'true' }, good[1]]), /Malformed/);
    assert.throws(() => grade([{ ...good[0], reason: [] }, good[1]]), /Malformed/);
    assert.throws(() => grade([{ ...good[0], quote: 'invented' }, good[1]]), /exact excerpt/);
  });

  it('missing model and provider errors are execution errors', () => {
    assert.throws(() => readStream(stream({ model: null })), /did not report model/);
    assert.throws(() => readStream(stream({ isError: true })), /successful final result/);
    assert.throws(() => readStream(stream({ result: '' })), /no artifact/);
    assert.throws(() => readStream('{malformed'), SyntaxError);
  });

  it('tool mode requires exact server tools and independent call trace', () => {
    const call = { type: 'tool_use', id: 'call-1', name: 'mcp__fixture__bakers', input: { argv: ['bakers', 'tools', 'tool_api__bakers_ticket_read', '--data', '@/args.json'] } };
    const raw = (changes = {}) => stream({ tools: FIXTURE_TOOLS, servers: CONNECTED, blocks: [call], ...changes });
    const toolTrace = [{ tool: 'bakers', arguments: call.input, result: { exit_code: 0 } }];
    assert.equal(readStream(raw(), { toolTrace })[0], 'artifact');
    assert.equal(readStream(raw({ servers: [{ ...CONNECTED[0], source: 'dynamic' }] }), { toolTrace })[0], 'artifact');
    for (const changed of [[], [{ ...toolTrace[0], arguments: { argv: ['wrong'] } }]]) {
      assert.throws(() => readStream(raw(), { toolTrace: changed }), /independently recorded/);
    }
    assert.throws(() => readStream(raw({ tools: [FIXTURE_TOOLS[0], 'Bash', FIXTURE_TOOLS[2]] }), { toolTrace }), /unexpected tools/);
  });

  it('optional tools are bound to the selected fixture', () => {
    const fixture = { simulation: { commands: { git: [] } } };
    const raw = name => stream({ tools: [...FIXTURE_TOOLS, name], servers: CONNECTED });
    const git = raw('mcp__fixture__git');
    assert.equal(readStream(git, { toolTrace: [], fixture })[0], 'artifact');
    assert.throws(() => readStream(git, { toolTrace: [] }), /unexpected tools/);
    assert.throws(() => readStream(raw('Bash'), { toolTrace: [], fixture }), /unexpected tools/);
    assert.throws(() => readStream(git, { toolTrace: [], fixture: { simulation: { commands: { bash: [] } } } }), /Only fixture git\/glab\/curl/);
  });

  it('generation records measured worker duration', () => {
    generate(`setTimeout(() => console.log(${JSON.stringify(stream())}), 50)`, 'missing-account.json', (result, record) => {
      assert.equal(result.status, 0, result.stderr);
      assert.ok(Number.isInteger(record.worker.elapsed_ms));
      assert.ok(record.worker.elapsed_ms >= 50, String(record.worker.elapsed_ms));
    });
  });

  it('generation snapshot can start the fixture server', () => {
    const script = `const args = process.argv
const server = JSON.parse(args[args.indexOf('--mcp-config') + 1]).mcpServers.fixture
const run = require('node:child_process').spawnSync(server.command, server.args, { input: '', encoding: 'utf8' })
if (run.status) { console.error(run.stderr); process.exit(run.status) }
console.log(${JSON.stringify(stream({ tools: FIXTURE_TOOLS, servers: CONNECTED }))})`;
    generate(script, 'publish-comment-calls.json', (result, record, output) => {
      assert.equal(result.status, 0, JSON.stringify(record));
      assert.ok(existsSync(join(output, 'worker/tool-trace.jsonl')), 'the copied server started');
    });
  });

  it('bridge retains provider failure as execution error', () => {
    generate(`console.log(${JSON.stringify(stream({ isError: true }))})`, 'run-outtake-coding.json', (result, record, output) => {
      assert.equal(result.status, 2, result.stderr);
      assert.equal(record.status, 'error');
      assert.match(record.error, /successful final result/);
      assert.ok(existsSync(join(output, 'worker/stream.jsonl')));
      assert.ok(!('output' in record));
    });
  });
});
