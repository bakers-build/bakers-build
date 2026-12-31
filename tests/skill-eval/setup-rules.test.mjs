/** The setup skills' text carries the block-question rules the setup conversation depends on. */
import assert from 'node:assert/strict';
import { readdirSync, readFileSync } from 'node:fs';
import { basename, join } from 'node:path';
import { describe, it } from 'node:test';
import { HERE, ROOT } from './worker.mjs';

const SKILLS = join(ROOT, '.claude/skills/bakers-build/skills');
const CONVERSATION = join(SKILLS, 'bb-init/references/setup-conversation.md');
const SETUP_CASES = join(HERE, 'fixtures/setup');
const OWN_DECISIONS = ['permission mode', 'grants', 'merge policy', 'forge authentication', 'server group'];
const HOOKS = ['after_create', 'before_run', 'after_run', 'after_done', 'on_freeze', 'on_resume'];
const EXECUTION = join(ROOT, 'docs/provision/security/execution.md');
const MACHINE = join(SKILLS, 'bb-init/references/machine-setup.md');
const PROJECT = join(SKILLS, 'bb-init-project/references/project-setup.md');
const MATRICES = [MACHINE, PROJECT];
const EMPTY = ['', '—'];

const read = path => readFileSync(path, 'utf8');
const has = (text, part) => assert.ok(text.includes(part), `missing: ${part}`);
const lacks = (text, part) => assert.ok(!text.includes(part), `unexpected: ${part}`);
/** The text between the first `start` and the next `end`. */
const between = (text, start, end) => {
  has(text, start);
  return text.slice(text.indexOf(start) + start.length).split(end)[0];
};
const cells = line => line.trim().replace(/^\|+|\|+$/g, '').split('|').map(cell => cell.trim());

/** Each row of every block table as {header: cell}. */
function tableRows(text) {
  const lines = text.split('\n');
  return lines.flatMap((line, index) => {
    if (!line.startsWith('|') || !lines[index + 1]?.startsWith('|---')) return [];
    const header = cells(line);
    const rest = lines.slice(index + 2);
    const end = rest.findIndex(row => !row.startsWith('|'));
    return rest.slice(0, end < 0 ? undefined : end).map(row => {
      const values = cells(row);
      return Object.fromEntries(header.slice(0, values.length).map((name, column) => [name, values[column]]));
    });
  });
}

/** Each `###` block heading of a matrix with its table rows. */
const blocks = path => Object.fromEntries(read(path).split(/^### /m).slice(1).map(section => [section.split('\n')[0], tableRows(section)]));
const row = (rows, matches) => {
  const found = rows.find(matches);
  assert.ok(found, `no row matches ${matches}`);
  return found;
};
const sandboxSection = () => between(read(EXECUTION), '## Choose a sandbox', '\n## ');
const documentationLinks = () => ['bb-init', 'bb-init-project'].flatMap(skill => readdirSync(join(SKILLS, skill), { recursive: true })
  .filter(name => name.endsWith('.md'))
  .flatMap(name => (read(join(SKILLS, skill, name)).match(/https:\/\/bakers\.build\/[^)\s`]*/g) ?? []).map(url => [name, url])));

describe('SetupRulesTest', () => {
  it('one block per turn replaces one field per turn', () => {
    const rules = read(CONVERSATION);
    has(rules, 'one block per turn');
    lacks(rules, 'one field or decision per turn');
    for (const retired of ['one turn each', 'in its own turn']) lacks(read(PROJECT), retired);
  });

  it('own decisions are named', () => {
    const line = row(read(CONVERSATION).split('\n'), text => text.includes('**Own decisions**'));
    for (const decision of OWN_DECISIONS) has(line, decision);
    has(line, 'one per question');
  });

  it('every matrix derives and explains', () => {
    for (const path of MATRICES) {
      const rows = tableRows(read(path));
      assert.ok(rows.length, basename(path));
      for (const entry of rows) {
        for (const column of ['Decide', 'Derive from', 'Explain']) assert.ok(column in entry, `${basename(path)}: ${JSON.stringify(entry)}`);
      }
    }
    const rows = MATRICES.flatMap(path => tableRows(read(path)));
    const explained = term => {
      const found = rows.filter(entry => entry.Decide.includes(term) && !EMPTY.includes(entry.Explain)).map(entry => entry.Explain);
      assert.ok(found.length, `${term} needs a one-sentence explanation`);
      return found.join(' ');
    };
    for (const term of ['provision_exec', 'provision_up', 'Host role', 'grants']) explained(term);
    const tunnel = explained('Tunnel transport');
    has(tunnel, 'own Cloudflare domain');
    has(tunnel, 'quick tunnel');
  });

  it('every row names its write target', () => {
    for (const path of MATRICES) {
      for (const entry of tableRows(read(path))) {
        assert.ok(!EMPTY.includes(entry.Writes ?? ''), `${basename(path)}, ${entry.Decide}: a preview names where each value is written`);
      }
    }
  });

  it('target branch is written to the deliver hint and reuses default branch', () => {
    const rows = blocks(PROJECT);
    const target = row(rows.Delivery, entry => entry.Decide === 'Target branch');
    has(target.Writes, 'WORKFLOW.md');
    has(target.Writes, 'bb-phase-deliver');
    has(target['Derive from'], 'default_branch');
    has(rows['Server project'][0].Decide, 'default_branch');
  });

  it('question budget of an existing project fits take all', () => {
    // An existing project skips the server-project block and the server group.
    const blockCount = Object.keys(blocks(PROJECT)).filter(name => name !== 'Server project').length;
    const budget = blockCount + OWN_DECISIONS.length - 1;
    const { max_questions: limit } = JSON.parse(read(join(SETUP_CASES, 'setup-blocks-take-all.json')));
    assert.ok(budget <= limit, `${budget} questions, at most ${limit}`);
  });

  it('hook row names every lifecycle hook', () => {
    const hooks = row(blocks(PROJECT).Environment, entry => entry.When.includes('Lifecycle hooks'));
    for (const hook of HOOKS) {
      has(hooks.Decide, `\`${hook}\``);
      has(hooks.Writes, `hooks.${hook}`);
    }
  });

  it('documentation links are full text markdown', () => {
    for (const [name, url] of documentationLinks()) {
      assert.ok(url.split('#')[0].endsWith('.md'), `${name}: ${url}: link the page source, not the rendered page`);
    }
  });

  it('setup loads few documentation pages', () => {
    // Facts the setup needs are inlined; each linked page is one more load in a run.
    const pages = new Set(documentationLinks().map(([, url]) => url).filter(url => !url.includes('<path>')).map(url => url.split('#')[0]));
    assert.ok(pages.size <= 18, [...pages].sort().join('\n'));
  });

  it('onboarding flow is taught', () => {
    const init = read(join(SKILLS, 'bb-init/SKILL.md'));
    const projectSkill = read(join(SKILLS, 'bb-init-project/SKILL.md'));
    const project = read(PROJECT);
    const rules = read(CONVERSATION);
    // Welcome names the steps and the files written.
    const welcome = between(init, '## Welcome', '\n## ');
    for (const written of ['machine.config.js', 'connections/default.js', '.bakers/project.config.js', 'WORKFLOW.md']) has(welcome, written);
    has(projectSkill, '## Welcome');
    // Every block question carries its step; configs are shown back masked.
    has(rules, 'Step n of m');
    has(rules, '***');
    // Sign-in defaults to the hosted server.
    has(blocks(MACHINE)['Sign-in'][0].Recommend, 'https://app.bakers.build');
    // The worktree check runs and reports pass or fail with a reason.
    has(project, 'git worktree add');
    has(project, 'git worktree remove');
    has(project, 'fail — <reason>');
    has(project, 'Step n of m — Worktree');
    // The private credentials file is explained where the harness is registered.
    has(row(blocks(MACHINE).Machine, entry => entry.Decide === 'Agent harness to register').Explain, '.bakers.env');
    // The flow ends by starting the conductor and offering a first ticket.
    lacks(projectSkill, 'do not start ticket work');
    has(projectSkill, '#start-the-session');
    has(project, '## Start the session');
    const session = project.slice(project.indexOf('## Start the session'));
    has(session, 'bakers conductor start');
    has(session, 'bb-create-ticket');
    // The first ticket is a concrete example to accept as it is.
    has(session, 'Title:');
    has(session, 'Description:');
    // Setup first checks for a Git repository and, outside one, offers the northbakery sample.
    const repository = between(project, '## Check the repository first', '\n## ');
    has(repository, 'git rev-parse --show-toplevel');
    has(repository, 'fail — not a Git repository');
    has(repository, 'Step 1 of m — Repository');
    has(repository, 'git clone https://github.com/bakers-build/northbakery.git');
    has(project, '## Check worktree compatibility first');
    assert.ok(project.indexOf('## Check the repository first') < project.indexOf('## Check worktree compatibility first'));
    has(projectSkill, '#check-the-repository-first');
  });

  it('skills leave the sandbox choice to the docs', () => {
    const machine = row(blocks(MACHINE).Permissions, entry => entry.Decide.includes('Permission mode'));
    const project = row(blocks(PROJECT).Environment, entry => entry.Decide.includes('`provision_exec`'));
    for (const entry of [machine, project]) {
      has(Object.values(entry).join(' '), 'https://bakers.build/provision/security/execution.md#choose-a-sandbox');
    }
    // Setup writes the sandbox to the machine's `addons`, so that is where the project setup finds it.
    has(project['Derive from'], '`addons` of `~/.bakers/machine.config.js`');
    lacks(project['Derive from'], "machine's `runtime`");
    for (const text of [...Object.values(machine), ...Object.values(project), read(CONVERSATION),
      read(join(SKILLS, 'bb-init/references/sandbox-prerequisites.md'))]) {
      assert.doesNotMatch(text, /microsandbox|\bmsb\b|\bsbx\b|runtime-|docker|bubblewrap|bwrap/i);
    }
  });

  it('docs rank the sandboxes with their checks', () => {
    const section = sandboxSection();
    const rows = tableRows(section);
    const expected = [
      ['microsandbox', ['msb doctor', 'uname -sm', '0.8.7', 'MSB_HOME', '/dev/kvm', 'docker info'], '`ddev` tool'],
      ['Docker', ['docker info'], '`provision_exec`'],
      ['Bubblewrap', ['bwrap'], '`provision_exec`'],
      ['sbx', ['sbx'], '`ddev` tool'],
    ];
    assert.equal(rows.length, expected.length);
    for (const [index, [name, checks, commands]] of expected.entries()) {
      const entry = rows[index];
      has(entry.Sandbox, name);
      for (const check of checks) has(entry.Checks, check);
      has(entry['Project commands'], commands);
      assert.ok(!EMPTY.includes(entry['If a check fails']), name);
      // An `addons` entry: the machine schema refuses `use` under `runtime`.
      assert.ok(entry.Configuration.startsWith("`{ use: '@bakers-build/addon-runtime-"), entry.Configuration);
    }
    has(rows[1].Configuration, "egress: 'allowlist'");
    has(rows[3]['Choose it when'], 'Only on request');
    has(section, 'With every sandbox keep the permission mode `system`');
  });

  it('a ddev project is set up with the ddev kit', () => {
    // The VM images carry no DDEV: a sandbox that promises the `ddev` tool needs the project's kit.
    const section = sandboxSection();
    for (const entry of tableRows(section).filter(candidate => candidate['Project commands'].includes('`ddev` tool'))) {
      has(entry['Project commands'], '[kit](/addons/build/kits)');
    }
    has(section, '`runtime.kits: { ddev: {} }`');
    const kits = row(blocks(PROJECT).Environment, entry => entry.Decide.includes('kits'));
    has(kits.When, '.ddev/');
    has(kits.Writes, '`runtime.kits: { ddev: {} }`');
    has(kits.Read, '#choose-a-sandbox');
  });

  it('setup cases stay few', () => {
    const names = readdirSync(SETUP_CASES).filter(name => name.endsWith('.json') && name !== 'defaults.json');
    const quick = names.filter(name => name.startsWith('get-started-'));
    assert.ok(names.length - quick.length <= 10);
    assert.ok(quick.length <= 3);
  });
});
