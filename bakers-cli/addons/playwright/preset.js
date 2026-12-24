// Plain JavaScript: a project may list this folder by path, unbuilt.
import { fileURLToPath } from 'node:url';

/** @param {import('@bakers-build/conductor/contract').KitCandidate[]} acc */
export const kits = (acc) => [
  ...acc,
  {
    alias: 'playwright',
    description: 'Chromium and playwright-cli',
    kit: fileURLToPath(new URL('./kits/playwright', import.meta.url)),
  },
];
