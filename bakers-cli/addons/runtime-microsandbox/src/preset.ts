import type { Preset } from '@bakers-build/conductor/contract';
import { type MicrosandboxOptions, runtimeMicrosandbox } from './index.js';

export const scopes: Preset['scopes'] = ['machine'];
export const runtimes: Preset['runtimes'] = (acc, options) => [
  ...acc,
  runtimeMicrosandbox(options as MicrosandboxOptions | undefined),
];
