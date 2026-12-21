import type { DrupalJsonApiParams } from 'drupal-jsonapi-params';
import { expect, it, vi } from 'vitest';
import {
  listAllUsers,
  resolveWhoCandidate,
  WHO_PAGE_SIZE,
} from '../../../../src/Entity/user/Data/users.js';
import type { DropshClient } from '../../../../src/types.js';
import { fakeClient } from '../../../test-support.js';

// BB-236 — the USER data service returns USERS. Everything asserted here is a
// property of the data: the fields, the label fallbacks, the `uid` typing, and the
// read strategies. Nothing here knows a popup exists — no ordering, no
// filtering, no `Option`. Those are the adapters' rules and are asserted in
// `edit-data.test.ts`.

const rawUser = (id: string, attrs: Record<string, unknown> = {}) => ({
  id,
  type: 'user--user',
  attributes: attrs,
});

/** One page of `user/user`, as `listAllUsers` reads it. */
const usersDoc = (...data: ReturnType<typeof rawUser>[]) =>
  fakeClient({ documents: { 'user/user': { data } } });

it('a user carries id, label, username and uid — and nothing else', async () => {
  const client = usersDoc(
    rawUser('u1', {
      display_name: 'cw',
      name: 'cw-login',
      drupal_internal__uid: 3,
    }),
  );
  expect((await listAllUsers(client)).rows).toEqual([
    { id: 'u1', label: 'cw', name: 'cw-login', uid: 3 },
  ]);
});

it('the label falls back display_name → name → uuid, and is never empty', async () => {
  const client = usersDoc(
    rawUser('u2', { name: 'tm' }),
    rawUser('u3'),
    // An EMPTY string is not a label — Anonymous has `name: ''`.
    rawUser('u0', { display_name: '', name: '' }),
  );
  expect((await listAllUsers(client)).rows.map((u) => u.label)).toEqual([
    'tm',
    'u3',
    'u0',
  ]);
});

it('`uid` is a number, so Anonymous`s 0 stays comparable; absent is undefined', async () => {
  const client = usersDoc(
    rawUser('u0', { display_name: 'Anonymous', drupal_internal__uid: 0 }),
    // A uid that never loaded is `undefined`, NOT 0 — the distinction any
    // Anonymous filter rests on. A non-numeric value is no uid either.
    rawUser('u9'),
    rawUser('u8', { drupal_internal__uid: '0' }),
  );
  const users = (await listAllUsers(client)).rows;
  expect(users[0]?.uid).toBe(0);
  expect(users[1]?.uid).toBeUndefined();
  expect(users[2]?.uid).toBeUndefined();
});

it('listAllUsers follows every page and refuses withheld identities', async () => {
  const get = vi.fn(async (_path: string, params?: unknown) => {
    const query = decodeURIComponent(
      (params as DrupalJsonApiParams | undefined)?.getQueryString() ?? '',
    );
    return query.includes('page[offset]')
      ? {
          data: [
            rawUser('u2', {
              display_name: 'Second',
              drupal_internal__uid: 3,
            }),
          ],
        }
      : {
          data: [
            rawUser('u1', {
              display_name: 'First',
              drupal_internal__uid: 2,
            }),
          ],
          links: { next: 'page-2' },
        };
  });
  const complete = { get, collection: vi.fn() } as unknown as DropshClient;
  expect((await listAllUsers(complete)).rows.map(({ id }) => id)).toEqual([
    'u1',
    'u2',
  ]);
  for (const [, params] of get.mock.calls) {
    const query = decodeURIComponent(
      (params as DrupalJsonApiParams).getQueryString(),
    );
    expect(query).toContain('sort=drupal_internal__uid');
  }

  const withheld = {
    get: vi.fn().mockResolvedValue({
      data: [],
      meta: { omitted: { detail: 'denied' } },
    }),
    collection: vi.fn(),
  } as unknown as DropshClient;
  const outcome = await listAllUsers(withheld);
  expect(outcome.rows).toEqual([]);
  expect(outcome.error).toContain('withheld');
});

// ---- BB-287 D4: the mine toggle's identity resolution ---------------------
//
// Same user read as the Who picker, but EXACT: the toggle filters tickets on
// the resolved uuid, so a CONTAINS hit on a sibling name ('cw' ⊂ 'cw2') would
// filter on the wrong user.

it('resolveWhoCandidate filters name EXACTLY — no CONTAINS — and pages at WHO_PAGE_SIZE', async () => {
  const client = fakeClient({ documents: { 'user/user': { data: [] } } });
  await resolveWhoCandidate(client, 'cw');
  const params = client.requests[0]?.params as {
    getQueryString(): string;
  };
  const s = decodeURIComponent(params.getQueryString());
  expect(s).toContain('filter[name]=cw');
  expect(s).not.toContain('CONTAINS');
  expect(s).toContain(`page[limit]=${WHO_PAGE_SIZE}`);
});

// `me()` answers with the account's uuid since machines are identified by uuid,
// so the current user arrives as a uuid; a name must still resolve by name.
it('resolveWhoCandidate looks a uuid up by id, not by name', async () => {
  const client = fakeClient({ documents: { 'user/user': { data: [] } } });
  await resolveWhoCandidate(client, '7ec10a10-9703-4f6b-8ae1-7087315d2471');
  const params = client.requests[0]?.params as {
    getQueryString(): string;
  };
  const s = decodeURIComponent(params.getQueryString());
  expect(s).toContain('filter[id]=7ec10a10-9703-4f6b-8ae1-7087315d2471');
  expect(s).not.toContain('filter[name]');
});

it('resolveWhoCandidate returns at most the FIRST match, mapped like a Who candidate', async () => {
  const client = fakeClient({
    documents: {
      'user/user': {
        data: [
          rawUser('u1', {
            display_name: 'Christoph',
            name: 'cw',
            drupal_internal__uid: 2,
          }),
          rawUser('u2', { name: 'cw', drupal_internal__uid: 3 }),
        ],
      },
    },
  });
  expect((await resolveWhoCandidate(client, 'cw')).rows).toEqual([
    { id: 'u1', label: 'Christoph', uid: 2 },
  ]);
});

it('resolveWhoCandidate drops the uid-0 row', async () => {
  const client = fakeClient({
    documents: {
      'user/user': {
        data: [rawUser('u0', { name: 'cw', drupal_internal__uid: 0 })],
      },
    },
  });
  expect((await resolveWhoCandidate(client, 'cw')).rows).toEqual([]);
});

it('resolveWhoCandidate keeps the outcome shape on a failing read; empty success is no error', async () => {
  const failing = fakeClient({ failingPaths: ['user/user'] });
  const outcome = await resolveWhoCandidate(failing, 'cw');
  expect(outcome.rows).toEqual([]);
  expect(outcome.error).toBe('no user/user');
  const empty = await resolveWhoCandidate(fakeClient({}), 'cw');
  expect(empty.rows).toEqual([]);
  expect(empty.error).toBeUndefined();
});
