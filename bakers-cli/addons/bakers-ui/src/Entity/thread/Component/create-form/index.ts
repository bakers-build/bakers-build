// The "New thread" popup's body: the fields and the runner it will run on, or
// only the reason why nothing can be created.
import type { VNode } from '@opentui/core';
import { columnNode, textNode } from '../../../../lib/vnode.js';
import { wrapToWidth } from '../../../../lib/width.js';
import { renderDeclaredFieldsTree } from '../../../../Widget/index.js';
import {
  THREAD_CREATE_FORM,
  type ThreadCreateOptions,
  type ThreadCreateState,
} from '../../Form/create.js';

const REGION = 'thread-create-form';
const WIDTH = 58;

const prose = (id: string, text: string): VNode[] =>
  text
    .split('\n')
    .flatMap((line) => wrapToWidth(line, WIDTH))
    .map((content, index) => textNode({ id: `${id}-${index}`, content }));

export const threadCreateReasonTree = (reason: string): VNode =>
  columnNode(REGION, ...prose('thread-create-reason', reason));

export function threadCreateFormTree(
  state: ThreadCreateState,
  options: ThreadCreateOptions,
  runner: string,
  message: string,
): VNode {
  const { labelError } = options;
  return columnNode(
    REGION,
    // Above the fields: a short terminal cuts off the end of a long label list.
    ...(message === ''
      ? []
      : [
          ...prose('thread-create-message', message),
          textNode({ id: 'thread-create-message-gap', content: '' }),
        ]),
    renderDeclaredFieldsTree(THREAD_CREATE_FORM.fields, state, options, {
      width: WIDTH,
      // Only the labels have a read that can fail.
      errorFor: () =>
        labelError === undefined
          ? undefined
          : `Labels could not be loaded: ${labelError}\nA thread without labels can still be created.`,
    }),
    textNode({ id: 'thread-create-gap', content: '' }),
    ...prose(
      'thread-create-runner',
      `Runs on ${runner}. The agent opens in its terminal client.`,
    ),
  );
}
