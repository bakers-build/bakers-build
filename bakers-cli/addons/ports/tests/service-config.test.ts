import { describe, expect, it } from 'vitest';
import {
  DEFAULT_STORYBOOK,
  duplicateServiceKey,
  serviceRules,
} from '../src/service-config.js';

describe('duplicateServiceKey', () => {
  it('accepts distinct keys and an absent with', () => {
    expect(
      duplicateServiceKey({
        services: [
          { key: 'docs', match: 'vitepress' },
          { key: 'api', match: 'express' },
        ],
      }),
    ).toBeUndefined();
    expect(duplicateServiceKey(undefined)).toBeUndefined();
  });

  it('names the second entry of a duplicate key', () => {
    expect(
      duplicateServiceKey({
        services: [
          { key: 'docs', match: 'vitepress' },
          { key: 'docs', match: 'other' },
        ],
      }),
    ).toBe("services[1].key duplicates 'docs'");
  });
});

describe('serviceRules', () => {
  it('appends storybook only when undefined', () => {
    expect(serviceRules(undefined).entries).toEqual([DEFAULT_STORYBOOK]);
    expect(
      serviceRules({ services: [{ key: 'docs', match: 'vitepress' }] }).entries,
    ).toEqual([{ key: 'docs', match: 'vitepress' }, DEFAULT_STORYBOOK]);
    expect(
      serviceRules({ services: [{ key: 'storybook', match: 'sb' }] }).entries,
    ).toEqual([{ key: 'storybook', match: 'sb' }]);
  });

  it('allNode defaults to false', () => {
    expect(serviceRules(undefined).allNode).toBe(false);
    expect(serviceRules({ all_node: true }).allNode).toBe(true);
  });
});
