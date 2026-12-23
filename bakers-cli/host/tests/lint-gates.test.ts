import { spawnSync } from 'node:child_process';
import { cpSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterAll, beforeAll, expect, it } from 'vitest';

// Runs the committed Biome config on small files, so a rule that is switched
// off or stops matching fails here instead of silently passing `pnpm lint`.
const CLI = fileURLToPath(new URL('../../', import.meta.url));
let dir: string;

beforeAll(() => {
  dir = mkdtempSync(join(tmpdir(), 'lint-gates-'));
  for (const file of ['biome.json', 'kernel.grit'])
    cpSync(join(CLI, file), join(dir, file));
});
afterAll(() => rmSync(dir, { recursive: true, force: true }));

function lint(path: string, source: string) {
  mkdirSync(dirname(join(dir, path)), { recursive: true });
  writeFileSync(join(dir, path), source);
  const { status, stdout, stderr } = spawnSync(
    join(CLI, 'node_modules/.bin/biome'),
    ['lint', path],
    { cwd: dir, encoding: 'utf8' },
  );
  return { failed: status !== 0, output: stdout + stderr };
}

const ADDON_IMPORT =
  "import { x } from '@bakers-build/addon-herdr';\nexport const y = x;\n";
const complex = (branches: number) =>
  `export function f(a: number) {\n${Array.from({ length: branches }, (_, i) => `  if (a === ${i}) a++;\n`).join('')}  return a;\n}\n`;
const long = (lines: number) =>
  `export function f(a: number) {\n${'  a++;\n'.repeat(lines)}  return a;\n}\n`;

it.each([
  'core/src/a.ts',
  'conductor/src/deep/a.ts',
])('refuses an addon import in %s', (path) => {
  const { failed, output } = lint(path, ADDON_IMPORT);
  expect(failed).toBe(true);
  expect(output).toContain('lint/style/noRestrictedImports');
});

it.each([
  ['a string', "export const a = '@bakers-build/addon-new';\n"],
  ['template text', 'export const a = `use @bakers-build/addon-new here`;\n'],
  [
    'an import type',
    "export type A = import('@bakers-build/addon-new').Options;\n",
  ],
  ['a literal type', "export type A = 'x' | '@bakers-build/addon-new';\n"],
  [
    'a template literal type',
    'export type A = `@bakers-build/addon-new/${string}`;\n',
  ],
  [
    'a module declaration',
    "declare module '@bakers-build/addon-new' {\n  export const a: 1;\n}\n",
  ],
  ['an object key', "export const a = { '@bakers-build/addon-new': 1 };\n"],
  ['a name prefix', "export const a = ['x'].includes('addon-runtime-');\n"],
])('refuses an addon name in %s of the kernel', (_, source) => {
  const { failed, output } = lint('conductor/src/name.ts', source);
  expect(failed).toBe(true);
  expect(output).toContain('Kernel code names no addon');
});

it('allows an addon name in a kernel comment, and imports and names outside the kernel', () => {
  for (const [path, source] of [
    [
      'core/src/ok.ts',
      '// see @bakers-build/addon-herdr\nexport const a = 1;\n',
    ],
    ['core/tests/ok.test.ts', ADDON_IMPORT],
    ['ui/src/ok.ts', ADDON_IMPORT],
  ] as const) {
    const { failed, output } = lint(path, source);
    expect(failed, output).toBe(false);
  }
});

it.each([
  ['noExcessiveCognitiveComplexity', complex(91)],
  ['noExcessiveLinesPerFunction', long(551)],
])('refuses a source function over the limit of %s, but not a test', (rule, source) => {
  const bad = lint('addons/x/src/big.ts', source);
  expect(bad.failed).toBe(true);
  expect(bad.output).toContain(`lint/complexity/${rule}`);
  const test = lint('addons/x/tests/big.test.ts', source);
  expect(test.failed, test.output).toBe(false);
});

it('allows a function within both limits', () => {
  const { failed, output } = lint('addons/x/src/small.ts', complex(90));
  expect(failed, output).toBe(false);
});
