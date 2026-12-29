#!/usr/bin/env node
/**
 * Generation and explicit semantic judging for the shared skill evaluation.
 *
 * Reuses the worker's isolation, stream validation and maintained-source snapshots.
 * This bridge is never loaded or executed by deterministic replay.
 */
import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import * as run from './worker.mjs';

const { digest } = run;
const read = path => readFileSync(path, 'utf8');
const git = (...args) => execFileSync('git', args, { cwd: run.ROOT, encoding: 'utf8' }).trim();

const { positionals: [operation], values } = parseArgs({ allowPositionals: true, options: {
  input: { type: 'string' }, output: { type: 'string' }, model: { type: 'string', default: 'sonnet' }, timeout: { type: 'string', default: '180' },
} });
if (!['generate', 'prepare', 'judge'].includes(operation) || !values.input || !values.output) {
  throw new Error('Usage: skill-worker.mjs generate|prepare|judge --input <file> --output <directory> [--model sonnet] [--timeout 180]');
}
const { output: directory, model } = values;
const timeout = Number(values.timeout);
const record = { command: process.argv, status: 'error', requested_model: model };
const save = () => writeFileSync(join(directory, operation === 'judge' ? 'semantic.json' : 'generation.json'), run.encode(record));

function generate(raw) {
  const fixture = JSON.parse(raw);
  const toolMode = fixture.execution === 'simulated-tools';
  const sources = run.snapshot(fixture, directory);
  const unit = { skill: fixture.skill, ...(fixture.skill.endsWith('.md')
    ? { apply: 'this reference directly, at the phase the ticket names; bb-workflow/SKILL.md is context, not routing' } : {}) };
  const prompt = run.encode({ ...unit, sources, ticket: fixture.input });
  Object.assign(record, { fixture, fixture_source: raw, fixture_sha256: digest(raw), sources, prompt, prompt_sha256: digest(prompt) });
  if (toolMode) {
    record.simulator_sha256 = digest(read(join(run.HERE, 'tool-server.mjs')));
    record.simulator_contract_sha256 = digest(read(join(run.HERE, 'contract-fixture.json')));
  }
  if (operation === 'prepare') {
    record.status = 'prepared';
    return;
  }
  save();
  const [output, { tool_trace, ...worker }] = run.invoke(prompt, toolMode ? run.TOOL_WORKER : run.WORKER, join(directory, 'worker'), model, timeout, toolMode ? fixture : undefined);
  if (toolMode) {
    const source = JSON.stringify(tool_trace);
    Object.assign(record, { tool_trace, tool_trace_source: source, tool_trace_sha256: digest(source),
      simulator_sha256: digest(read(join(directory, 'worker/tool-server.mjs'))) });
  }
  Object.assign(record, { status: 'generated', output, output_sha256: digest(output), worker });
}

function judge(raw) {
  const { generation: { fixture }, output, tool_trace = null } = JSON.parse(raw);
  const prompt = run.encode({ ticket: fixture.input, criteria: fixture.rubric, candidate_artifact: output, tool_trace });
  const [grade, metadata] = run.invoke(prompt, run.JUDGE, join(directory, 'judge'), model, timeout);
  const checks = run.parseGrade(grade, fixture.rubric, output);
  Object.assign(record, { status: checks.every(c => c.met) ? 'passed' : 'failed', checks, judge: metadata, attempt_sha256: digest(raw) });
}

try {
  const raw = read(values.input);
  record.revision = git('rev-parse', 'HEAD');
  record.dirty = git('status', '--porcelain') !== '';
  record.runner_sha256 = digest(read(join(run.HERE, 'worker.mjs')));
  record.bridge_sha256 = digest(read(fileURLToPath(import.meta.url)));
  record.node_version = process.version;
  if (operation === 'judge') judge(raw);
  else generate(raw);
} catch (error) {
  record.error = error.message;
}
save();
console.log(record.status);
process.exitCode = record.status === 'error' ? 2 : Number(record.status === 'failed');
