/**
 * The setup workflows the skills teach, as `bakers tools` call sequences against the simulator.
 *
 * Each scenario replays the calls its skill or reference documents and checks the outcome; its
 * retired generic-CRUD form must fail, so a worker that still emits it fails the case.
 */
import assert from 'node:assert/strict';
import { beforeEach, describe, it } from 'node:test';
import { Simulation } from './tool-server.mjs';

const WORKSPACE = '66666666-6666-4666-8666-666666666666';
const PROJECT = '55555555-5555-4555-8555-555555555555';
const PARENT = '11111111-1111-4111-8111-111111111111';

let sim;
/** Every case starts from its own copy of the scenario's records. */
const seed = simulation => beforeEach(() => {
  sim = new Simulation({ input: { workspace_uuid: WORKSPACE, project_uuid: PROJECT }, simulation: structuredClone(simulation) });
});

function tool(name, args, code = 0) {
  const response = sim.call('bakers', { argv: ['bakers', 'tools', `tool_api__bakers_${name}`, '--data', JSON.stringify(args)] });
  assert.equal(response.exit_code, code, response.stderr);
  return JSON.parse(code === 0 ? response.stdout : response.stderr);
}

function assertRetired(...argv) {
  const response = sim.call('bakers', { argv: ['bakers', 'dropsh', ...argv] });
  assert.equal(response.exit_code, 2);
  assert.match(response.stderr, /not part of the skill contract/);
}

/** bb-create-project: look up workspace, groups and teams; create group and project; read back. */
describe('ProjectSetupScenario', () => {
  seed({ teams: [{ uuid: '77777777-7777-4777-8777-000000000001', name: 'North' }],
    groups: [{ uuid: '44444444-4444-4444-8444-000000000009', name: 'Existing', description: null }] });

  it('project lookup reuses created project', () => {
    const created = tool('project_create', { group: sim.config.groups[0].uuid, name: 'Oven', teams: [sim.config.teams[0].uuid] });
    assert.equal(tool('project_list', { query: 'oven' }).projects[0].uuid, created.uuid);
    assert.deepEqual(tool('project_list', { query: 'missing' }).projects, []);
  });

  it('group and project are created and read back', () => {
    const workspace = tool('workspace_list', {}).workspaces[0].uuid;
    assert.equal(workspace, WORKSPACE);
    assert.deepEqual(tool('group_list', { workspace }).groups.map(g => g.name), ['Existing']);
    const teams = tool('team_list', { workspace }).teams.map(t => t.uuid);
    const group = tool('group_create', { workspace, name: 'Bakery', description: 'Bread and rolls.' });
    const project = tool('project_create', { group: group.uuid, name: 'Oven', teams, description: 'Oven control.' });
    const read = tool('project_read', { project: project.key });
    assert.deepEqual([read.uuid, read.group, read.teams, read.description], [project.uuid, group.uuid, teams, 'Oven control.']);
    assert.equal(tool('group_list', { workspace, group: group.uuid }).groups[0].description, 'Bread and rolls.');
  });

  it('a project without teams and the generic create are refused', () => {
    tool('project_create', { group: '44444444-4444-4444-8444-000000000009', name: 'Oven', teams: [] }, 1);
    assertRetired('create', 'bb_project', '--data', '{"name": "Oven"}');
  });
});

/** agent-choice: a confirmed agent label is added, keeping unrelated labels. */
describe('AgentLabelScenario', () => {
  seed({ ticket: { id: PARENT, identifier: 'EVAL-20', title: 'T', workflow: 'bb_work', state: 'qualification', labels: ['customer'] } });

  it('label is added once and existing labels stay', () => {
    for (let round = 0; round < 2; round += 1) {
      assert.deepEqual(tool('ticket_update', { ticket: 'EVAL-20', labels_add: ['agent:claude'] }).labels, ['customer', 'agent:claude']);
    }
    assert.deepEqual(tool('ticket_read', { ticket: 'EVAL-20' }).labels, ['customer', 'agent:claude']);
  });

  it('the generic label update is retired', () => {
    assertRetired('update', `bb_ticket/bb_ticket/${PARENT}`, '--label_names', 'agent:claude');
  });
});

/** bb-create-ticket: the checkout's branch finds the parent; a chosen conductor is set after creation. */
describe('BranchParentScenario', () => {
  seed({ ticket: { id: PARENT, identifier: 'EVAL-20', title: 'Parent', workflow: 'bb_work', state: 'working', branch_name: 'feat/eval-20-parent' },
    conductors: [{ uuid: '88888888-8888-4888-8888-000000000001', conductor_id: 'oven-1', label: 'Oven 1', active: true, status: 'idle', machine: null }] });

  it('child is created under the branch ticket and assigned', () => {
    const matches = tool('ticket_search', { branch_name: 'feat/eval-20-parent', project: PROJECT }).tickets;
    assert.deepEqual(matches.map(m => m.identifier), ['EVAL-20']);
    const created = tool('ticket_create', { title: 'Child', workflow: 'bb_work', project: PROJECT, parent: matches[0].identifier });
    const conductor = tool('conductor_list', { project: PROJECT }).conductors[0].uuid;
    assert.equal(tool('ticket_update', { ticket: created.id, conductor }).conductor, conductor);
    const child = tool('ticket_search', { branch_name: created.branch_name }).tickets;
    assert.deepEqual(child.map(c => [c.identifier, c.parent]), [[created.identifier, 'EVAL-20']]);
  });

  it('an unknown branch finds no parent and the generic search is retired', () => {
    assert.deepEqual(tool('ticket_search', { branch_name: 'feat/none', project: PROJECT }).tickets, []);
    assertRetired('search', 'bb_ticket', '--filter', 'branch_name=feat/eval-20-parent');
  });
});

/** Run a ticket template with overrides; a workspace template needs a project. */
describe('TemplateRunScenario', () => {
  const template = '99999999-9999-4999-8999-000000000001';
  const workspaceTemplate = '99999999-9999-4999-8999-000000000002';
  seed({ templates: [
    { uuid: template, title: 'Monthly report {{month}}', workflow: 'bb_work', project: PROJECT },
    { uuid: workspaceTemplate, title: 'Workspace chore', workflow: 'bb_work', project: null },
  ] });

  it('template creates a ticket with the given overrides', () => {
    const created = tool('ticket_template_run', { template, title: 'Report November' });
    const read = tool('ticket_read', { ticket: created.identifier });
    assert.deepEqual([read.id, read.title, read.workflow], [created.uuid, 'Report November', 'bb_work']);
  });

  it('workspace template needs a project and unknown templates are refused', () => {
    assert.match(tool('ticket_template_run', { template: workspaceTemplate }, 1).error.message, /project is required/);
    const created = tool('ticket_template_run', { template: workspaceTemplate, project: PROJECT });
    assert.equal(tool('ticket_read', { ticket: created.uuid }).title, 'Workspace chore');
    tool('ticket_template_run', { template: '99999999-9999-4999-8999-000000000404' }, 1);
    assertRetired('tool', 'bakers_ticket_template_run', '--data', '{}');
  });
});
