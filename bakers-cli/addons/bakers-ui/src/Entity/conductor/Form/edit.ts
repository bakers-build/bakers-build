// The "Edit conductor" popup as a declaration over the form kernel: one
// on/off select and Save. `toObject` yields the `bakers_conductor_update`
// input. No I/O here.
import {
  declareForm,
  type FormState,
  type Option,
} from '../../../Form/index.js';
import type { ConductorDetail } from '../Data/detail.js';

interface ConductorEditOptions {
  switch: Option[];
}

interface ConductorEditValues {
  /** A non-field value the kernel carries verbatim. */
  conductor: string;
  autostart: string | null;
}

export const CONDUCTOR_EDIT_OPTIONS: ConductorEditOptions = {
  switch: [
    { id: 'on', label: 'on' },
    { id: 'off', label: 'off' },
  ],
};

export const CONDUCTOR_EDIT_FORM = declareForm<
  ConductorEditValues,
  ConductorEditOptions,
  { conductor: string; autostart: boolean }
>({
  fields: (f) => [
    f.select('autostart', 'Autostart', { from: 'switch' }),
    f.action('Save', 'submit'),
  ],
  toObject: (v) => ({
    conductor: v.conductor,
    autostart: v.autostart === 'on',
  }),
});

export type ConductorEditState = FormState<ConductorEditValues>;

/** Prefill from the conductor's current value. */
export const initialConductorEdit = (
  detail: ConductorDetail,
): ConductorEditState =>
  CONDUCTOR_EDIT_FORM.initial(CONDUCTOR_EDIT_OPTIONS, {
    conductor: detail.id,
    autostart: detail.autostart ? 'on' : 'off',
  });
