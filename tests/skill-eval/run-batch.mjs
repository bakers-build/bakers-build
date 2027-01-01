#!/usr/bin/env node
/** Compatibility batch launcher; evaluation belongs to the shared runner, run.mjs. */
import { spawnSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';
import { fixtureIds } from './fixtures.mjs';

const help = `Usage: node tests/skill-eval/run-batch.mjs [--list] [--fixture <id>]... [--model sonnet] [--timeout 180] [--prepare-only]
Without --fixture it runs the default batch of fixtures.json, worker plus judge.
Exit 0: all passed; 1: an assertion or rubric failed; 2: execution or input error.`;
const cli = (...args) => spawnSync(process.execPath, [fileURLToPath(new URL('run.mjs', import.meta.url)), ...args], { stdio: 'inherit' }).status ?? 2;

function main() {
  const { values } = parseArgs({ options: {
    list: { type: 'boolean' }, fixture: { type: 'string', multiple: true }, model: { type: 'string', default: 'sonnet' },
    timeout: { type: 'string', default: '180' }, 'prepare-only': { type: 'boolean' }, help: { type: 'boolean', short: 'h' },
  } });
  if (values.help) {
    console.log(help);
    return 0;
  }
  if (values.list) return cli('list');
  return runBatch(values);
}

async function runBatch({ model, timeout, 'prepare-only': prepareOnly, ...values }) {
  const known = await fixtureIds();
  const catalog = JSON.parse(readFileSync(new URL('fixtures.json', import.meta.url), 'utf8'));
  const fixtures = new Set(values.fixture ?? catalog.map(f => f.id ?? f.fixture));
  if (![...fixtures].every(id => known.includes(id))) throw new Error('Unknown fixture; use --list');
  const output = join(fileURLToPath(new URL('../../assets-ai/skill-eval', import.meta.url)), new Date().toISOString().replace(/[-:.]/g, ''));
  mkdirSync(output, { recursive: true });
  console.log(`Artifacts: ${output}`);
  const options = ['--model', model, '--timeout', timeout];
  const codes = [];
  const results = [];
  for (const fixture of fixtures) {
    const directory = join(output, fixture);
    const code = cli(prepareOnly ? 'prepare' : 'generate', '--fixture', fixture, '--output', directory, ...options);
    codes.push(code);
    if (!prepareOnly && code < 2) codes.push(cli('judge', '--input', join(directory, 'attempt.json'), '--output', join(directory, 'semantic'), ...options));
    results.push({ fixture, result: join(directory, 'result.json') });
  }
  writeFileSync(join(output, 'report.json'), `${JSON.stringify({ command: 'run-batch.mjs', results }, null, 2)}\n`);
  return Math.max(...codes);
}

try {
  process.exitCode = await main();
} catch (error) {
  console.error(`${error.message}\n${help}`);
  process.exitCode = 2;
}
