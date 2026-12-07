import type { Preset } from '@bakers-build/conductor/contract';
import { runtimeSbx, type SbxOptions } from './index.js';

export const scopes: Preset['scopes'] = ['machine'];
export const runtimes: Preset['runtimes'] = (acc, options) => [
  ...acc,
  runtimeSbx(options as SbxOptions | undefined),
];
