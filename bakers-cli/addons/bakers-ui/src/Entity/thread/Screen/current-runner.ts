import type { ScreenContext } from '../../../Screen/screen.js';
import {
  type CheckoutRunner,
  readCheckoutRunners,
} from '../../conductor/Data/checkout-runners.js';
import type { OwnerIdentity } from '../../conductor/Data/own-rows.js';
import { createConductorProcessHost } from '../../conductor/Data/process.js';

/** This checkout's runners of the open project, as far as threads need them. */
export interface CurrentRunners {
  /** The registered ones the user owns, online or not: their threads can be ended here. */
  readonly ownIds: readonly string[];
  /** Where a new thread runs, or why there is no such place. */
  readonly target:
    | { readonly id: string; readonly label: string }
    | { readonly reason: string };
  /** Every runner here is someone else's, so creating is not offered at all. */
  readonly foreign: boolean;
}

const none = (reason: string, foreign = false): CurrentRunners => ({
  ownIds: [],
  target: { reason },
  foreign,
});

export async function readCurrentRunners(
  context: ScreenContext,
  identity: OwnerIdentity,
): Promise<CurrentRunners> {
  const { services, project } = context;
  if (!services || !project)
    throw new Error('Threads requires project context');
  const host = services.conductorProcess ?? createConductorProcessHost();
  const runners = await readCheckoutRunners({
    bakersDir: services.bakersDir,
    projectId: project.id,
    projectName: project.name,
    client: services.client,
    thisHostKey: await host.thisHostKey(),
    now: context.nowSeconds?.() ?? Math.floor(Date.now() / 1000),
  });
  if (runners.length === 0)
    return none('No runner for this project in this checkout.');
  const me = await identity.resolve(services.client, services.currentUser);
  if (me.kind === 'unavailable')
    return none(`Your account could not be read: ${me.reason}`);
  const own = runners.flatMap(({ record }) =>
    record?.ownerUserId === me.id ? [record] : [],
  );
  const ownIds = own.map(({ id }) => id);
  // The first in Overview's order: there is no picker.
  const online = own.find((record) => record.derivedStatus === 'online');
  if (online)
    return {
      ownIds,
      target: { id: online.id, label: online.label },
      foreign: false,
    };
  const startable = runners.find(
    ({ record }) => !record || ownIds.includes(record.id),
  );
  if (!startable)
    return none(
      'The runner of this checkout belongs to someone else. Only its owner can create a thread on it.',
      true,
    );
  return { ownIds, target: { reason: notRunning(startable) }, foreign: false };
}

const notRunning = ({ stem, record }: CheckoutRunner): string =>
  `The runner ${record ? `${record.label} is offline` : `${stem} was never started`}. Start it on the project's Overview tab.`;
