import { expect, it } from 'vitest';
import { TicketContent } from '../../../../../src/Entity/ticket/Component/ticket-content/index.js';
import {
  ticketContentModel,
  ticketContentRowId,
} from '../../../../../src/Entity/ticket/Component/ticket-content/model.js';
import { FOREGROUND, FOREGROUND_ACTIVE } from '../../../../../src/lib/vnode.js';
import type { TicketDetailDocument } from '../../../../../src/types.js';
import type { VNode } from '@opentui/core';
import {
  childrenOf,
  nodeById,
  renderTree,
} from '../../../../render-tree.js';

const noop = () => {
  // Screen-owned callbacks; these cases inspect the tree only.
};

const doc: TicketDetailDocument = {
  data: {
    id: 'ticket-1',
    type: 'bb_ticket--bb_ticket',
    attributes: {
      identifier: 'BAKERS-332',
      title: 'links on top',
      url: 'https://b.test/bakers/ticket/bakers-332',
      origin: 'legacy-tracker#16',
      links: [
        { title: 'PR', uri: 'https://github.com/o/r/pull/229' },
        { title: 'Node', uri: 'internal:/node/1' },
      ],
    },
    relationships: {},
  },
  included: [],
};

interface LinkRowProps {
  content?:
    | string
    | { chunks: readonly { text: string; link?: { url: string } }[] };
  onMouseDown?: unknown;
  onMouse?: unknown;
  wrapMode?: string;
}

const row = (index: number): LinkRowProps | undefined => {
  const model = ticketContentModel(doc, undefined, 0);
  const tree = TicketContent({
    id: 'ticket-content',
    model,
    expandedKeys: new Set<string>(),
    select: noop,
    toggle: noop,
    activateProperty: noop,
    terminalColumns: 80,
    onDocumentTab: noop,
  });
  // The links sit in the Details card's Relations group.
  return nodeById(
    tree,
    `ticket-content-overview-sidebar-relations-links-${index}`,
  )?.props as LinkRowProps | undefined;
};

const textOf = (props: LinkRowProps | undefined): string =>
  typeof props?.content === 'object'
    ? props.content.chunks.map((chunk) => chunk.text).join('')
    : (props?.content ?? '');

// AC-2/AC-7: `* <full URL>`, the URL is the chunk's OSC 8 link, and the row
// consumes no press — the terminal opens and copies it.
it('renders each link as one `* <url>` OSC 8 row without a press handler', () => {
  for (const [index, url] of [
    'https://b.test/bakers/ticket/bakers-332',
    'https://github.com/o/r/pull/229',
  ].entries()) {
    const props = row(index);
    expect(textOf(props)).toBe(`* ${url}`);
    const chunks =
      typeof props?.content === 'object' ? props.content.chunks : [];
    expect(
      chunks.filter((c) => c.link).map((c) => [c.text, c.link?.url]),
    ).toEqual([[url, url]]);
    expect(props?.onMouseDown ?? props?.onMouse).toBeUndefined();
    // Char wrap keeps `* ` and an over-long URL on one row, then continues.
    expect(props?.wrapMode).toBe('char');
  }
});

// Like lib/hyperlink.ts: only http(s) becomes a terminal hyperlink.
it('writes a non-web link out without an OSC 8 target', () => {
  const props = row(2);
  expect(textOf(props)).toBe('* internal:/node/1');
  const chunks = typeof props?.content === 'object' ? props.content.chunks : [];
  expect(chunks.some((c) => c.link)).toBe(false);
});

it('keeps a non-web origin out of the link rows: it is a property', () => {
  expect(row(3)).toBeUndefined();
  const origin = ticketContentModel(doc, undefined, 0)
    .sidebar.groups.find((group) => group.title === 'Properties')
    ?.items.find((item) => item.key === 'origin');
  expect(origin).toEqual({ key: 'origin', value: 'legacy-tracker#16' });
});

it('paints the selected zone headline in the active colour, the others plain', () => {
  const model = ticketContentModel(doc, undefined, 0);
  const tree = TicketContent({
    id: 'ticket-content',
    model,
    expandedKeys: new Set(),
    selectedKey: 'section:Acceptance criteria',
    select: noop,
    toggle: noop,
    terminalColumns: 80,
    onDocumentTab: noop,
  });
  const fg = (key: string) =>
    nodeById(tree, `${ticketContentRowId(key)}-text`)?.props.fg;
  expect(fg('section:Acceptance criteria')).toBe(FOREGROUND_ACTIVE);
  expect(fg('section:Description')).toBe(FOREGROUND);
  expect(fg('section:Runs')).toBe(FOREGROUND);
});

const LONG = ['one', 'two', 'three', 'four', 'five', 'six', 'seven'].join('\n');

const longPlan: TicketDetailDocument = {
  ...doc,
  included: [
    {
      id: 'plan-1',
      type: 'bb_comment--bb_comment',
      attributes: { bb_comment_type: 'plan', body: { value: LONG } },
    },
  ],
};

/** The leaf whose text is exactly `text`. */
const nodeWithText = (node: VNode, text: string): VNode | undefined => {
  if (childrenOf(node).length === 0)
    return renderTree(node)[0] === text ? node : undefined;
  for (const child of childrenOf(node)) {
    const found = nodeWithText(child, text);
    if (found !== undefined) return found;
  }
  return undefined;
};

const pressLeft = (node: VNode | undefined) =>
  (
    node?.props as { onMouseDown?: (event: unknown) => void } | undefined
  )?.onMouseDown?.({ type: 'down', button: 0, stopPropagation: noop });

const planTree = (expanded: boolean, toggled: string[]) => {
  const model = ticketContentModel(longPlan, undefined, 0);
  return TicketContent({
    id: 'ticket-content',
    model,
    expandedKeys: new Set(expanded ? ['document:plan'] : []),
    select: noop,
    toggle: (key) => toggled.push(key),
    terminalColumns: 80,
    onDocumentTab: noop,
  });
};

it('ends a collapsed document tab with a more row a click opens', () => {
  const toggled: string[] = [];
  const tree = planTree(false, toggled);
  const text = renderTree(tree);
  expect(text).toContain('five');
  expect(text).not.toContain('six');
  pressLeft(nodeWithText(tree, '… +2 more lines'));
  expect(toggled).toEqual(['document:plan']);
});

it('shows an expanded document tab whole, with a less row a click closes', () => {
  const toggled: string[] = [];
  const tree = planTree(true, toggled);
  const text = renderTree(tree);
  expect(text).toContain('seven');
  expect(text.some((line) => line.includes('more lines'))).toBe(false);
  pressLeft(nodeWithText(tree, '… less'));
  expect(toggled).toEqual(['document:plan']);
});
