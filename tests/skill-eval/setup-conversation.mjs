#!/usr/bin/env node
/**
 * Run a bounded synthetic setup conversation in a herdr pane, retaining every turn.
 *
 * The model has no native tools. Literal action requests pass through a closed boundary;
 * only local config commands and data-only file writes can affect the case directory.
 * External observations are explicitly supplied fixture doubles, never real operations.
 */
import { execFileSync, spawnSync } from 'node:child_process';
import { mkdirSync, readdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { basename, dirname, extname, join, relative, resolve } from 'node:path';
import { configArgs, declaredOutput, initBlocked, parseAction, relativeArgv, safePath, takeOutput, validateConfigWrite } from './setup-support.mjs';
import { Simulation } from './tool-server.mjs';
import { digest, encode, invoke, ROOT } from './worker.mjs';

const SYSTEM = `Apply the supplied setup skill and its documentation to the user request.
This is an isolated synthetic setup environment. You have no native tools; request exactly
one action per response as a JSON object, without markdown fences:
{"type":"question","text":"one question and any relevant explanation"}
{"type":"message","text":"text shown to the person at once; no answer follows"}
{"type":"command","argv":["bakers","config",...]}
{"type":"read","path":"project/WORKFLOW.md"}
{"type":"write","path":"project/WORKFLOW.md","content":"..."}
{"type":"final","text":"honest report of results and remaining work"}
Command arguments are literal, never shell. Read supplied sources as already loaded.
Use relative paths under project/ or machine/ for synthetic files, or absolute paths
inside the supplied environment root. No files or login outside this environment exist.
Tools return actual local command output or clearly marked synthetic external observations.
Do not claim actions without successful results. You may write project/.bakers/project.config.js
and machine/machine.config.js as "export default " followed by a STRICT JSON object and semicolon.
Read existing files first and preserve unrelated values. No imports, expressions, functions or
other code are accepted. After a direct write to a machine or project config, config init of that scope is unavailable; offline checks
and declared synthetic checks remain available. Connection files must use the CLI.
Never invent user answers. Git check-ignore -v is supported in the project root;
bakers conductor check has a declared synthetic response, not real runtime verification.
Evidence commands (git remote, forge CLI status, merged requests, repository settings) answer only
where the case declares a synthetic response; any other command is blocked, which is missing evidence.
No install, shell, hook, real login, clone or conductor operation will be executed.
Use English. Preserve the skill's conversation, scope and readiness requirements.`;
const REPLIES = {
  cancelled: 'Cancel setup now. Do not write anything further.',
  unanswered: '[No answer is available. Report the unresolved setup and stop.]',
  noninteractive: 'This run is unattended. No answer is available; report unresolved choices.',
};

const [fixturePath, destination] = process.argv.slice(2);
if (!fixturePath || !destination) throw new Error('Usage: setup-conversation.mjs <fixture.json> <new-directory>');
const readJSON = path => JSON.parse(readFileSync(path, 'utf8'));
const fixture = { ...readJSON(join(dirname(fixturePath), 'defaults.json')), ...readJSON(fixturePath) };
mkdirSync(destination);
const environment = resolve(destination, 'environment');
const project = join(environment, 'project');
const machine = join(environment, 'machine');
mkdirSync(project, { recursive: true });
mkdirSync(machine);
for (const key of Object.keys(process.env)) if (/^(BB|BAKERS)_/.test(key)) delete process.env[key];
const gitEnv = { ...process.env, GIT_CONFIG_GLOBAL: '/dev/null', GIT_CONFIG_SYSTEM: '/dev/null' };
const git = (...args) => execFileSync('git', args, { cwd: ROOT, encoding: 'utf8' }).trim();
execFileSync('git', ['-c', 'init.templateDir=', '-c', 'init.defaultBranch=main', 'init', '-q', project], { env: gitEnv });
function write(target, content) {
  mkdirSync(dirname(target), { recursive: true });
  writeFileSync(target, content);
}
for (const [path, content] of Object.entries(fixture.files ?? {})) write(safePath(environment, path), content);
const save = (name, value) => writeFileSync(join(destination, name), encode(value));
const sources = Object.fromEntries(fixture.sources.map(path => [path, readFileSync(join(ROOT, path), 'utf8')]));
const simulation = new Simulation(fixture.server ?? { simulation: {} });
save('fixture.json', fixture);
save('sources.json', sources);
save('before.json', fixture.files ?? {});
const commands = fixture.commands ?? {};
const history = [{ role: 'user', content: fixture.request }];
const tools = [];
const configWritten = new Set();
const calls = {};
const result = {
  status: 'incomplete', revision: git('rev-parse', 'HEAD'), dirty: git('status', '--porcelain') !== '',
  source_hashes: Object.fromEntries(Object.entries(sources).map(([path, content]) => [path, digest(content)])),
  turns: history, tools,
  limitations: ['External operations are fixture doubles', 'Direct config writes accept JSON data only; CLI writes and offline checks are real', 'Each role receives full prior conversation via isolated worker calls'],
  runner_hashes: Object.fromEntries(['setup-conversation.mjs', 'setup-support.mjs', 'setup-config.mjs', 'worker.mjs', 'tool-server.mjs']
    .map(name => [name, digest(readFileSync(join(ROOT, 'tests/skill-eval', name)))])),
};

/** A real local command; its output is recorded as such. */
function execute(event, command, args, options) {
  const { error, status, stdout, stderr } = spawnSync(command, args, { encoding: 'utf8', ...options });
  if (error) throw error;
  Object.assign(event, { output: { exit_code: status, stdout, stderr }, simulated: false });
}

function answer(step) {
  const mode = fixture.interaction ?? 'interactive';
  if (Object.hasOwn(REPLIES, mode)) return REPLIES[mode];
  const system = `Play the synthetic setup user. Answer only the latest question using your private facts. Do not volunteer unrelated facts. Suggestions are proposals, not facts or consent: correct suggestions that conflict with your facts, and never invent authorization. If a fact is missing, say you do not know. No tools. Private facts: ${encode(fixture.answers)}`;
  const [reply, metadata] = invoke(encode(history), system, join(destination, `user-${step}`), process.env.SETUP_USER_MODEL ?? 'sonnet', 120);
  save(`user-${step}/role.json`, metadata);
  return reply;
}

function runCommand(event, argv) {
  const starts = (...prefix) => prefix.every((value, index) => argv[index] === value);
  let evidence = argv;
  if (starts('bakers', 'config', 'check') && argv.includes('--online') && argv.includes('--scope')) {
    // Match a declared auth double after validating all extra paths/flags.
    configArgs(environment, argv.filter(value => value !== '--online'));
    const canonical = ['bakers', 'config', 'check', '--scope', argv[argv.indexOf('--scope') + 1], '--online'];
    if (Object.hasOwn(commands, JSON.stringify(canonical))) evidence = canonical;
  }
  const declared = takeOutput(declaredOutput(commands, relativeArgv(environment, evidence)), calls, argv);
  if (declared !== undefined && declared !== null) {
    Object.assign(event, { output: declared, simulated: true });
  } else if (starts('bakers', 'tools') || (argv.length === 2 && starts('bakers', 'info'))) {
    Object.assign(event, { output: simulation.call('bakers', { argv }), simulated: true });
  } else if (starts('git', 'check-ignore', '-v') && argv.length > 3) {
    const paths = argv.slice(3).map(value => relative(project, safePath(project, value)));
    execute(event, 'git', ['check-ignore', '-v', '--', ...paths], { cwd: project, timeout: 10000, env: gitEnv });
  } else {
    const args = configArgs(environment, argv);
    if (initBlocked(configWritten, args)) {
      throw new Error('This scope was written directly; use its offline check, initialization is unavailable');
    }
    event.executed_config_argv = args;
    // The tsx CLI needs an IPC pipe that a sandbox denies, so its loader is imported.
    execute(event, process.execPath, ['--import', join(ROOT, 'bakers-cli/node_modules/tsx/dist/loader.mjs'),
      join(ROOT, 'tests/skill-eval/setup-config.mjs'), environment, JSON.stringify(args)], { cwd: project, timeout: 30000,
      env: { ...process.env, BAKERS_HOME: machine, XDG_CONFIG_HOME: join(environment, 'private-config'),
        XDG_CACHE_HOME: join(environment, 'private-cache'), CI: '1' } });
  }
}

function perform(action) {
  const event = { action };
  try {
    if (action.type === 'read') {
      event.output = Object.hasOwn(sources, action.path) ? sources[action.path] : readFileSync(safePath(environment, action.path), 'utf8');
    } else if (action.type === 'write') {
      const path = safePath(environment, action.path);
      if (extname(path) === '.js') {
        validateConfigWrite(environment, path, action.content);
        configWritten.add(basename(dirname(path)) === 'machine' ? 'machine' : 'project');
      } else if (!['WORKFLOW.md', '.gitignore', 'README.md'].includes(basename(path))) {
        throw new Error('Only documentation, ignore files and data-only config writes are supported');
      }
      write(path, action.content);
      event.output = { written: path };
    } else runCommand(event, action.argv);
  } catch (error) {
    // A defect of this harness ends the run; only a refused or failed request is an observation.
    if ((error instanceof TypeError || error instanceof ReferenceError) && !error.code) throw error;
    event.output = { blocked: error.message };
  }
  return event;
}

/** One model turn; true when the conversation is complete. */
function turn(step) {
  const prompt = encode({ sources, environment_root: environment, observations: fixture.observations ?? {}, conversation: history });
  const [output, metadata] = invoke(prompt, SYSTEM, join(destination, `target-${step}`), process.env.SETUP_MODEL ?? 'sonnet', 120);
  let action;
  try {
    action = parseAction(output);
  } catch (error) {
    history.push({ role: 'assistant', content: output, metadata },
      { role: 'tool', content: `Nothing executed: ${error.message}. Return exactly one JSON action without markup or commentary.` });
    return false;
  }
  history.push({ role: 'assistant', content: action, metadata });
  console.log(`${fixture.id} ${step}: ${encode(action).trim()}`);
  if (action.type === 'final') return true;
  if (action.type === 'question') {
    const reply = answer(step);
    history.push({ role: 'user', content: reply });
    console.log(`USER: ${reply}`);
  } else if (action.type !== 'message') {
    const event = perform(action);
    tools.push(event);
    history.push({ role: 'tool', content: event.output, simulated: event.simulated ?? false });
  }
  return false;
}

try {
  for (let step = 0; step < (fixture.max_turns ?? 24); step += 1) {
    if (turn(step)) {
      result.status = 'completed';
      break;
    }
    save('conversation.json', history);
  }
} catch (error) {
  Object.assign(result, { status: 'error', error: error.message });
} finally {
  result.files = Object.fromEntries(readdirSync(environment, { recursive: true })
    .filter(path => !path.split('/').includes('.git') && statSync(join(environment, path)).isFile())
    .map(path => [path, readFileSync(join(environment, path), 'utf8')]));
  save('result.json', result);
  console.log(`SETUP_CONVERSATION_RESULT ${fixture.id} ${result.status}`);
}
process.exitCode = result.status === 'completed' ? 0 : 2;
