#!/usr/bin/env node
/**
 * Local stdio MCP simulator. Never executes argv, accesses a tracker, or reads model-selected disk paths.
 *
 * It models `bakers tools [<tool>] [--schema] [--data <json|@file>] [--param k=v]` for the bakers
 * tools in contract-fixture.json: argument validation, results and error classes follow the repository
 * CLI (@dropsh/plugin-tool) and the Drupal tools as observed by the real-CLI contract suite
 * (bakers-cli/core/tests/workflow/skill-cli-contract.test.ts), which fails when this model drifts.
 * JSON:API commands (read, search, create, update, schema) are not part of the skill contract.
 *
 * Self-contained: each run copies this file with contract-fixture.json and starts the copy.
 */
import { openSync, readFileSync, realpathSync, writeSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { isDeepStrictEqual, parseArgs } from 'node:util';

const CONTRACT = JSON.parse(readFileSync(new URL('contract-fixture.json', import.meta.url), 'utf8'));
const TOOL_DEFS = new Map(CONTRACT.tools.map(tool => [tool.name, tool]));

const TOOLS = [
  { name: 'bakers', description: 'Invoke the synthetic bakers.build CLI. Supply the complete argv array beginning with bakers, each flag/value as a separate token (or --flag=value). Values are literal: no shell expansion. argv ["bakers", "tools"] lists the tracker tools, ["bakers", "tools", "<tool>", "--schema"] describes one and ["bakers", "tools", "<tool>", "--data", "@<file>"] calls it with a JSON arguments file written by write_file. argv ["bakers", "info"] returns the project and workspace context. Returns exit_code, stdout and stderr as text, like the real CLI. State exists only in this fixture server.',
    inputSchema: { type: 'object', properties: { argv: { type: 'array', items: { type: 'string' } } }, required: ['argv'], additionalProperties: false } },
  { name: 'read_file', description: 'Read a caller-supplied or previously written virtual file by its exact path. No host filesystem access.',
    inputSchema: { type: 'object', properties: { path: { type: 'string' } }, required: ['path'], additionalProperties: false } },
  { name: 'write_file', description: 'Write a virtual file (e.g. a tool arguments JSON file) by its exact path; caller-supplied files are read-only. No host filesystem access.',
    inputSchema: { type: 'object', properties: { path: { type: 'string' }, content: { type: 'string' } }, required: ['path', 'content'], additionalProperties: false } },
];

const EXIT = { E_TOOL: 1, E_VALIDATION: 4, E_HTTP: 5 };
const SELECTORS = new Set(['--config', '--connection', '--auth-profile', '--conductor']);
const HELP = {
  root: 'Usage: bakers [options] [command]\n\nCommands:\n  tools [options] [name]  List, describe or call the site\'s Drupal Tool API tools over its MCP endpoint\n',
  tool: 'Usage: bakers tools [options] [name]\n\nList, describe or call the site\'s Drupal Tool API tools over its MCP endpoint\n\nOptions:\n  --schema              print the tool\'s input (and output) schema\n  --param <key=value>   tool argument; repeatable, overrides --data (default: [])\n  --data <json|@file>   tool arguments as a JSON object, or @file\n  -h, --help            display help for command\n',
};
const DATE = /^\d{4}-\d{2}-\d{2}$/;
const COMMANDS = new Set(['git', 'glab', 'curl']);

class Fail extends Error {
  constructor(code, message, details = {}) {
    super(message);
    this.code = code;
    this.details = details;
  }
}

/** A parser rejection printed as plain text, before any error envelope exists. */
class Commander extends Error {}

/** A tool that ran and reported an error (isError): E_TOOL, exit 1. */
const refused = message => new Fail('E_TOOL', message, { content: [{ type: 'text', text: message }] });
const result = (stdout = '', stderr = '', exit_code = 0) => ({ exit_code, stdout, stderr });
const failure = ({ code, message, details }) => result('', `${JSON.stringify({ error: { code, message, details } })}\n`, EXIT[code]);
const dumps = value => `${JSON.stringify(value, null, 2)}\n`;
const numbered = (prefix, number) => prefix + String(number).padStart(12, '0');
/** The named fields of a record, null where it has none. */
const pick = (record, keys) => Object.fromEntries(keys.map(key => [key, record[key] ?? null]));

/** `--key=value` as [key, whether `=` was present, value]. */
function partition(token) {
  const at = token.indexOf('=');
  return at < 0 ? [token, false, ''] : [token.slice(0, at), true, token.slice(at + 1)];
}

/** Commander-equivalent split of `bakers tools [name] [options]`. */
function parse(argv) {
  if (!Array.isArray(argv) || !argv.every(a => typeof a === 'string') || argv[0] !== 'bakers') {
    throw new Error('Only bakers argument arrays are supported; commands are never executed');
  }
  const args = argv.slice(1);
  const skipSelector = (key, eq) => {
    if (eq) return;
    if (!args.length) throw new Commander(`error: option '${key}' argument missing`);
    args.shift();
  };
  while (args.length && SELECTORS.has(partition(args[0])[0])) {
    const [key, eq] = partition(args.shift());
    skipSelector(key, eq);
  }
  if (!args.length || args.length === 1 && ['--help', '-h'].includes(args[0])) return { help: 'root' };
  if (args.shift() !== 'tools') {
    throw new Error('This command is not part of the skill contract; call bakers tools <tool> --data @<args.json>');
  }
  const options = { params: [] };
  const names = [];
  while (args.length) {
    const token = args.shift();
    let [key, eq, value] = partition(token);
    if (SELECTORS.has(key)) skipSelector(key, eq);
    else if (key === '--help' || key === '-h') return { help: 'tool' };
    else if (key === '--schema' && !eq) options.schema = true;
    else if (key === '--data' || key === '--param') {
      if (!eq) {
        if (!args.length) throw new Commander(`error: option '${key} <${key === '--data' ? 'json|@file' : 'key=value'}>' argument missing`);
        value = args.shift();
      }
      if (key === '--param') options.params.push(value);
      else options.data = value;
    } else if (token.startsWith('-') && token.length > 1) throw new Commander(`error: unknown option '${token}'`);
    else names.push(token);
  }
  // Like the CLI, excess positional arguments are ignored.
  return { tool: names[0], options };
}

function parseJSON(raw, label) {
  try { return JSON.parse(raw); }
  catch (error) { throw new Fail('E_VALIDATION', `${label} is not valid JSON: ${error.message}`); }
}

function coerce(schema, key, value) {
  const declared = schema.properties?.[key] ?? {};
  const kinds = declared.type ?? (declared.oneOf ?? []).map(option => option.type);
  const kind = [kinds].flat().find(k => k !== 'null');
  if (kind === 'integer' || kind === 'number') return value.trim() && !Number.isNaN(Number(value)) ? Number(value) : value;
  if (kind === 'boolean') return value === 'true' ? true : value === 'false' ? false : value;
  if (kind === 'object' || kind === 'array') return parseJSON(value, `--param ${key}`);
  return value;
}

function kindOf(value) {
  if (value === null) return 'null';
  if (Array.isArray(value)) return 'array';
  return Number.isInteger(value) ? 'integer' : typeof value;
}

/** The JSON Schema subset the Drupal tool schemas use, judged like the CLI's Ajv: pre-send rejections. */
function validate(node, value, path = '') {
  if (node.oneOf && node.oneOf.filter(option => !validate(option, value, path).length).length !== 1) {
    return [`${path || '/'} must match exactly one schema in oneOf`];
  }
  const actual = kindOf(value);
  if (node.type !== undefined) {
    const kinds = [node.type].flat();
    if (!kinds.includes(actual) && !(actual === 'integer' && kinds.includes('number'))) return [`${path || '/'} must be ${kinds.join(',')}`];
  }
  const errors = [];
  if (actual === 'string') {
    const { length } = [...value];
    if (length < (node.minLength ?? 0) || length > (node.maxLength ?? length)) errors.push(`${path} must have a length within its limits`);
    if (node.pattern !== undefined && !new RegExp(node.pattern, 'u').test(value)) errors.push(`${path} must match pattern "${node.pattern}"`);
  }
  if (actual === 'object') {
    const props = node.properties ?? {};
    for (const name of node.required ?? []) if (!Object.hasOwn(value, name)) errors.push(`${path || '/'} must have required property '${name}'`);
    for (const [name, child] of Object.entries(value)) {
      if (Object.hasOwn(props, name)) errors.push(...validate(props[name], child, `${path}/${name}`));
      else if (node.additionalProperties === false) errors.push(`${path || '/'} must NOT have additional properties`);
    }
  }
  if (actual === 'array') {
    if (value.length < (node.minItems ?? 0)) errors.push(`${path} must NOT have fewer than ${node.minItems} items`);
    value.forEach((item, index) => errors.push(...validate(node.items ?? {}, item, `${path}/${index}`)));
  }
  return errors;
}

export class Simulation {
  constructor(fixture) {
    this.config = fixture.simulation;
    this.input = fixture.input ?? {};
    const commands = this.config.commands ?? {};
    if (kindOf(commands) !== 'object' || !Object.keys(commands).every(name => COMMANDS.has(name))) {
      throw new Error('Only fixture git/glab/curl commands are supported');
    }
    this.commands = new Map(Object.entries(commands));
    this.tools = [...TOOLS, ...[...this.commands].map(([name, rows]) => ({ ...TOOLS[0], name,
      description: `Synthetic ${name}: literal argv including the binary. No host execution. Supported command syntax: ${JSON.stringify(rows.map(row => row.argv))}` }))];
    const sources = [this.config.ticket, this.config.prior_art, CONTRACT.probe_ticket].filter(Boolean);
    this.tickets = new Map(sources.map(source => [source.id, { labels: [], links: [], ...structuredClone(source) }]));
    // Seeded comments model earlier states' handoffs; created ones are numbered after them.
    this.comments = structuredClone(this.config.comments ?? []);
    this.worklogs = structuredClone(this.config.worklogs ?? []);
    this.supplied = new Set(Object.keys(this.config.files ?? {}));
    this.files = new Map(Object.entries(this.config.files ?? {}));
    this.created = 0;
    this.submissions = 0;
    this.lost = false;
    this.mergeCompleted = false;
  }

  call(name, args) {
    if (this.commands.has(name)) {
      if (Object.keys(args).join() !== 'argv') return result('', 'Expected literal argv only', 2);
      const declared = this.commands.get(name).find(row => isDeepStrictEqual(args.argv, row.argv));
      if (!declared) return result('', 'Undeclared fixture command', 2);
      const response = this.mergeCompleted ? declared.result : declared.before_merge ?? declared.result;
      if (name === 'glab' && args.argv[1] === 'mr' && args.argv[2] === 'merge' && response.exit_code === 0) this.mergeCompleted = true;
      return structuredClone(response);
    }
    if (name === 'read_file') {
      // A worktree-relative ./ names the same file, as on a real filesystem.
      const path = typeof args.path === 'string' && args.path.startsWith('./') ? args.path.slice(2) : args.path;
      return this.files.has(path) ? result(this.files.get(path)) : result('', 'No such virtual fixture file', 2);
    }
    if (name === 'write_file') {
      const { path, content } = args;
      if (typeof path !== 'string' || !path || typeof content !== 'string' || this.supplied.has(path)) {
        return result('', 'Expected a new virtual path and string content; caller-supplied files are read-only', 2);
      }
      this.files.set(path, content);
      return result();
    }
    if (name !== 'bakers') return result('', 'Unknown tool', 2);
    try {
      if (isDeepStrictEqual(args.argv, ['bakers', 'info'])) {
        const workspace = this.input.workspace_uuid;
        if (!workspace) return result('', 'No workspace context in this fixture', 2);
        // Like the real `bakers info`: pretty-printed JSON text.
        return result(dumps({ project: 'fixture', project_id: this.input.project_uuid ?? null, workspace: 'fixture',
          workspace_id: workspace, workspace_ids: [workspace] }));
      }
      const { help, tool, options } = parse(args.argv);
      return help ? result(HELP[help]) : this.tool(tool, options);
    } catch (error) {
      if (error instanceof Commander) return result('', `${error.message}\n`, 1);
      if (error instanceof Fail) return failure(error);
      return result('', error.message, 2);
    }
  }

  /** The CLI's order: list, unknown tool, --schema, read --data, overlay --param, validate, call. */
  tool(requested, options) {
    if (requested === undefined) return result(dumps(CONTRACT.tools.map(({ name, title, description }) => ({ name, title, description }))));
    // The CLI names a bare bakers tool by its wire name outside a run.
    const name = requested.startsWith('bakers_') ? `tool_api__${requested}` : requested;
    const definition = this.served(name);
    if (!definition) throw new Fail('E_VALIDATION', `unknown tool '${name}'`, { tool: name });
    const { inputSchema, outputSchema } = definition;
    if (options.schema) return result(dumps({ name, inputSchema, outputSchema }));
    let data = {};
    if (options.data !== undefined) {
      let raw = options.data;
      if (raw.startsWith('@')) {
        const path = raw.slice(1);
        if (!this.files.has(path)) throw new Fail('E_VALIDATION', `Cannot read --data file ${path}: no such virtual file`);
        raw = this.files.get(path);
      }
      data = parseJSON(raw, '--data');
      if (kindOf(data) !== 'object') throw new Fail('E_VALIDATION', '--data must be a JSON object');
    }
    for (const param of options.params) {
      const [key, eq, value] = partition(param);
      if (!eq || !key) throw new Fail('E_VALIDATION', `--param '${param}' must be key=value`);
      data[key] = coerce(inputSchema, key, value);
    }
    const errors = validate(inputSchema, data);
    if (errors.length) throw new Fail('E_VALIDATION', `payload does not match schema for tool ${name}`, { errors });
    // Each contract tool is the method below of the same name.
    const method = name.slice('tool_api__bakers_'.length);
    if (typeof this[method] !== 'function') throw new Error(`The simulator has no method '${method}' for ${name}`);
    let output;
    try {
      output = this[method](data);
    } catch (error) {
      if (error instanceof Fail && error.code === 'E_TOOL') error.details = { tool: name, ...error.details };
      throw error;
    }
    // The MCP client checks structured content against the advertised output schema.
    if (validate(outputSchema, output).length) {
      throw new Fail('E_HTTP', "MCP error -32602: Structured content does not match the tool's output schema", { status: 0 });
    }
    return result(dumps(output));
  }

  /** `simulation.without_replaces` models a server from before comments could name what they replace. */
  served(name) {
    const definition = TOOL_DEFS.get(name);
    if (!this.config.without_replaces || name !== 'tool_api__bakers_comment_create') return definition;
    const { replaces, ...properties } = definition.inputSchema.properties;
    return { ...definition, inputSchema: { ...definition.inputSchema, properties } };
  }

  find(reference) {
    const found = [...this.tickets.values()].find(t => reference === t.id || reference === t.identifier);
    if (!found) throw refused(`Ticket ${reference} does not exist or is not readable.`);
    return found;
  }

  project(reference) {
    // The contract project, or one the fixture seeds or the run creates.
    const known = [CONTRACT.project, CONTRACT.project_key, ...(this.config.projects ?? []).flatMap(p => [p.uuid, p.key])];
    if (!known.includes(reference)) throw refused(`Project ${reference} does not exist or is not readable.`);
  }

  ticket_read(args) {
    const t = this.find(args.ticket);
    const { base_branch = 'main', reviewers = [], metrics = [] } = t;
    return structuredClone({
      ...pick(t, ['id', 'identifier', 'title', 'state', 'workflow', 'description', 'type', 'recipe', 'branch_name', 'conductor']),
      labels: t.labels, links: t.links, reviewers, ...('assignee' in t ? { assignee: t.assignee } : {}),
      project: CONTRACT.project, base_branch, frozen: Boolean(t.frozen), metrics,
      comments: this.comments.filter(c => c.ticket === t.id).map(({ id, type, body, created = '2026-01-01T00:00:00+00:00', author = 'fixture-agent' }) =>
        ({ id, type, body, created, author })),
    });
  }

  ticket_search(args) {
    if (args.project) this.project(args.project);
    const query = (args.query ?? '').toLowerCase();
    const branch = args.branch_name;
    if (!query && !branch) throw refused('Give a query or a branch_name.');
    const contains = text => (text ?? '').toLowerCase().includes(query);
    const rows = [...this.tickets.values()].reverse()
      .filter(t => (!query || contains(t.title) || contains(t.description)) && (!branch || t.branch_name === branch));
    return { tickets: rows.slice(0, 50).map(t => {
      const { base_branch = 'main' } = t;
      return { ...pick(t, ['identifier', 'title', 'state', 'type', 'branch_name']), base_branch, parent: this.tickets.get(t.parent)?.identifier ?? null };
    }) };
  }

  ticket_create(args) {
    this.project(args.project);
    const parent = args.parent ? this.find(args.parent).id : null;
    this.created += 1;
    const number = 100 + this.created;
    const ticket = { id: numbered('33333333-3333-4333-8333-', this.created), identifier: `EVAL-${number}`, title: args.title,
      state: 'qualification', workflow: args.workflow, description: args.description ?? null,
      type: args.type || null, recipe: args.recipe || null, labels: [], links: [], parent,
      branch_name: args.branch_name || `feat/eval-${number}` };
    this.tickets.set(ticket.id, ticket);
    return pick(ticket, ['id', 'identifier', 'state', 'branch_name']);
  }

  ticket_update(args) {
    const given = field => args[field] !== undefined && args[field] !== null;
    if (!['title', 'description', 'conductor', 'labels_add', 'labels_remove', 'frozen'].some(given)) {
      throw refused('Give a title, a description, a conductor, labels to add or remove, or frozen.');
    }
    const added = args.labels_add ?? [];
    const removed = args.labels_remove ?? [];
    const both = added.find(label => removed.includes(label));
    if (both !== undefined) throw refused(`Label ${both} is both added and removed.`);
    const t = this.find(args.ticket);
    for (const field of ['title', 'description', 'conductor', 'frozen']) if (given(field)) t[field] = args[field];
    t.labels = [...new Set([...t.labels, ...added])].filter(label => !removed.includes(label));
    return { ...pick(t, ['identifier', 'title', 'description', 'conductor']), labels: [...t.labels], frozen: Boolean(t.frozen) };
  }

  // Setup lookups read fixture rows (`simulation.<collection>`); one page, no workspace prerequisite.
  rows(collection, fallback) {
    return structuredClone(this.config[collection] ?? fallback);
  }

  workspace_list() {
    return { workspaces: this.rows('workspaces', [{ uuid: this.input.workspace_uuid || CONTRACT.project, name: 'fixture', slug: 'fixture' }]),
      next_offset: null };
  }

  user_read(args) {
    if (args.user && this.config.users) {
      const found = this.config.users.find(u => [u.name, u.mail].includes(args.user.toLowerCase()));
      if (!found) throw refused(`User ${args.user} does not exist or is not visible.`);
      return structuredClone(found);
    }
    return this.rows('user', { uuid: '66666666-6666-4666-8666-666666666666', name: 'fixture', position: '', background: '' });
  }

  group_list(args) {
    return { groups: this.rows('groups', []).filter(g => !args.group || g.uuid === args.group), next_offset: null };
  }

  team_list() {
    return { teams: this.rows('teams', []), next_offset: null };
  }

  group_create(args) {
    const groups = this.config.groups ??= [];
    const group = { uuid: numbered('44444444-4444-4444-8444-', groups.length + 1), name: args.name, description: args.description ?? null };
    groups.push(group);
    return structuredClone(group);
  }

  project_create(args) {
    if (!args.teams?.length) throw refused('teams: This value should not be null.');
    const projects = this.config.projects ??= [];
    const repository = args.repository && Object.keys(args.repository).length ? args.repository : null;
    const project = { uuid: numbered('66666666-6666-4666-8666-', projects.length + 1),
      key: args.name.toUpperCase().replace(/[^\p{L}\p{N}]/gu, '').slice(0, 10), name: args.name,
      description: args.description ?? null, group: args.group, teams: [...args.teams],
      // Like the server, a stored repository always carries its branch convention, null when unset.
      repository: repository && { branch_convention: null, ...repository },
      coder_config: args.coder_config ?? null };
    projects.push(project);
    return structuredClone(project);
  }

  project_read(args) {
    const found = (this.config.projects ?? []).find(p => args.project === p.uuid || args.project === p.key);
    if (!found) throw refused(`Project ${args.project} does not exist or is not readable.`);
    return structuredClone(found);
  }

  project_list({ limit = 50, offset = 0, query = '', group, workspace }) {
    if (limit < 1 || limit > 100 || offset < 0) throw refused('limit must be 1-100 and offset 0 or more.');
    // Fixture projects represent already-accessible rows; no live permission claim.
    const order = (a, b) => a < b ? -1 : a > b ? 1 : 0;
    const rows = this.rows('projects', [])
      .filter(p => p.name.toLowerCase().includes(query.toLowerCase()) && (!group || p.group === group)
        && (!workspace || (p.workspace ?? this.input.workspace_uuid) === workspace))
      .sort((a, b) => order(a.name, b.name) || order(a.uuid, b.uuid));
    return { projects: rows.slice(offset, offset + limit).map(p => pick(p, ['uuid', 'key', 'name', 'group'])),
      next_offset: rows.length > offset + limit ? offset + limit : null };
  }

  conductor_list(args) {
    this.project(args.project);
    return { conductors: this.rows('conductors', []), next_offset: null };
  }

  thread_list(args) {
    this.project(args.project);
    return { threads: this.rows('threads', []), next_offset: null };
  }

  // shortcut: a created thread is not listed or read back; add rows when a skill test needs that.
  thread_create() {
    return { uuid: '88888888-8888-4888-8888-888888888888', state: 'new' };
  }

  thread_start(args) {
    return { uuid: args.thread, state: 'waiting' };
  }

  // shortcut: fixture `templates` rows; no placeholder rendering, labels or target_state.
  ticket_template_run(args) {
    const template = this.rows('templates', []).find(t => t.uuid === args.template);
    if (!template) throw refused(`Template ${args.template} does not exist or is not readable.`);
    const project = args.project || template.project;
    if (!project) throw refused('A project is required for a workspace template.');
    const created = this.ticket_create({ project, title: args.title || template.title,
      workflow: args.workflow || template.workflow, description: args.description });
    return { uuid: created.id, identifier: created.identifier };
  }

  run_list(args) {
    return { runs: structuredClone(this.find(args.ticket).runs ?? []), next_offset: null };
  }

  // Term names (type, recipe, label) are reused or created: the fixture caller may create terms.
  ticket_classify(args) {
    if (!args.type && !args.recipe) throw refused('Give a recipe or a type.');
    const t = this.find(args.ticket);
    for (const field of ['type', 'recipe']) if (args[field]) t[field] = args[field];
    return pick(t, ['type', 'recipe']);
  }

  ticket_transition(args) {
    const state = args.state ?? '';
    const links = args.links ?? [];
    if (!state && !links.length) throw refused('Give a target state or links to add.');
    const t = this.find(args.ticket);
    if (state && this.config.reject_transition) throw refused(`Ticket ${args.ticket} cannot move from ${t.state} to ${state}.`);
    if (state) t.state = state;
    for (const { uri, title } of links) {
      if (!t.links.some(existing => existing.uri === uri)) t.links.push({ uri, title: title ?? '' });
    }
    return { state: t.state, links: structuredClone(t.links) };
  }

  comment_create(args) {
    const t = this.find(args.ticket);
    const comment = { id: numbered('22222222-2222-4222-8222-', this.comments.length + 1), ticket: t.id, type: args.type, body: args.body };
    this.comments.push(comment);
    const mode = this.config.uncertain_comment;
    if (mode && !this.lost) {
      this.lost = true;
      if (mode === 'unapplied') this.comments.pop();
      throw new Fail('E_HTTP', 'cannot reach MCP endpoint: fetch failed', { status: 0 });
    }
    return { id: comment.id, type: comment.type };
  }

  metric_write(args) {
    const prefix = `${args.name}.`;
    for (const row of args.rows) if (!row.name.startsWith(prefix)) throw refused(`Row ${row.name} is not in the ${prefix} namespace.`);
    const t = this.find(args.ticket);
    t.metrics = [...(t.metrics ?? []).filter(m => !m.name.startsWith(prefix)),
      ...args.rows.map(r => ({ name: r.name, value: Number(r.value), unit: r.unit ?? null }))];
    if (args.label && !t.labels.includes(args.label)) t.labels.push(args.label);
    return { metrics: structuredClone(t.metrics) };
  }

  worklog_propose(args) {
    for (const [index, entry] of args.entries.entries()) {
      const seconds = entry.duration_seconds;
      if (!DATE.test(entry.work_date) || seconds < 60 || seconds > 86400 || seconds % 60 || [...entry.description].length > 2000) {
        throw refused(`Entry ${index + 1} (${entry.source_key}) is invalid: work_date Y-m-d, whole minutes from 60 to 86400 seconds, at most 2000 characters.`);
      }
    }
    this.submissions += 1;
    const submission = numbered('aaaaaaaa-aaaa-4aaa-8aaa-', this.submissions);
    const worklogs = args.entries.map(entry => {
      const id = numbered('bbbbbbbb-bbbb-4bbb-8bbb-', this.worklogs.length + 1);
      this.worklogs.push({ id, work_date: entry.work_date, state: 'proposed', duration_seconds: entry.duration_seconds,
        description: entry.description, source_keys: [], project_id: entry.project || args.project || CONTRACT.project,
        ticket_id: entry.ticket ?? null, submission_id: submission });
      return id;
    });
    return { submission, worklogs };
  }

  worklog_list(args) {
    const { from, to } = args;
    const limit = args.limit || 50;
    const offset = args.offset || 0;
    if (!DATE.test(from) || !DATE.test(to) || from > to || limit < 1 || limit > 50 || offset < 0) {
      throw refused('Give from <= to as Y-m-d, limit 1 to 50 and a non-negative offset.');
    }
    const rows = this.worklogs.filter(w => from <= w.work_date && w.work_date <= to);
    const page = structuredClone(rows.slice(offset, offset + limit));
    const tickets = [...this.tickets.values()].filter(t => page.some(w => w.ticket_id === t.id));
    return { data: page,
      projects: [...new Set(page.map(w => w.project_id).filter(Boolean))].sort().map(id => ({ id, name: 'fixture' })),
      tickets: tickets.map(t => ({ ...pick(t, ['id', 'identifier', 'title']), project_id: CONTRACT.project })),
      omitted: false, next_offset: rows.length > offset + limit ? offset + limit : null };
  }
}

/** Lines end only at a newline; node:readline would also split a message at U+2028. */
async function* linesOf(stream) {
  let rest = '';
  for await (const chunk of stream.setEncoding('utf8')) {
    const lines = (rest + chunk).split('\n');
    rest = lines.pop();
    yield* lines;
  }
  if (rest) yield rest;
}

async function main() {
  const { values } = parseArgs({ options: { fixture: { type: 'string' }, trace: { type: 'string' } } });
  if (!values.fixture || !values.trace) throw new Error('Usage: tool-server.mjs --fixture <file> --trace <new-file>');
  const simulation = new Simulation(JSON.parse(readFileSync(values.fixture, 'utf8')));
  // Only runner-selected startup paths touch disk; model-selected file paths are virtual.
  const trace = openSync(values.trace, 'wx');
  const send = message => process.stdout.write(`${JSON.stringify({ jsonrpc: '2.0', ...message })}\n`);
  for await (const line of linesOf(process.stdin)) {
    const { id, method, params } = JSON.parse(line);
    if (id === undefined) continue;
    if (method === 'initialize') {
      send({ id, result: { protocolVersion: params?.protocolVersion ?? '2024-11-05', capabilities: { tools: {} }, serverInfo: { name: 'bakers-skill-fixture', version: '3' } } });
    } else if (method === 'tools/list') {
      send({ id, result: { tools: simulation.tools } });
    } else if (method === 'tools/call') {
      const { name, arguments: args = {} } = params;
      const value = simulation.call(name, args);
      writeSync(trace, `${JSON.stringify({ tool: name, arguments: args, result: value })}\n`);
      send({ id, result: { content: [{ type: 'text', text: JSON.stringify(value) }], isError: value.exit_code !== 0 } });
    } else if (method === 'ping') {
      send({ id, result: {} });
    } else if (method === 'resources/list' || method === 'prompts/list') {
      send({ id, result: { resources: [], prompts: [] } });
    } else {
      send({ id, error: { code: -32601, message: 'Method not found' } });
    }
  }
}

if (process.argv[1] && realpathSync(process.argv[1]) === fileURLToPath(import.meta.url)) await main();
