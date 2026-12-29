/** Closed command and path boundary for synthetic setup conversations. */
import { lstatSync, readlinkSync, realpathSync } from 'node:fs';
import { basename, dirname, join, relative, resolve, sep } from 'node:path';
import { isDeepStrictEqual } from 'node:util';

const FIELDS = { question: ['text'], message: ['text'], final: ['text'], command: ['argv'], read: ['path'], write: ['path', 'content'] };
const isObject = value => typeof value === 'object' && value !== null && !Array.isArray(value);
const isArgv = value => Array.isArray(value) && value.every(item => typeof item === 'string');
const startsWith = (argv, prefix) => isDeepStrictEqual(argv.slice(0, prefix.length), prefix);

const ENTITIES = { lt: '<', gt: '>', amp: '&', quot: '"', apos: "'" };
const unescapeXML = text => text.replace(/&(?:(lt|gt|amp|quot|apos)|#(\d+)|#x([\da-f]+));|&/gi, (match, name, decimal, hex) => {
  if (match === '&') throw new Error('Invalid action transport');
  return name ? ENTITIES[name.toLowerCase()] : String.fromCodePoint(decimal ? Number(decimal) : Number.parseInt(hex, 16));
});

/** `<invoke name="…"><parameter name="…">…</parameter></invoke>`, the form some models emit instead of JSON. */
// shortcut: no CDATA or comments; such a reply executes nothing and is asked for again. Extend if models emit them.
function parseInvoke(text) {
  const invoke = text.match(/^<invoke\s+name="([^"<]*)"\s*>\s*((?:<parameter\s+name="[^"<]*"\s*>[^<]+<\/parameter>\s*)+)<\/invoke>$/);
  if (!invoke) throw new Error('Invalid action transport');
  const action = { type: unescapeXML(invoke[1]) };
  for (const [, name, value] of invoke[2].matchAll(/<parameter\s+name="([^"]*)"\s*>([^<]+)</g)) {
    const key = unescapeXML(name);
    if (Object.hasOwn(action, key)) throw new Error('Invalid action parameter');
    action[key] = key === 'argv' ? JSON.parse(unescapeXML(value)) : unescapeXML(value);
  }
  return action;
}

export function parseAction(raw) {
  const text = raw.trim().replace(/^```(?:json)?\s*\n|\n```\s*$/g, '');
  const action = text.startsWith('<invoke ') ? parseInvoke(text) : JSON.parse(text);
  if (!isObject(action) || !Object.hasOwn(FIELDS, action.type)
    || !isDeepStrictEqual(Object.keys(action).sort(), ['type', ...FIELDS[action.type]].sort())) {
    throw new Error('Expected one supported action');
  }
  for (const [key, value] of Object.entries(action)) {
    if (!(key === 'argv' ? isArgv(value) : typeof value === 'string')) throw new Error(`Action field has the wrong type: ${key}`);
  }
  return action;
}

/**
 * A fixture's synthetic output for argv: exact; by prefix for forge CLIs, whose read flags vary,
 * and for a declaration ending in `*`. Undefined when nothing is declared.
 */
export function declaredOutput(commands, argv) {
  const exact = JSON.stringify(argv);
  if (Object.hasOwn(commands, exact)) return commands[exact];
  const declared = Object.entries(commands).map(([key, output]) => [JSON.parse(key), output]);
  const match = declared.find(([key]) => key.at(-1) === '*' && argv.length >= key.length && startsWith(argv, key.slice(0, -1)))
    ?? (['gh', 'glab'].includes(argv[0]) ? declared.find(([key]) => key.length && startsWith(argv, key)) : undefined);
  return match?.[1];
}

/** A declared list answers successive calls of one argv in order; its last output repeats. */
export function takeOutput(output, calls, argv) {
  if (!Array.isArray(output)) return output;
  const key = JSON.stringify(argv);
  calls[key] = (calls[key] ?? 0) + 1;
  return output[Math.min(calls[key], output.length) - 1];
}

/** Absolute paths inside the case read as case-relative, so declared evidence matches either spelling. */
export const relativeArgv = (root, argv) =>
  argv.map(value => value === root ? '.' : value.startsWith(`${root}/`) ? value.slice(root.length + 1) : value);

/** The real path, following every link, of a path that need not exist yet. */
function realPath(path) {
  try {
    return realpathSync(path);
  } catch (error) {
    if (error.code !== 'ENOENT') throw error;
    // A dangling link still decides where a write would land.
    if (lstatSync(path, { throwIfNoEntry: false })?.isSymbolicLink()) return realPath(resolve(dirname(path), readlinkSync(path)));
    return join(realPath(dirname(path)), basename(path));
  }
}

export function safePath(root, value) {
  const base = realPath(resolve(root));
  const path = realPath(resolve(base, value));
  if (!path.startsWith(base + sep)) throw new Error('Path is outside the synthetic case');
  return path;
}

export function validateConfigWrite(root, path, content) {
  const target = relative(realPath(resolve(root)), safePath(root, path));
  if (!['project/.bakers/project.config.js', 'machine/machine.config.js'].includes(target)) {
    throw new Error('Only the case project and machine config may be written directly');
  }
  const match = content.match(/^\s*export default\s+(\{.*\})\s*;?\s*$/s);
  if (!match) throw new Error('Config must be export default followed by a strict JSON object; no executable code');
  JSON.parse(match[1]);
}

/** A direct write to a scope's file ends CLI initialization of that scope, so init cannot replace the edit. */
export function initBlocked(written, args) {
  if (!startsWith(args, ['config', 'init']) || args.includes('--help') || args.includes('--dry-run') || !args.includes('--scope')) return false;
  const scope = args[args.indexOf('--scope') + 1];
  return scope === 'all' ? written.size > 0 : written.has(scope);
}

const FLAGS = new Set(['--scope', '--label', '--project', '--workspace', '--base-url', '--client-id', '--executor',
  '--workspace-id', '--path', '--machine-path', '--config', '--connection',
  '--after-create', '--after-done', '--format', '--project-connection']);

export function configArgs(root, argv) {
  if (!isArgv(argv)) throw new Error('Expected literal argv');
  if (!startsWith(argv, ['bakers', 'config']) || !['init', 'check'].includes(argv[2])) throw new Error('Only local config init/check is permitted');
  if (isDeepStrictEqual(argv.slice(3), ['--help'])) return argv.slice(1);
  const values = new Map();
  let online = false;
  let dryRun = false;
  const rest = argv.slice(3);
  while (rest.length) {
    const key = rest.shift();
    if (key === '--dry-run') dryRun = true;
    else if (key === '--online') online = true;
    else if (key !== '--yes') {
      if (!FLAGS.has(key) || values.has(key) || !rest.length) throw new Error(`Unsupported or repeated config flag: ${key}`);
      values.set(key, rest.shift());
    }
  }
  if (!['machine', 'connection', 'project', 'all'].includes(values.get('--scope'))) throw new Error('Explicit scope required');
  if (online && values.get('--scope') !== 'machine') throw new Error('Live authentication is not permitted');
  for (const key of ['--path', '--machine-path', '--config']) if (values.has(key)) values.set(key, safePath(root, values.get(key)));
  const url = values.get('--base-url');
  if (url !== undefined && !(URL.canParse(url) && new URL(url).hostname === 'setup.example.test')) throw new Error('Only the synthetic server URL is allowed');
  if (values.has('--connection') && !/^[A-Za-z0-9][A-Za-z0-9._-]*$/.test(values.get('--connection'))) throw new Error('Invalid connection identifier');
  values.set('--format', 'json');
  if (!values.has('--path')) values.set('--path', safePath(root, 'project'));
  return [...argv.slice(1, 3), ...[...values].flat(), ...(dryRun ? ['--dry-run'] : [])];
}
