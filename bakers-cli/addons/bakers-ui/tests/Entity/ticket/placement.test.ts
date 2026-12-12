import { describe, expect, it } from 'vitest';
import {
  placementDrift,
  TICKET_PLACEMENT,
} from '../../../src/Entity/ticket/placement.js';
import {
  LIST_DISPLAYS,
  readmeDeviations,
  webPlacement,
} from './web-placement.js';

// The web decides placement in config; `bakers ui` mirrors it in
// `placement.ts`. Any difference the README does not name fails here.
const web = webPlacement();

describe('ticket detail placement', () => {
  it('reads the web page the TUI mirrors', () => {
    // Known-good inventory at the time of writing; a web change shows up as a
    // drift below, this only proves the parser reads the right nodes.
    expect(web.canvas).toEqual([
      'Description',
      'Sub-tickets',
      'Acceptance criteria',
      'Runs',
      'Documents',
    ]);
    expect(web.inspector).toEqual([
      'Reviews',
      'TICKET_OVERVIEW_SIDEBAR',
      'Properties',
      'Code',
      'Billing',
    ]);
    expect(web.documents).toEqual(['Spec', 'Plan', 'Test plan', 'Review']);
    expect(web.properties?.slice(0, 3)).toEqual([
      'assignee_user_id',
      'reviewers',
      'conductor_id',
    ]);
  });

  for (const region of [
    'tabs',
    'canvas',
    'documents',
    'inspector',
    'reviews',
    'properties',
    'code',
  ])
    it(`places ${region} like the web, apart from named deviations`, () => {
      const only = (placement: typeof web) => ({
        [region]: placement[region] ?? [],
      });
      const deviations = readmeDeviations().filter((id) =>
        id.startsWith(`${region}:`),
      );
      expect(
        placementDrift(only(web), only(TICKET_PLACEMENT), deviations),
      ).toEqual([]);
    });
});

describe('ticket lists', () => {
  it('reads the web lists the TUI mirrors', () => {
    for (const display of LIST_DISPLAYS) {
      expect(web[`${display}.columns`]).toEqual([
        'title',
        'state',
        'assignee + conductor',
        'changed',
      ]);
      expect(web[`${display}.pager`]?.slice(0, 2)).toEqual([
        'full',
        '20 per page',
      ]);
    }
  });

  for (const display of LIST_DISPLAYS)
    for (const part of ['columns', 'pager', 'filters'])
      it(`${display} ${part} follow the web, apart from named deviations`, () => {
        const region = `${display}.${part}`;
        const only = (placement: typeof web) => ({
          [region]: placement[region] ?? [],
        });
        const deviations = readmeDeviations().filter((id) =>
          id.startsWith(`${region}:`),
        );
        expect(
          placementDrift(only(web), only(TICKET_PLACEMENT), deviations),
        ).toEqual([]);
      });
});

describe('deviations', () => {
  it('names every difference once, and nothing else', () => {
    const listed = readmeDeviations();
    expect(new Set(listed).size).toBe(listed.length);
    expect(placementDrift(web, TICKET_PLACEMENT, listed)).toEqual([]);
  });

  it('reports a deviation the code no longer has', () => {
    expect(
      placementDrift({ canvas: ['A'] }, { canvas: ['A'] }, ['canvas:b']),
    ).toEqual(['stale canvas:b']);
  });
});

describe('drift detection', () => {
  const swap = (items: readonly string[], a: number, b: number): string[] => {
    const next = [...items];
    [next[a], next[b]] = [next[b] as string, next[a] as string];
    return next;
  };

  it('turns a reordered canvas zone or list column into drift', () => {
    const changed = {
      ...web,
      canvas: swap(web.canvas ?? [], 1, 2),
      'my_work.columns': swap(web['my_work.columns'] ?? [], 0, 1),
    };
    expect(
      placementDrift(changed, TICKET_PLACEMENT, readmeDeviations()),
    ).toEqual(['canvas:order', 'my_work.columns:order']);
  });

  it('turns a new web zone into drift', () => {
    const changed = { ...web, canvas: [...(web.canvas ?? []), 'Time'] };
    expect(
      placementDrift(changed, TICKET_PLACEMENT, readmeDeviations()),
    ).toEqual(['canvas:time']);
  });

  it('refuses unnamed TUI-only items between the web items', () => {
    expect(
      placementDrift({ r: ['A', 'B'] }, { r: ['A', 'X', 'B'] }, []),
    ).toEqual(['r:x', 'r:interleaved']);
  });

  it('lets a named TUI-only item sit between the web items', () => {
    expect(
      placementDrift({ r: ['A', 'B'] }, { r: ['A', 'X', 'B'] }, ['r:x']),
    ).toEqual([]);
  });
});
