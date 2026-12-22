import { describe, expect, it } from 'vitest';
import {
  WHO_MIN_QUERY_LENGTH,
  whoOptionSource,
} from '../../../../src/Entity/ticket/Form/who-source.js';
import { fakeClient } from '../../../test-support.js';

// BB-299 D6/AC-5 — the two-character gate lives INSIDE the source's load():
// below WHO_MIN_QUERY_LENGTH the source returns its lead rows WITHOUT touching
// the site, and that includes the `prime('')` at open.
//
// BAKERS-623 — the candidates are the site's: `bakers_reference_options` on
// an unsaved ticket of the listed project, so only users who may be assigned
// in that project's workspace are offered.

const PROJECT = 'pppppppp-0000-0000-0000-000000000001';

const withTool = (options: Array<{ uuid: string; label: string }>) => {
  const calls: Array<{ name: string; args: Record<string, unknown> }> = [];
  const client = {
    ...fakeClient({
      documents: {
        'user/user': {
          data: [
            {
              id: 'south',
              type: 'user--user',
              attributes: { name: 'south-dev', drupal_internal__uid: 9 },
            },
          ],
        },
      },
    }),
    callTool: async (name: string, args: Record<string, unknown>) => {
      calls.push({ name, args });
      return { options };
    },
  };
  return { client, calls };
};

describe('whoOptionSource', () => {
  it('names the threshold as a constant of 2', () => {
    expect(WHO_MIN_QUERY_LENGTH).toBe(2);
  });

  it('the prime and a one-character query ask the site nothing', async () => {
    const { client, calls } = withTool([{ uuid: 'north', label: 'north-dev' }]);
    const source = whoOptionSource(client, PROJECT);
    expect(await source.load('')).toEqual({ options: [] });
    expect(await source.load('d')).toEqual({ options: [] });
    expect(calls).toEqual([]);
    expect(client.requests).toEqual([]);
  });

  it("two characters ask the project's assignee handler, and only its users are offered", async () => {
    const { client, calls } = withTool([{ uuid: 'north', label: 'north-dev' }]);
    const outcome = await whoOptionSource(client, PROJECT).load('de');
    expect(calls).toEqual([
      {
        name: 'bakers_reference_options',
        args: { project: PROJECT, field: 'assignee_user_id', query: 'de' },
      },
    ]);
    expect(outcome.options).toEqual([{ id: 'north', label: 'north-dev' }]);
    expect(client.requests).toEqual([]);
  });

  it('Unassigned leads the assignee picker', async () => {
    const { client } = withTool([{ uuid: 'north', label: 'north-dev' }]);
    const source = whoOptionSource(client, PROJECT, { unassigned: true });
    expect((await source.load('')).options.map((o) => o.label)).toEqual([
      'Unassigned',
    ]);
    expect((await source.load('de')).options.map((o) => o.label)).toEqual([
      'Unassigned',
      'north-dev',
    ]);
  });

  it('no project or a refused call is an error, never every user', async () => {
    const outcome = await whoOptionSource(fakeClient({}), undefined).load('de');
    expect(outcome.options).toEqual([]);
    expect(outcome.error).toBe('No project in scope.');

    const refused = {
      ...fakeClient({}),
      callTool: async () => {
        throw new Error('Project x does not exist or is not readable.');
      },
    };
    const denied = await whoOptionSource(refused, PROJECT).load('de');
    expect(denied).toEqual({
      options: [],
      error: 'Project x does not exist or is not readable.',
    });
  });
});
