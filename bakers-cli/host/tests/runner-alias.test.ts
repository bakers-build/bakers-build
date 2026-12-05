import { afterEach, describe, expect, it, vi } from 'vitest';
import { DEFAULT_COMMANDS, runHost, scanTarget } from '../src/host.js';

// `bakers runner` is the command; `bakers conductor` (its former name) stays a
// hidden alias, and `--conductor` a hidden alias of the global `--runner` flag,
// so existing scripts keep working. The older `oven` alias is gone.
describe('bakers runner, with conductor as a hidden alias', () => {
  const savedCode = process.exitCode;
  const savedCommands = process.env.BAKERS_COMMANDS;
  const savedConductor = process.env.BAKERS_CONDUCTOR;
  afterEach(() => {
    process.exitCode = savedCode;
    if (savedCommands === undefined) delete process.env.BAKERS_COMMANDS;
    else process.env.BAKERS_COMMANDS = savedCommands;
    if (savedConductor === undefined) delete process.env.BAKERS_CONDUCTOR;
    else process.env.BAKERS_CONDUCTOR = savedConductor;
    vi.restoreAllMocks();
  });

  async function run(argv: string[]): Promise<{ out: string; code: unknown }> {
    delete process.env.BAKERS_COMMANDS;
    process.exitCode = 0;
    let out = '';
    let code: unknown;
    vi.spyOn(process.stdout, 'write').mockImplementation((chunk) => {
      out += chunk;
      return true;
    });
    // Subcommand help exits through commander.
    const exit = vi.spyOn(process, 'exit').mockImplementation((c) => {
      code = c ?? 0;
      throw new Error('process.exit');
    });
    await runHost(argv);
    exit.mockRestore();
    vi.restoreAllMocks();
    // The mocked exit throws, which runHost reports as 1; the exit code wins.
    return { out, code: code ?? process.exitCode };
  }

  it('bakers --help lists runner and --runner, not conductor or oven', async () => {
    const { out } = await run(['--help']);
    expect(out).toMatch(/^\s+runner\b/m);
    expect(out).toContain('--runner <name>');
    // $BAKERS_CONDUCTOR is the kept environment variable.
    expect(out.replace(/BAKERS_CONDUCTOR/g, '')).not.toMatch(/conductor/i);
    expect(out).not.toMatch(/\boven\b/);
  });

  it.each([
    'start',
    'once',
    'check',
    'clean',
    'stop',
    'ls',
    'status',
    'tools',
  ])('bakers conductor <sub> --help equals bakers runner <sub> --help: %s', async (sub) => {
    const runner = await run(['runner', sub, '--help']);
    expect(runner.code).toBe(0);
    expect(runner.out).toContain(`bakers runner ${sub}`);
    expect(await run(['conductor', sub, '--help'])).toEqual(runner);
  });

  it('bakers oven is an unknown command', async () => {
    let err = '';
    vi.spyOn(process.stderr, 'write').mockImplementation((chunk) => {
      err += chunk;
      return true;
    });
    const oven = await run(['oven', 'status']);
    expect(oven.code).toBe(1);
    expect(err).toMatch(/unknown command 'oven'/);
  });

  it('bakers help conductor shows the runner help', async () => {
    const runner = await run(['help', 'runner']);
    expect(runner.out).toContain('bakers runner');
    expect(await run(['help', 'conductor'])).toEqual(runner);
  });

  it.each([
    [['--runner', 'shop']],
    [['--runner=shop']],
    [['--conductor', 'shop']],
    [['--conductor=shop']],
  ])('%j selects the variant through $BAKERS_CONDUCTOR', async (leading) => {
    delete process.env.BAKERS_CONDUCTOR;
    await run([...leading, 'help', 'tools']);
    expect(process.env.BAKERS_CONDUCTOR).toBe('shop');
  });

  it('both old forms together still dispatch to runner', async () => {
    const names = DEFAULT_COMMANDS.map((c) => c.name);
    expect(scanTarget(['--conductor', 'x', 'runner', 'status'], names)).toBe(
      'runner',
    );
    expect(scanTarget(['--runner', 'x', 'runner', 'status'], names)).toBe(
      'runner',
    );
    const runner = await run(['--runner', 'x', 'runner', 'status', '--help']);
    expect(
      await run(['--conductor', 'x', 'conductor', 'status', '--help']),
    ).toEqual(runner);
  });
});
