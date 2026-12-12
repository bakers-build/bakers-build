import type { Preset } from '@bakers-build/conductor/contract';
import codexAgent, { type CodexAgentOptions } from './index.js';
import {
  type CodexFamily,
  latestFamilyModels,
  readCodexModels,
} from './models.js';

const FAMILIES: { alias: CodexFamily; description: string }[] = [
  {
    alias: 'astra',
    description:
      'Strong reasoning for complex design, difficult debugging and demanding implementation.',
  },
  {
    alias: 'sol',
    description:
      'Reliable implementation and routine maintenance from a clear plan.',
  },
  {
    alias: 'terra',
    description:
      'Balanced reasoning and implementation for everyday coding work.',
  },
  {
    alias: 'luna',
    description:
      'Fast, economical implementation of small, well-specified changes.',
  },
];

/** Family aliases take the newest slug the installed Codex CLI lists; no version is pinned here. */
export function codexAgents(
  read: () => Promise<string>,
): Preset<Partial<CodexAgentOptions> | undefined>['agents'] {
  return async (acc, opts) => {
    const model = opts?.model;
    const candidates = [
      ...acc,
      {
        alias: 'codex',
        description:
          'Implementation and debugging with the locally configured Codex model.',
        ...(model !== undefined ? { model } : {}),
        agent: codexAgent(opts),
      },
    ];
    if (model !== undefined) return candidates;
    let latest: Partial<Record<CodexFamily, string>> = {};
    let unreadable: string | undefined;
    try {
      latest = latestFamilyModels(await read());
    } catch (error) {
      unreadable = error instanceof Error ? error.message : String(error);
    }
    return [
      ...candidates,
      ...FAMILIES.map(({ alias, description }) => {
        const slug = latest[alias];
        const note =
          unreadable !== undefined
            ? ` (Codex model list unreadable: ${unreadable}; runs the Codex default model)`
            : slug === undefined
              ? ` (no current ${alias} model in the Codex model list)`
              : '';
        return {
          alias,
          description: description + note,
          ...(slug !== undefined ? { model: slug } : {}),
          agent: codexAgent(
            slug !== undefined ? { ...opts, model: slug } : opts,
          ),
        };
      }),
    ];
  };
}

export const agents = codexAgents(readCodexModels);

// Agents are per machine: list this addon in ~/.bakers/machine.config.js addons[].
export const scopes: Preset['scopes'] = ['machine'];
