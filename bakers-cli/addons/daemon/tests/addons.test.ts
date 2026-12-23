import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, it, vi } from 'vitest';
import { startAddons } from '../src/addons.js';

it("starts every machine addon's background work; a failing one stops nothing", async () => {
  const home = mkdtempSync(join(tmpdir(), 'daemon-addons-'));
  const addon = (name: string, body: string) => {
    writeFileSync(
      join(home, `${name}.mjs`),
      `export const hooks = (acc, options) => [...acc, { ${body} }];`,
    );
    return `./${name}.mjs`;
  };
  const uses = [
    addon('throws', "daemon_started() { throw new Error('sync boom'); }"),
    addon(
      'rejects',
      "async daemon_started() { throw new Error('late boom'); }",
    ),
    addon('endless', 'daemon_started: () => new Promise(() => {})'),
    addon('other', 'runner_started() {}'),
    addon('works', 'daemon_started: (ctx) => ctx.log(`works ${options.a}`)'),
  ];
  const config = join(home, 'machine.config.js');
  writeFileSync(
    config,
    `export default { addons: ${JSON.stringify(uses.map((use) => ({ use, with: { a: 1 } })))} };`,
  );
  const lines: string[] = [];
  await startAddons([], (line) => lines.push(line), config);
  await vi.waitFor(() => expect(lines).toHaveLength(3));
  expect(lines).toContain('works 1');
  expect(lines.join('\n')).toMatch(/throws\.mjs failed: sync boom/);
  expect(lines.join('\n')).toMatch(/rejects\.mjs failed: late boom/);
});
