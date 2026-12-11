// The web's placement, read from the configuration the web renders from: the
// ticket page's Display Builder tree, the property form display, the inspector
// groups and document kinds in bb_core, and the tickets view. Test support for
// `placement.test.ts`; the TUI side is `src/Entity/ticket/placement.ts`.
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parse } from 'yaml';
import type { Placement } from '../../../src/Entity/ticket/placement.js';

const repo = join(
  dirname(fileURLToPath(import.meta.url)),
  ...Array(6).fill('..'),
);
const read = (path: string): string => readFileSync(join(repo, path), 'utf8');
const yaml = (path: string): any => parse(read(path));

/** The TUI's list screens and the web list display each mirrors. */
export const LIST_DISPLAYS = ['my_work', 'project_tickets'] as const;

const components = (slot: any): any[] =>
  (slot?.sources ?? []).filter((s: any) => s.source_id === 'component');

/** The main area's zones: headed components, and the child-ticket row the TUI calls Sub-tickets. */
const canvasZones = (slot: any): string[] =>
  (slot?.sources ?? []).flatMap((s: any) =>
    s.source_id === 'bb_ticket_child_tickets'
      ? ['Sub-tickets']
      : s.source_id === 'component'
        ? [token(slotsOf(s).heading) ?? '?']
        : [],
  );

const token = (slot: any): string | undefined =>
  (slot?.sources ?? []).find((s: any) => s.source_id === 'token')?.source
    ?.value;

const slotsOf = (source: any): any => source.source.component.slots;

const PARTS: Record<string, string> = { actions: 'Write', content: 'List' };

/** One inspector row's label: a zone's heading, the property form, an add-on slot's name, a collapsible's label. */
const inspectorRow = (row: any): string => {
  if (row.source_id === 'entity_form') return 'Properties';
  if (row.source_id === 'bb_ticket_addons') return row.source.slot;
  const slots = slotsOf(row);
  if (slots.heading) return token(slots.heading) ?? '?';
  const label = token(slots.label);
  if (label !== undefined) return label;
  const group = slots.label.sources[0].source.group as string;
  return group.charAt(0).toUpperCase() + group.slice(1);
};

const phpArray = (path: string, pattern: RegExp): string[] =>
  [...read(path).matchAll(pattern)].map((match) => match[1] as string);

const ticketPage = (display: any): Placement => {
  const canvas = display.third_party_settings.display_builder.sources[0];
  const inspector = components(slotsOf(canvas).inspector)[0];
  const rows = slotsOf(inspector).rows.sources as any[];
  const reviews = rows.find((row) => inspectorRow(row) === 'Reviews');
  const code = rows.find((row) => inspectorRow(row) === 'Code');
  const codeHasDeployments = slotsOf(code).content.sources.some(
    (s: any) =>
      s.source?.plugin_id === 'views_block:ticket_relations-deployments',
  );
  const groups = read(
    'web/modules/custom/bb_core/src/Ticket/TicketInspectorRows.php',
  );
  const codeFields = /'code' => \[([^\]]*)\]/.exec(groups)?.[1] ?? '';
  return {
    tabs: [],
    canvas: canvasZones(slotsOf(canvas).main),
    documents: phpArray(
      'web/modules/custom/bb_core/src/Ticket/TicketDocuments.php',
      /'\w+' => new TranslatableMarkup\('([^']+)'\)/g,
    ),
    inspector: rows.map(inspectorRow),
    reviews: Object.keys(slotsOf(reviews))
      .filter((slot) => PARTS[slot] !== undefined)
      .map((slot) => PARTS[slot] as string),
    code: [
      ...[...codeFields.matchAll(/'(\w+)'/g)].map((m) => m[1] as string),
      ...(codeHasDeployments ? ['deployments'] : []),
    ],
  };
};

const properties = (form: any): string[] =>
  Object.entries(form.content as Record<string, { weight: number }>)
    .sort(([a, x], [b, y]) => x.weight - y.weight || a.localeCompare(b))
    .map(([field]) => field);

/** A display's own option, else the default display's. */
const option = (view: any, display: string, name: string): any =>
  view.display[display].display_options[name] ??
  view.display.default.display_options[name];

const listDisplay = (view: any, display: string): Placement => {
  const columns = option(view, display, 'style').options.columns as Record<
    string,
    string
  >;
  const cells = new Map<string, string[]>();
  for (const [field, target] of Object.entries(columns))
    cells.set(target, [...(cells.get(target) ?? []), field]);
  const pager = option(view, display, 'pager');
  const filters = option(view, display, 'filters') as Record<string, any>;
  return {
    [`${display}.columns`]: [...cells.values()].map((merged) =>
      merged.join(' + '),
    ),
    [`${display}.pager`]: [
      pager.type,
      `${pager.options.items_per_page} per page`,
      ...(pager.options.expose?.items_per_page ? ['per-page choice'] : []),
    ],
    [`${display}.filters`]: Object.values(filters)
      .filter((filter) => filter.exposed === true)
      .map((filter) => filter.expose.identifier as string)
      .sort(),
  };
};

/** The web's placement as parsed config, keyed like `TICKET_PLACEMENT`. */
export function webPlacement(): Placement {
  const view = yaml('config/sync/views.view.tickets.yml');
  return {
    ...ticketPage(
      yaml('config/sync/core.entity_view_display.bb_ticket.bb_ticket.full.yml'),
    ),
    properties: properties(
      yaml(
        'config/sync/core.entity_form_display.bb_ticket.bb_ticket.property.yml',
      ),
    ),
    ...Object.assign(
      {},
      ...LIST_DISPLAYS.map((display) => listDisplay(view, display)),
    ),
  };
}

/** The ids `README.md` › `## Terminal deviations` names. */
export function readmeDeviations(): string[] {
  const readme = read('bakers-cli/addons/bakers-ui/README.md');
  const start = readme.indexOf('\n## Terminal deviations\n');
  if (start < 0) return [];
  const rest = readme.slice(start + 1);
  const end = rest.slice(3).search(/\n## /);
  const section = end < 0 ? rest : rest.slice(0, end + 3);
  return [...section.matchAll(/^- `([^`]+)` — \S/gm)].map(
    (m) => m[1] as string,
  );
}
