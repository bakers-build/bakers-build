import type { Preset } from '@bakers-build/conductor/contract';
import {
  type MicrosandboxOptions,
  msbPortListener,
  runtimeMicrosandbox,
} from './index.js';

export const scopes: Preset['scopes'] = ['machine'];
export const runtimes: Preset['runtimes'] = (acc, options) => [
  ...acc,
  runtimeMicrosandbox(options as MicrosandboxOptions | undefined),
];
export const hooks: Preset['hooks'] = (acc, options) => [
  ...acc,
  msbPortListener(options as MicrosandboxOptions | undefined),
];
