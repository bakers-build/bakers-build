// BB-236 — the ADAPTER between the data services and the EDIT popup. A data service
// (`conductors.ts`, `terms.ts`) returns data and knows nothing about forms;
// this module knows both sides and therefore owns the mapping to `Option` and this
// popup's policy: Assignee and Reviewers from the site's selection handler
// (BAKERS-623), conductors write-client-first, filter
// conductors to the ticket's project, put liveness in the label, load the
// `label` vocabulary for the Labels multi-select (and `type`/`recipe` for the
// Type and Recipe selects), and reorder ONLY the
// conductor ring owner-first (BB-460) — the assignee ring is unordered because
// the popup preselects the ticket's current assignee. Each rule has exactly one
// user, so each is written once, here.
//
// BB-360: labels bag replaces the constant State select targets. Parent typeahead
// is an OptionSource on the screen, not a batch bag here.

import type { Option } from '../../../Form/index.js';
import {
  type Conductor,
  listConductorsPreferringWrite,
} from '../../conductor/Data/conductors.js';
import { listTerms } from '../../term/Data/terms.js';
import type { OptionClients } from '../../transport.js';
import type { EditFormOptions } from './edit.js';
import { loadReferenceOptions } from './reference-options.js';

/**
 * Stable-partition the matching rows to the front: index 0 is what a ring
 * defaults to.
 */
const ownFirst = <T>(rows: T[], isOwn: (row: T) => boolean): T[] => [
  ...rows.filter(isOwn),
  ...rows.filter((row) => !isOwn(row)),
];

/** The two clients an edit-options load may use, by role. */
export type EditFormClients = OptionClients;

export interface EditFormHints {
  /** The ticket's project; conductors are filtered to it. */
  projectId?: string | undefined;
  /** The launcher's user uuid; hoists everything the machine's user owns (BB-460). */
  ownerUserId?: string | undefined;
  /** The ticket whose field handlers decide the Assignee and Reviewers bags. */
  ticketId?: string | undefined;
}

/** shortcut: the tool caps a page at 100, enough for one workspace; page when one grows past it. */
const USER_OPTION_LIMIT = 100;

/** The vocabulary this popup offers as its labels (BB-360 D9 / D11). */
const LABEL_VOCABULARY = 'label';
/** The vocabularies of the single-valued `ticket_type` / `recipe` (BAKERS-17). */
const TYPE_VOCABULARY = 'type';
const RECIPE_VOCABULARY = 'recipe';

/**
 * `conductor_id` carries BbConductorProjectMatch, so an out-of-project conductor is
 * a guaranteed 422. No project id ⇒ no filter.
 */
const inProject = (
  conductors: Conductor[],
  projectId: string | undefined,
): Conductor[] =>
  projectId ? conductors.filter((c) => c.projectId === projectId) : conductors;

/**
 * `… (status)`, so handing work to an offline conductor is a visible choice rather
 * than an accident. Nothing to add when there is no status to add.
 */
const withStatusSuffix = (c: Conductor): Option => ({
  id: c.id,
  label: c.status ? `${c.label} (${c.status})` : c.label,
});

export async function loadEditFormOptions(
  clients: EditFormClients,
  hints: EditFormHints = {},
): Promise<EditFormOptions> {
  // Terms have no write-preferring helper: they are not write-gated the way
  // assignees/conductors are. Fail-open to [] when the read client is absent or
  // the vocabulary throws (D11).
  const termsPromise = (vocabulary: string): Promise<Option[]> =>
    clients.read
      ? listTerms(clients.read, vocabulary).then(
          (outcome) =>
            outcome.rows.map((t) => ({ id: t.id, label: t.label })) as Option[],
          () => [] as Option[],
        )
      : Promise.resolve([] as Option[]);

  // The field's handler decides; no ticket is refused by the site (AC7).
  const userOptions = (field: string) =>
    loadReferenceOptions(clients.write ?? clients.read, {
      ticket: hints.ticketId,
      field,
      limit: USER_OPTION_LIMIT,
    });

  const [users, conductors, ticketTypes, recipes, labels, reviewers] =
    await Promise.all([
      userOptions('assignee_user_id'),
      listConductorsPreferringWrite(clients),
      termsPromise(TYPE_VOCABULARY),
      termsPromise(RECIPE_VOCABULARY),
      termsPromise(LABEL_VOCABULARY),
      userOptions('reviewers'),
    ]);
  return {
    users: users.options,
    reviewers: reviewers.options,
    conductors: ownFirst(
      inProject(conductors, hints.projectId).filter((c) => c.active),
      (c) =>
        hints.ownerUserId !== undefined && c.ownerUserId === hints.ownerUserId,
    ).map(withStatusSuffix),
    ticketTypes,
    recipes,
    labels,
    ...(users.error === undefined && reviewers.error === undefined
      ? {}
      : { errors: { users: users.error, reviewers: reviewers.error } }),
  };
}
