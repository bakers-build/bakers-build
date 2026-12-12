import type { Preset } from '@bakers-build/conductor/contract';
import { runtimeSbx, type SbxOptions, sbxPortListener } from './index.js';

export const scopes: Preset['scopes'] = ['machine'];
export const runtimes: Preset['runtimes'] = (acc, options) => [
  ...acc,
  runtimeSbx(options as SbxOptions | undefined),
];
export const hooks: Preset['hooks'] = (acc) => [...acc, sbxPortListener()];
