import type { VNode } from '@opentui/core';
import { expect, it } from 'vitest';
import {
  ADDONS_KEY,
  TicketContent,
} from '../../../../../src/Entity/ticket/Component/ticket-content/index.js';
import {
  ticketContentModel,
  ticketContentRowId,
} from '../../../../../src/Entity/ticket/Component/ticket-content/model.js';
import type { TicketAddon } from '../../../../../src/Entity/ticket/Data/addons.js';
import { FOREGROUND, FOREGROUND_ACTIVE } from '../../../../../src/lib/vnode.js';
import type { TicketDetailDocument } from '../../../../../src/types.js';
import { childrenOf, nodeById, renderTree } from '../../../../render-tree.js';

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
        { uri: 'https://github.com/o/r/pull/230' },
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

// One row per link: its title, or its type without one; the URL is the OSC 8
// target only, and the row consumes no press — the terminal opens it.
it('renders each link as one `* <title>` row with the URL as its OSC 8 target', () => {
  for (const [index, [label, url]] of [
    ['ticket', 'https://b.test/bakers/ticket/bakers-332'],
    ['PR', 'https://github.com/o/r/pull/229'],
    ['pull request', 'https://github.com/o/r/pull/230'],
  ].entries()) {
    const props = row(index);
    expect(textOf(props)).toBe(`* ${label}`);
    expect(textOf(props)).not.toContain('://');
    const chunks =
      typeof props?.content === 'object' ? props.content.chunks : [];
    expect(
      chunks.filter((c) => c.link).map((c) => [c.text, c.link?.url]),
    ).toEqual([[label, url]]);
    expect(props?.onMouseDown ?? props?.onMouse).toBeUndefined();
  }
});

// Like lib/hyperlink.ts: only http(s) becomes a terminal hyperlink.
it('writes a non-web link by its title without an OSC 8 target', () => {
  const props = row(3);
  expect(textOf(props)).toBe('* Node');
  const chunks = typeof props?.content === 'object' ? props.content.chunks : [];
  expect(chunks.some((c) => c.link)).toBe(false);
});

it('keeps a non-web origin out of the link rows: it is a property', () => {
  expect(row(4)).toBeUndefined();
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
    selectedKey: 'section:Runs',
    select: noop,
    toggle: noop,
    terminalColumns: 80,
    onDocumentTab: noop,
  });
  const fg = (key: string) =>
    nodeById(tree, `${ticketContentRowId(key)}-text`)?.props.fg;
  expect(fg('section:Runs')).toBe(FOREGROUND_ACTIVE);
  expect(fg('section:Description')).toBe(FOREGROUND);
});

const LONG = ['one', 'two', 'three', 'four', 'five', 'six', 'seven'].join('\n');

const longPlan: TicketDetailDocument = {
  ...doc,
  data: {
    ...doc.data,
    relationships: {
      documents: { data: [{ type: 'bb_comment--bb_comment', id: 'plan-1' }] },
    },
  },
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

it('draws the Documents heading like the other zone headlines', () => {
  const tree = planTree(false, []);
  const look = (id: string) => {
    const props = nodeById(tree, id)?.props as
      | {
          fg?: unknown;
          content?: {
            chunks: readonly { text: string; attributes?: number }[];
          };
        }
      | undefined;
    return {
      fg: props?.fg,
      text: props?.content?.chunks.map((chunk) => chunk.text).join(''),
      attributes: props?.content?.chunks.map((chunk) => chunk.attributes ?? 0),
    };
  };
  const description = look(`${ticketContentRowId('section:Description')}-text`);
  const documents = look(
    'ticket-content-overview-zone-documents-headline-text',
  );
  expect(description.text).toBe('* Description');
  expect(documents.text).toBe('* Documents');
  expect(documents.fg).toBe(description.fg);
  expect(documents.attributes).toEqual(description.attributes);
});

const addon = (name: string, slots: TicketAddon['slots']): TicketAddon => ({
  id: name,
  name,
  version: '1',
  contract: 2,
  label: name,
  messages: [
    {
      key: 'go',
      label: `Send ${name}`,
      input: null,
      access: 'view',
      access_ok: true,
    },
  ],
  latest: null,
  slots,
});

const overview = (addons: TicketAddon[]): VNode =>
  TicketContent({
    id: 'ticket-content',
    model: ticketContentModel(doc, undefined, 0),
    expandedKeys: new Set(),
    select: noop,
    toggle: noop,
    terminalColumns: 80,
    onDocumentTab: noop,
    addonsPreview: { conductor: null, addons },
  });

it('overview card omits an add-on without slots', () => {
  const text = renderTree(
    overview([
      addon('ports', [{ slot: 'TICKET_OVERVIEW_SIDEBAR', weight: 0 }]),
      addon('legacy', []),
      addon('tester', [{ slot: 'TICKET_TESTING_SIDEBAR', weight: 0 }]),
    ]),
  ).join('\n');
  expect(text).toContain('Send ports');
  expect(text).not.toContain('Send legacy');
  expect(text).not.toContain('Send tester');
});

it('draws the overview slot where placement puts it, after Reviews', () => {
  const text = renderTree(
    overview([
      addon('ports', [{ slot: 'TICKET_OVERVIEW_SIDEBAR', weight: 0 }]),
    ]),
  ).join('\n');
  expect(text.indexOf('Send ports')).toBeGreaterThan(text.indexOf('Reviews'));
  expect(text.indexOf('Send ports')).toBeLessThan(text.indexOf('Properties'));
});

it('draws nothing for the slot when no add-on declares it', () => {
  const tree = overview([
    addon('legacy', []),
    addon('tester', [{ slot: 'TICKET_TESTING_SIDEBAR', weight: 0 }]),
  ]);
  expect(nodeById(tree, ticketContentRowId(ADDONS_KEY))).toBeUndefined();
});
