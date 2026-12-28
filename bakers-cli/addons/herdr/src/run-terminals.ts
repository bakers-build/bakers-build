import type { SpawnRunInputBase } from '@bakers-build/conductor/contract';
import type { PaneSpec } from './config.js';

/** The terminal one run's agent is launched in. */
export interface RunTerminal {
  paneId: string;
  /** Extra panes to split off, their commands rendered from `vars`. */
  panes: PaneSpec[];
  vars: Record<string, string>;
  /** For logging. */
  sessionRef: string;
  /** Best-effort: closes only what `open` made. */
  close(): Promise<void>;
}

/** Where runs of one kind get their terminal and how it is found again. */
export interface RunTerminals {
  open(input: SpawnRunInputBase): Promise<RunTerminal>;
  /** End one run's terminal; none left is a quiet no-op. Threads: throws when it failed. `key` is what `cleanupRun` gets. */
  cleanup(key: string, runId: number): Promise<void>;
}
