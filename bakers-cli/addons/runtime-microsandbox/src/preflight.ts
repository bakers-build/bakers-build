import { dirname } from 'node:path';

/** The one msb release this runtime is written against; msb is beta and its CLI moves. */
export const MSB_VERSION = '0.8.7';

export interface PreflightDeps {
  platform: NodeJS.Platform;
  arch: string;
  /** True when `/dev/kvm` is readable and writable for this user. */
  kvmAccess(): boolean;
  /** `msb --version` output; throws when msb is missing. */
  msbVersion(): string;
  msbHome: string | undefined;
  /** Permission bits of a path (`stat().mode`). */
  mode(path: string): number;
}

/** Refuses to start, with a named reason, on a host where every run would fail. */
export function preflight(deps: PreflightDeps): void {
  const fail = (why: string): never => {
    throw new Error(`runtime-microsandbox: ${why}`);
  };
  // shortcut: Linux only; add darwin-arm64 (no /dev/kvm, HVF) once a Mac run is measured.
  // The VM image is built from amd64 packages.
  if (deps.platform !== 'linux' || deps.arch !== 'x64')
    fail(
      `requires Linux with KVM on x64 (this host is ${deps.platform}-${deps.arch})`,
    );
  if (!deps.kvmAccess())
    fail('/dev/kvm is not readable and writable; add this user to group kvm');
  if (!deps.msbHome)
    fail(
      'set MSB_HOME (or the msbHome option) to a directory created by root, e.g. `sudo install -d -o $USER -m 700 /srv/msb`',
    );
  for (let path = deps.msbHome as string; ; path = dirname(path)) {
    if (deps.mode(path) & 0o022)
      fail(
        `${path} is group- or world-writable; msb refuses an MSB_HOME whose path permits path substitution`,
      );
    if (dirname(path) === path) break;
  }
  let version = '';
  try {
    version = deps.msbVersion().trim();
  } catch (err) {
    fail(`install msb ${MSB_VERSION} on the runner host (${String(err)})`);
  }
  if (!new RegExp(`\\b${MSB_VERSION.replaceAll('.', '\\.')}\\b`).test(version))
    fail(`msb is pinned ${MSB_VERSION}; found ${version}`);
}
