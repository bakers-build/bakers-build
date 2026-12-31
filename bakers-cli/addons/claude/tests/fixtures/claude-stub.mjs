// A `claude` stand-in: records each call and keeps marketplaces, entries and
// version folders like the CLI (2.1.355), with the plugin of the local remote.
import {
  appendFileSync,
  cpSync,
  existsSync,
  mkdirSync,
  readFileSync,
  writeFileSync,
} from 'node:fs';
import { join } from 'node:path';

const { env } = process;
const args = process.argv.slice(2);
const line = args.join(' ');
const remote = join(env.STUB_ROOT, 'remote.git');
const root = join(
  env.CLAUDE_CONFIG_DIR || join(env.HOME, '.claude'),
  'plugins',
);
const snapshot = join(root, 'market');

const fail = (message) => {
  console.error(message);
  process.exit(1);
};
const answer = (value) => console.log(JSON.stringify(value));
const read = (name, none) =>
  existsSync(join(root, name))
    ? JSON.parse(readFileSync(join(root, name), 'utf8'))
    : none;
const write = (name, value) => {
  mkdirSync(root, { recursive: true });
  writeFileSync(join(root, name), JSON.stringify(value));
};
const fetchMarket = () => {
  if (!existsSync(remote)) fail('clone failed');
  mkdirSync(snapshot, { recursive: true });
  for (const name of ['version', 'body'])
    cpSync(join(remote, name), join(snapshot, name));
};

appendFileSync(
  join(env.STUB_ROOT, 'calls.log'),
  `CLAUDE_CONFIG_DIR=${env.CLAUDE_CONFIG_DIR ?? ''} HOME=${env.HOME} ${line}\n`,
);
if (env.STUB_FAIL && line.includes(env.STUB_FAIL))
  fail('Plugin "probe-plugin" not found in marketplace');

const markets = read('markets.json', []);
const state = read('installed_plugins.json', { version: 2, plugins: {} });
const id = args[2];
const scope = args.includes('-s') ? args[args.indexOf('-s') + 1] : 'user';
const own = (entry) =>
  entry.scope === scope &&
  (scope === 'user' || entry.projectPath === process.cwd());
const place = () => {
  const version = readFileSync(join(snapshot, 'version'), 'utf8');
  const installPath = join(root, 'cache', id, version);
  cpSync(snapshot, installPath, { recursive: true });
  return { version, installPath };
};

if (line.startsWith('plugin marketplace list')) answer(markets);
else if (line.startsWith('plugin list'))
  answer(
    Object.entries(state.plugins).flatMap(([plugin, entries]) =>
      entries.map((entry) => ({ id: plugin, enabled: true, ...entry })),
    ),
  );
else if (line.startsWith('plugin marketplace add')) {
  const [url, ref] = args[3].split('#');
  fetchMarket();
  write('markets.json', [
    ...markets,
    { name: 'probe-market', source: 'git', url, ref },
  ]);
  answer({ outcome: 'ok', marketplace: 'probe-market' });
} else if (line.startsWith('plugin marketplace update')) {
  fetchMarket();
  answer({ outcome: 'ok' });
} else if (line.startsWith('plugin install')) {
  state.plugins[id] ??= [];
  state.plugins[id].push({
    scope,
    ...(scope === 'user' ? {} : { projectPath: process.cwd() }),
    ...place(),
  });
  write('installed_plugins.json', state);
  answer({ outcome: 'ok' });
} else if (line.startsWith('plugin uninstall')) {
  state.plugins[id] = state.plugins[id].filter((entry) => !own(entry));
  write('installed_plugins.json', state);
  answer({ outcome: 'ok' });
} else if (line.startsWith('plugin update')) {
  const entry = state.plugins[id].find(own);
  const offered = readFileSync(join(snapshot, 'version'), 'utf8');
  const current = entry.version === offered;
  if (!current) Object.assign(entry, place());
  write('installed_plugins.json', state);
  answer({ outcome: 'ok', updateOutcome: current ? 'up_to_date' : 'updated' });
} else fail(`unexpected: ${line}`);
