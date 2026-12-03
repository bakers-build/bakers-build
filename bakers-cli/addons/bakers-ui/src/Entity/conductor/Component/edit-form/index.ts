// The "Edit conductor" popup's body: the declared fields through the shared
// widget layer, the legend, and the site's message for a refused write. The
// ticket popup's chrome is not shared because the ticket slice already imports
// this one, and its run warning and legend are the ticket's own.
import type { VNode } from '@opentui/core';
import { columnNode, textNode } from '../../../../lib/vnode.js';
import { wrapToWidth } from '../../../../lib/width.js';
import { renderDeclaredFieldsTree } from '../../../../Widget/index.js';
import {
  CONDUCTOR_EDIT_FORM,
  CONDUCTOR_EDIT_OPTIONS,
  type ConductorEditState,
} from '../../Form/edit.js';

export const CONDUCTOR_EDIT_REGION = 'conductor-edit-form';

const WIDTH = 58;
const LEGEND =
  "Autostart = the machine's daemon starts this conductor · Esc closes and writes nothing";

const prose = (text: string, id: string): VNode[] =>
  wrapToWidth(text, WIDTH).map((row, index) =>
    textNode({ id: `${id}-${index}`, content: row }),
  );

export function conductorEditFormTree(
  s: ConductorEditState,
  message = '',
): VNode {
  return columnNode(
    CONDUCTOR_EDIT_REGION,
    renderDeclaredFieldsTree(
      CONDUCTOR_EDIT_FORM.fields,
      s,
      CONDUCTOR_EDIT_OPTIONS,
      {
        width: WIDTH,
      },
    ),
    textNode({ id: 'conductor-edit-gap', content: '' }),
    ...prose(LEGEND, 'conductor-edit-legend'),
    ...(message === '' ? [] : prose(message, 'conductor-edit-message')),
  );
}
