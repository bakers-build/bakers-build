import { readFile } from 'node:fs/promises';
import { join } from 'node:path';
import { describe, expect, it, vi } from 'vitest';
import { codexAgents } from '../src/preset.js';

const fixture = () =>
  readFile(
    join(import.meta.dirname, 'fixtures/debug-models-0.177.3.json'),
    'utf8',
  );

describe('codex catalog', () => {
  it('resolves each family to its newest slug', async () => {
    const candidates = await codexAgents(fixture)([], undefined);
    expect(candidates.map((c) => ({ alias: c.alias, model: c.model }))).toEqual(
      [
        { alias: 'codex', model: undefined },
        { alias: 'astra', model: 'gpt-6.3-astra' },
        { alias: 'sol', model: 'gpt-6.2-sol' },
        { alias: 'terra', model: 'gpt-6.1-terra' },
        { alias: 'luna', model: 'gpt-6-luna' },
      ],
    );
    for (const candidate of candidates) {
      expect(candidate.description).toBeTruthy();
      const agent = await candidate.agent.createAgent({} as never);
      expect(agent.id).toBe('codex');
      if (candidate.model) {
        expect(agent.launchCommand('')).toContain(
          `--model '${candidate.model}'`,
        );
      } else {
        expect(agent.launchCommand('')).not.toContain('--model');
      }
    }
  });
  it('lists families without a model when the list is unreadable', async () => {
    const candidates = await codexAgents(() =>
      Promise.reject(new Error('spawn codex ENOENT')),
    )([], undefined);
    const families = candidates.slice(1);
    expect(families.map((c) => c.alias)).toEqual([
      'astra',
      'sol',
      'terra',
      'luna',
    ]);
    for (const candidate of families) {
      expect(candidate.model).toBeUndefined();
      const agent = await candidate.agent.createAgent({} as never);
      expect(agent.launchCommand('')).not.toContain('--model');
      expect(candidate.description).toContain(
        'Codex model list unreadable: spawn codex ENOENT; runs the Codex default model',
      );
    }
  });
  it('notes a family missing from the list', async () => {
    const json = (await fixture()).replace('"gpt-6-luna"', '"gpt-6-other"');
    const candidates = await codexAgents(async () => json)([], undefined);
    const luna = candidates.find((c) => c.alias === 'luna');
    expect(luna?.model).toBeUndefined();
    expect(luna?.description).toContain(
      'no current luna model in the Codex model list',
    );
  });
  it('keeps custom model options in the catalog', async () => {
    const read = vi.fn(fixture);
    expect(
      await codexAgents(read)([], { model: 'custom-model' }),
    ).toMatchObject([{ alias: 'codex', model: 'custom-model' }]);
    expect(read).not.toHaveBeenCalled();
  });
});
