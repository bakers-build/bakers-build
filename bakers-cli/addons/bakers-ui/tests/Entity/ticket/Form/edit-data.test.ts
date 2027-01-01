import { expect, it } from 'vitest';
import { EMPTY_EDIT_FORM_OPTIONS } from '../../../../src/Entity/ticket/Form/edit.js';
import { loadEditFormOptions } from '../../../../src/Entity/ticket/Form/edit-data.js';
import { fakeClient, toResource } from '../../../test-support.js';

const PROJECT = 'pppppppp-0000-0000-0000-000000000001';
const OTHER_PROJECT = 'pppppppp-0000-0000-0000-000000000002';
const LABEL = 'llllllll-0000-0000-0000-000000000001';

const user = (
  id: string,
  attrs: Record<string, unknown>,
  uid = 1,
): ReturnType<typeof toResource> =>
  toResource({
    id,
    type: 'user--user',
    attributes: { drupal_internal__uid: uid, ...attrs },
  });

const conductor = (
  id: string,
  attrs: Record<string, unknown>,
  project = PROJECT,
): ReturnType<typeof toResource> =>
  toResource({
    id,
    type: 'bb_conductor--bb_conductor',
    attributes: attrs,
    relationships: { project_id: { data: { id: project } } },
  });

const label = (
  id: string,
  attrs: Record<string, unknown>,
): ReturnType<typeof toResource> =>
  toResource({
    id,
    type: 'bb_term--label',
    attributes: attrs,
  });

const rows = () => ({
  user: [
    user('u0', { display_name: 'Anonymous', name: '' }, 0),
    user('u1', { display_name: 'cw', name: 'cw' }),
    user('u2', { display_name: 'tm', name: 'tm' }),
  ],
  bb_conductor: [
    conductor('c1', { label: 'cw-framework', status: 'running' }),
    conductor('c2', { label: 'tom', status: 'offline' }),
    conductor('c3', { label: 'elsewhere', status: 'running' }, OTHER_PROJECT),
  ],
  'bb_term/label': [
    label(LABEL, { name: 'work:code' }),
    label('llllllll-0000-0000-0000-000000000002', { name: 'work:docs' }),
  ],
  'bb_term/type': [
    toResource({
      id: 't1',
      type: 'bb_term--type',
      attributes: { name: 'bug' },
    }),
  ],
  'bb_term/recipe': [
    toResource({
      id: 'r1',
      type: 'bb_term--recipe',
      attributes: { name: 'drupal-bug' },
    }),
  ],
});

const TICKET = 'tttttttt-0000-0000-0000-000000000001';

/**
 * The site's `bakers_reference_options`: the server's selection handler
 * decides who may be assigned or review in the ticket's workspace. This fake
 * answers per field and records every call.
 */
const referenceTool = (
  byField: Record<string, Array<{ uuid: string; label: string }>>,
) => {
  const calls: Array<{ name: string; args: Record<string, unknown> }> = [];
  const callTool = async (name: string, args: Record<string, unknown>) => {
    calls.push({ name, args });
    const options = byField[String(args.field)];
    if (!options)
      throw new Error(`Field ${String(args.field)} is not offered.`);
    return { target_type: 'user', options };
  };
  return { calls, callTool };
};

it('Assignee and Reviewers come from the ticket workspace, never user/user', async () => {
  // The client could read a user of another workspace (`south`); the tool,
  // the server's selection handler, offers only the ticket workspace's members.
  const tool = referenceTool({
    assignee_user_id: [{ uuid: 'north', label: 'north-dev' }],
    reviewers: [{ uuid: 'north', label: 'north-dev' }],
  });
  const write = {
    ...fakeClient({
      rows: {
        ...rows(),
        user: [user('south', { display_name: 'south-dev', name: 'south-dev' })],
      },
    }),
    callTool: tool.callTool,
  };
  const opts = await loadEditFormOptions(
    { write, read: write },
    { projectId: PROJECT, ticketId: TICKET },
  );
  expect(opts.users).toEqual([{ id: 'north', label: 'north-dev' }]);
  expect(opts.reviewers).toEqual([{ id: 'north', label: 'north-dev' }]);
  expect(tool.calls).toEqual([
    {
      name: 'bakers_reference_options',
      args: { ticket: TICKET, field: 'assignee_user_id', limit: 100 },
    },
    {
      name: 'bakers_reference_options',
      args: { ticket: TICKET, field: 'reviewers', limit: 100 },
    },
  ]);
  expect(write.collections).not.toContain('user/user');
});

it('a refused or missing tool is an error and an empty bag, never every user', async () => {
  const refused = {
    ...fakeClient({ rows: rows() }),
    callTool: async () => {
      throw new Error('Ticket x does not exist or is not readable.');
    },
  };
  const opts = await loadEditFormOptions(
    { write: refused, read: refused },
    { ticketId: TICKET },
  );
  expect(opts.users).toEqual([]);
  expect(opts.reviewers).toEqual([]);
  expect(opts.errors).toEqual({
    users: 'Ticket x does not exist or is not readable.',
    reviewers: 'Ticket x does not exist or is not readable.',
  });

  const noTool = fakeClient({ rows: rows() });
  const without = await loadEditFormOptions({ read: noTool });
  expect(without.users).toEqual([]);
  expect(without.errors?.users).toBe('No connection to the site tools.');
  expect(noTool.collections).not.toContain('user/user');
});

it('loads conductors through the WRITE client', async () => {
  const write = fakeClient({ rows: rows() });
  const read = fakeClient({ rows: rows() });
  await loadEditFormOptions({ write, read }, { projectId: PROJECT });

  // The read client is never consulted while the write client answers — `pm`
  // sees the FULL conductor set and decides what a write may reference.
  // Terms ride the read client (they have no write-preferring helper).
  expect(read.collections).toEqual([
    'bb_term/type',
    'bb_term/recipe',
    'bb_term/label',
  ]);
  expect(write.collections).toEqual([
    'bb_conductor/bb_conductor',
    'bb_machine/bb_machine',
  ]);
});

it('AC-7: a throwing collection yields an empty list, the popup still opens', async () => {
  const write = fakeClient({
    rows: rows(),
    failingCollections: ['bb_conductor', 'user'],
  });
  const read = fakeClient({
    rows: rows(),
    failingCollections: ['bb_conductor', 'user', 'bb_term/label'],
  });
  const opts = await loadEditFormOptions(
    { write, read },
    { projectId: PROJECT },
  );
  expect(opts.users).toEqual([]);
  expect(opts.conductors).toEqual([]);
  expect(opts.labels).toEqual([]);
});

it('omits inactive conductors from the edit form options', async () => {
  const fixture = rows();
  fixture.bb_conductor.push(
    conductor('c4', { label: 'retired', status: 'offline', active: false }),
  );
  const options = await loadEditFormOptions(
    {
      write: fakeClient({ rows: fixture }),
      read: fakeClient({ rows: fixture }),
    },
    { projectId: PROJECT },
  );
  expect(options.conductors.map((option) => option.id)).not.toContain('c4');
});

it('AC-7: a failing WRITE list falls back to the read client, per list', async () => {
  const write = fakeClient({
    rows: rows(),
    failingCollections: ['bb_conductor'],
  });
  const read = fakeClient({ rows: rows() });
  const opts = await loadEditFormOptions(
    { write, read },
    { projectId: PROJECT },
  );
  // Conductors came from the fallback…
  expect(opts.conductors).toHaveLength(2);
  expect(read.collections.sort()).toEqual([
    'bb_conductor/bb_conductor',
    'bb_term/label',
    'bb_term/recipe',
    'bb_term/type',
  ]);
});

it('with no write client it reads through the read client alone', async () => {
  const read = fakeClient({ rows: rows() });
  await loadEditFormOptions({ read }, { projectId: PROJECT });
  expect(read.collections.sort()).toEqual([
    'bb_conductor/bb_conductor',
    'bb_machine/bb_machine',
    'bb_term/label',
    'bb_term/recipe',
    'bb_term/type',
  ]);
});

it("filters conductors to the ticket's project (an out-of-project one is a certain 422)", async () => {
  const write = fakeClient({ rows: rows() });
  const opts = await loadEditFormOptions(
    { write, read: write },
    { projectId: PROJECT },
  );
  expect(opts.conductors.map((c) => c.id)).toEqual(['c1', 'c2']);
});

it('without a project id it offers every conductor', async () => {
  const write = fakeClient({ rows: rows() });
  const opts = await loadEditFormOptions({ write, read: write });
  expect(opts.conductors.map((c) => c.id)).toEqual(['c1', 'c2', 'c3']);
});

it('a conductor label carries its liveness, so an offline one is visible', async () => {
  const write = fakeClient({ rows: rows() });
  const opts = await loadEditFormOptions(
    { write, read: write },
    { projectId: PROJECT },
  );
  expect(opts.conductors.map((c) => c.label)).toEqual([
    'cw-framework (running)',
    'tom (offline)',
  ]);
});

// ---- the edit popup's OWN policy (BB-236) ----------------------------------
//
// `conductors.ts` is a data service: it returns conductors, unfiltered and
// undecorated. Filtering to the ticket's project and putting liveness in the
// label are THIS popup's rules, so the edge of each is asserted here.

it('filters to ANY given project, not just the one the fixture calls its own', async () => {
  const write = fakeClient({ rows: rows() });
  const opts = await loadEditFormOptions(
    { write, read: write },
    { projectId: OTHER_PROJECT },
  );
  expect(opts.conductors.map((c) => c.id)).toEqual(['c3']);
});

it('a conductor with no status gets a bare label — nothing to add, nothing added', async () => {
  const write = fakeClient({
    rows: { bb_conductor: [conductor('c9', { label: 'bare' })] },
  });
  const opts = await loadEditFormOptions({ write, read: write });
  expect(opts.conductors).toEqual([{ id: 'c9', label: 'bare' }]);
});

it('BB-360: the loaded bag carries labels from label and no stateTargets', async () => {
  const write = fakeClient({ rows: rows() });
  const read = fakeClient({ rows: rows() });
  const opts = await loadEditFormOptions(
    { write, read },
    { projectId: PROJECT },
  );
  expect(opts.labels.map((l) => l.id)).toEqual([
    LABEL,
    'llllllll-0000-0000-0000-000000000002',
  ]);
  expect(opts.labels.map((l) => l.label)).toEqual(['work:code', 'work:docs']);
  expect(opts).not.toHaveProperty('stateTargets');
  // BAKERS-17: Type and Recipe read their own vocabularies the same way.
  expect(opts.ticketTypes).toEqual([{ id: 't1', label: 'bug' }]);
  expect(opts.recipes).toEqual([{ id: 'r1', label: 'drupal-bug' }]);

  const broken = fakeClient({
    rows: rows(),
    failingCollections: [
      'bb_conductor',
      'user',
      'bb_term/label',
      'bb_term/type',
      'bb_term/recipe',
    ],
  });
  const failed = await loadEditFormOptions({ write: broken, read: broken });
  expect(failed.conductors).toEqual([]);
  expect(failed.labels).toEqual([]);
  expect(failed.ticketTypes).toEqual([]);
  expect(failed.recipes).toEqual([]);
  expect(failed).not.toHaveProperty('stateTargets');
});

it('BB-360: EMPTY_EDIT_FORM_OPTIONS has labels:[] and no stateTargets', () => {
  expect(EMPTY_EDIT_FORM_OPTIONS.labels).toEqual([]);
  expect(EMPTY_EDIT_FORM_OPTIONS.reviewers).toEqual([]);
  expect(EMPTY_EDIT_FORM_OPTIONS).not.toHaveProperty('stateTargets');
});
