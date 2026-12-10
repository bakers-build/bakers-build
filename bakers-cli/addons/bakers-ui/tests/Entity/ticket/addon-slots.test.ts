import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';
import {
  ADDON_SLOTS,
  addonsInSlot,
} from '../../../src/Entity/ticket/addon-slots.js';
import type { TicketAddon } from '../../../src/Entity/ticket/Data/addons.js';

// The web names the slots in `AddonSlots.php`; the TUI's list must match it.
const php = readFileSync(
  join(
    dirname(fileURLToPath(import.meta.url)),
    ...Array(6).fill('..'),
    'web/modules/custom/bb_addon/src/AddonSlots.php',
  ),
  'utf8',
);

const addon = (
  name: string,
  label: string,
  slots: TicketAddon['slots'],
): TicketAddon => ({
  id: name,
  name,
  version: '1',
  contract: 2,
  label,
  messages: [],
  latest: null,
  slots,
});

describe('addon slots', () => {
  it('ADDON_SLOTS equals AddonSlots::ALL', () => {
    const values = Object.fromEntries(
      [...php.matchAll(/const string (\w+) = '([^']+)';/g)].map((m) => [
        m[1],
        m[2],
      ]),
    );
    const all = /const array ALL = \[([^\]]*)\];/.exec(php)?.[1] ?? '';
    expect(
      [...all.matchAll(/self::(\w+)/g)].map((m) => values[m[1] as string]),
    ).toEqual([...ADDON_SLOTS]);
  });

  it('addonsInSlot orders by weight then label', () => {
    const slot = 'TICKET_TESTING_SIDEBAR';
    const addons = [
      addon('b', 'Beta', [{ slot, weight: 0 }]),
      addon('a', 'alpha', [{ slot, weight: 0 }]),
      addon('z', 'Zed', [{ slot, weight: -1 }]),
      addon('n', '', [{ slot, weight: 0 }]),
    ];
    expect(addonsInSlot(addons, slot).map((a) => a.label || a.name)).toEqual([
      'Zed',
      'alpha',
      'Beta',
      'n',
    ]);
  });

  it('addonsInSlot skips add-ons without the slot', () => {
    const addons = [
      addon('none', 'None', []),
      addon('other', 'Other', [{ slot: 'TICKET_TESTING_SIDEBAR', weight: 0 }]),
      addon('ports', 'Ports', [{ slot: 'TICKET_OVERVIEW_SIDEBAR', weight: 0 }]),
    ];
    expect(
      addonsInSlot(addons, 'TICKET_OVERVIEW_SIDEBAR').map((a) => a.name),
    ).toEqual(['ports']);
  });
});
