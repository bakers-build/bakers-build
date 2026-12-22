import { setTimeout as sleep } from 'node:timers/promises';
import { syncLoop } from './sync.js';

const value = (key: string): string => {
  const set = process.env[key];
  if (!set) {
    console.error(`tailnet-sync: missing environment variable ${key}`);
    process.exit(1);
  }
  return set;
};

await syncLoop(
  {
    VISIBILITY_FILE: value('VISIBILITY_FILE'),
    VPN_API_URL: value('VPN_API_URL').replace(/\/+$/, ''),
    VPN_API_KEY: value('VPN_API_KEY'),
    VPN_DOMAIN: value('VPN_DOMAIN'),
  },
  fetch,
  (line) => console.log(line),
  () => sleep(30_000),
);
