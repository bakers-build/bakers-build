import { expect, it } from 'vitest';
import { MSB_VERSION, preflight } from '../src/preflight.js';

// Modes per path: /srv 0755, /srv/msb 0700 unless a case overrides one.
const setup = (
  over: Partial<Parameters<typeof preflight>[0]> = {},
  modes: Record<string, number> = {},
) => ({
  platform: 'linux' as NodeJS.Platform,
  arch: 'x64',
  kvmAccess: () => true,
  msbVersion: () => `msb ${MSB_VERSION}`,
  msbHome: '/srv/msb',
  mode: (path: string) =>
    modes[path] ??
    ({ '/': 0o755, '/srv': 0o755, '/srv/msb': 0o700 }[path] as number),
  ...over,
});

it('passes on a clean Linux/KVM host with the pinned msb', () => {
  expect(() => preflight(setup())).not.toThrow();
});

it('refuses without read-write /dev/kvm', () => {
  expect(() => preflight(setup({ kvmAccess: () => false }))).toThrow(
    /runtime-microsandbox: .*\/dev\/kvm/,
  );
});

it('refuses a world-writable MSB_HOME ancestor (umask 002 home)', () => {
  expect(() => preflight(setup({}, { '/srv': 0o777 }))).toThrow(
    /\/srv .*permits path substitution/,
  );
});

it('refuses a group-writable MSB_HOME ancestor', () => {
  expect(() => preflight(setup({}, { '/srv': 0o775 }))).toThrow(
    /\/srv .*group- or world-writable/,
  );
});

it('refuses a group-writable MSB_HOME itself', () => {
  expect(() => preflight(setup({}, { '/srv/msb': 0o770 }))).toThrow(
    /\/srv\/msb /,
  );
});

it('refuses a missing MSB_HOME setting', () => {
  expect(() => preflight(setup({ msbHome: undefined }))).toThrow(/MSB_HOME/);
});

it('refuses an msb other than the pinned version', () => {
  expect(() => preflight(setup({ msbVersion: () => 'msb 0.9.0' }))).toThrow(
    new RegExp(`pinned ${MSB_VERSION.replaceAll('.', '\\.')}.*0\\.9\\.0`),
  );
});

it.each([
  '0.8.4',
  '0.8.70',
  '10.8.7',
])('accepts msb 0.8.7 and refuses %s by name', (found) => {
  expect(() =>
    preflight(setup({ msbVersion: () => 'msb 0.8.7' })),
  ).not.toThrow();
  expect(() => preflight(setup({ msbVersion: () => `msb ${found}` }))).toThrow(
    `msb is pinned 0.8.7; found msb ${found}`,
  );
});

it('refuses when msb is not installed', () => {
  expect(() =>
    preflight(
      setup({
        msbVersion: () => {
          throw new Error('spawn msb ENOENT');
        },
      }),
    ),
  ).toThrow(/install msb/);
});

// shortcut: macOS (Apple silicon) stays refused until the spike measured it there.
it('refuses macOS and every other non-Linux platform', () => {
  expect(() => preflight(setup({ platform: 'darwin', arch: 'arm64' }))).toThrow(
    /Linux with KVM/,
  );
  expect(() => preflight(setup({ platform: 'darwin', arch: 'x64' }))).toThrow(
    /Linux with KVM/,
  );
  expect(() => preflight(setup({ platform: 'win32' }))).toThrow(
    /Linux with KVM/,
  );
});

it('refuses Linux on arm64, whose VM image does not exist', () => {
  expect(() => preflight(setup({ arch: 'arm64' }))).toThrow(
    /requires .*x64.*linux-arm64/,
  );
});
