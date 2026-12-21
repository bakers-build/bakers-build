import { type Env, syncOnce } from './sync.js';

const KEYS = ['VISIBILITY_FILE', 'VPN_API_URL', 'VPN_API_KEY'] as const;
const missing = KEYS.filter((key) => !process.env[key]);
if (missing.length > 0) {
  console.error(
    `tailnet-sync: missing environment variable(s): ${missing.join(', ')}`,
  );
  process.exit(1);
}
const value = (key: (typeof KEYS)[number]): string => process.env[key] ?? '';
const env: Env = {
  VISIBILITY_FILE: value('VISIBILITY_FILE'),
  VPN_API_URL: value('VPN_API_URL').replace(/\/+$/, ''),
  VPN_API_KEY: value('VPN_API_KEY'),
};
const log = (line: string) => console.log(line);
const cycle = () =>
  syncOnce(env, fetch, log).catch((error: unknown) =>
    log(`sync failed: ${String(error)}`),
  );

await cycle();
setInterval(cycle, 30_000);
