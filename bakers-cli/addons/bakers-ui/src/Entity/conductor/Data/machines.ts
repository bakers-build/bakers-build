import { toUnixSeconds } from '@bakers-build/core';
import { DrupalJsonApiParams } from 'drupal-jsonapi-params';
import type { DropshClient, JsonApiResource } from '../../../types.js';
import type { ListTable, Page } from '../../collection.js';
import { deriveConductorStatus } from './liveness.js';

/** One machine of the control plane, as the Machines tab lists it. */
export interface MachineRow {
  id: string;
  name: string;
  /** The machine_id the site tools take. */
  hostKey: string;
  /** Online when any of its conductors is. */
  online: boolean;
  /** The tickets it has taken on; on an older server its active runs. */
  ticketsTaken: number;
  conductorIds: string[];
  ownerUserId: string | null;
}

const relId = (resource: JsonApiResource, name: string): string | null => {
  const data = resource.relationships?.[name]?.data;
  return data && !Array.isArray(data) ? data.id : null;
};

/**
 * The machines of these conductors, grouped from one conductor read with the
 * machine sideloaded; `machineId` narrows the read to one machine's detail.
 *
 * shortcut: a machine without a conductor, or past the first 50 conductors,
 * is not listed; read `bb_machine` directly when that matters.
 */
export const listMachineRows = async (
  client: DropshClient,
  ownerUserId: string | undefined,
  nowSeconds: number,
  machineId?: string,
): Promise<Page<MachineRow>> => {
  const params = new DrupalJsonApiParams()
    .addInclude(['machine'])
    .addSort('drupal_internal__id', 'ASC')
    .addPageLimit(50);
  if (ownerUserId) params.addFilter('owner_user_id.id', ownerUserId);
  if (machineId) params.addFilter('machine.id', machineId);
  const doc = (await client.get('bb_conductor/bb_conductor', params)) as {
    data?: JsonApiResource[];
    included?: JsonApiResource[];
  };
  const machines = new Map<string, MachineRow>();
  for (const included of doc.included ?? []) {
    if (!included.id || included.type !== 'bb_machine--bb_machine') continue;
    const attrs = included.attributes ?? {};
    machines.set(included.id, {
      id: included.id,
      name: String(attrs.name || attrs.host_key || '(unnamed)'),
      hostKey: String(attrs.host_key ?? ''),
      online: false,
      ticketsTaken: Number(attrs.tickets_taken ?? attrs.current_load ?? 0),
      conductorIds: [],
      ownerUserId: relId(included, 'owner_user_id'),
    });
  }
  for (const conductor of doc.data ?? []) {
    const row = machines.get(relId(conductor, 'machine') ?? '');
    if (!row || !conductor.id) continue;
    row.conductorIds.push(conductor.id);
    const attrs = conductor.attributes ?? {};
    const status = deriveConductorStatus(
      {
        present: true,
        status: typeof attrs.status === 'string' ? attrs.status : null,
        lastSeen: toUnixSeconds(attrs.last_seen),
        leaseExpiresAt: toUnixSeconds(attrs.lease_expires_at),
      },
      nowSeconds,
    );
    row.online ||= status === 'online';
  }
  const rows = [...machines.values()].filter((m) => m.conductorIds.length > 0);
  return { rows, hasNext: false, page: 0, total: rows.length, window: null };
};

export const MACHINE_TABLE: ListTable<MachineRow> = {
  noun: 'machine',
  emptyMessage: 'No machines with runners.',
  columns: [
    {
      key: 'name',
      label: 'NAME',
      width: 0,
      min: 20,
      grow: 2,
      fields: ['name'],
      get: (row) => row.name,
    },
    {
      key: 'status',
      label: 'STATUS',
      width: 10,
      fields: ['status'],
      get: (row) => (row.online ? 'online' : 'offline'),
    },
    {
      key: 'tickets',
      label: 'TICKETS',
      width: 8,
      fields: ['tickets_taken'],
      get: (row) => String(row.ticketsTaken),
    },
    {
      key: 'conductors',
      label: 'RUNNERS',
      width: 12,
      fields: ['machine'],
      get: (row) => String(row.conductorIds.length),
    },
  ],
};
