// A `codex` stand-in: records each call and keeps the marketplace and the one
// version folder an install or upgrade leaves, like the CLI (0.180.0).
import {
  appendFileSync,
  cpSync,
  existsSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { join } from 'node:path';

const { env } = process;
const args = process.argv.slice(2);
const line = args.join(' ');
const remote = join(env.STUB_ROOT, 'remote.git');
const market = join(env.CODEX_HOME, 'market.json');
const cache = join(
  env.CODEX_HOME,
  'plugins',
  'cache',
  'probe-market',
  'probe-plugin',
);

appendFileSync(
  join(env.STUB_ROOT, 'calls.log'),
  `CODEX_HOME=${env.CODEX_HOME} HOME=${env.HOME} ${line}\n`,
);
if (env.STUB_FAIL && line.includes(env.STUB_FAIL)) {
  console.error('Error: plugin probe-plugin not found');
  process.exit(1);
}

const known = existsSync(market)
  ? JSON.parse(readFileSync(market, 'utf8'))
  : undefined;
const marketplaceSource = known && { sourceType: 'git', source: known.url };
const versions = existsSync(cache) ? readdirSync(cache).sort() : [];

if (line.startsWith('plugin marketplace list'))
  console.log(
    JSON.stringify({
      marketplaces: known ? [{ name: 'probe-market', marketplaceSource }] : [],
    }),
  );
else if (line.startsWith('plugin list'))
  console.log(
    JSON.stringify({
      installed: versions.length
        ? [
            {
              pluginId: 'probe-plugin@probe-market',
              version: versions.at(-1),
              marketplaceSource,
            },
          ]
        : [],
    }),
  );
else if (line.startsWith('plugin marketplace add')) {
  writeFileSync(market, JSON.stringify({ url: args[3] }));
  console.log(`Added marketplace \`probe-market\` from ${args[3]}#vA.`);
} else {
  const version = readFileSync(join(remote, 'version'), 'utf8');
  rmSync(cache, { recursive: true, force: true });
  mkdirSync(join(cache, version), { recursive: true });
  cpSync(join(remote, 'body'), join(cache, version, 'body'));
}
