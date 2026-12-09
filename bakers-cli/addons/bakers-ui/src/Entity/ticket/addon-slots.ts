// The named extension points an add-on can declare, the TUI's copy of the
// web's `AddonSlots::ALL` (`addon-slots.test.ts` keeps them equal).
import type { TicketAddon } from './Data/addons.js';

export const ADDON_SLOTS = [
  'TICKET_OVERVIEW_SIDEBAR',
  'TICKET_TESTING_SIDEBAR',
] as const;
export type AddonSlot = (typeof ADDON_SLOTS)[number];

const weightIn = (addon: TicketAddon, slot: AddonSlot): number | undefined =>
  addon.slots.find((entry) => entry.slot === slot)?.weight;

/** The add-ons declaring a slot, by weight, then label case-insensitively. */
export function addonsInSlot(
  addons: readonly TicketAddon[],
  slot: AddonSlot,
): TicketAddon[] {
  const label = (addon: TicketAddon) =>
    (addon.label || addon.name).toLowerCase();
  return addons
    .filter((addon) => weightIn(addon, slot) !== undefined)
    .sort(
      (a, b) =>
        (weightIn(a, slot) ?? 0) - (weightIn(b, slot) ?? 0) ||
        (label(a) < label(b) ? -1 : label(a) > label(b) ? 1 : 0),
    );
}
