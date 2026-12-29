import {
  FakeBbRemote,
  FakeExecutor,
  FakeWorkspace,
  fakeExecutor,
} from '@bakers-build/addon-fake';
import type {
  BbAgent,
  ConductorRegistration,
  ResolvedAgent,
} from '@bakers-build/conductor/contract';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { Conductor } from '../../src/core/conductor.js';

const os = vi.hoisted(() => ({ userInfo: vi.fn() }));
vi.mock('node:os', async (original) => ({
  ...(await original<typeof import('node:os')>()),
  userInfo: os.userInfo,
}));

/**
 * The conductor reports its own process identity — but only when it *is* the
 * process.
 *
 * `last_pid` and `conductor_name` exist so a cockpit can stop a conductor it
 * did not start. The name is the config variant, the same from every command,
 * so it is always sent; the pid is not. They are reported on the registration payload the conductor
 * already sends, which is sound only because the serve loop is the process
 * that owns the pid. `poll` and `reap` build a Conductor and call start() +
 * tick() too, then exit within seconds; if they reported a pid unconditionally
 * every `bakers runner once` would overwrite a running conductor's pid with
 * its own short-lived one, and the next stop would signal a dead — or worse,
 * recycled — process.
 *
 * The guard is therefore structural rather than disciplinary: reporting is off
 * until a caller claims the process, and only cmdStartForeground claims it.
 */
describe('conductor process identity', () => {
  it('reports no pid by default, so poll and reap cannot clobber it', async () => {
    const remote = new RecordingRemote();
    const conductor = makeConductor(remote);

    await conductor.start();

    expect(remote.lastRegistration?.last_pid).toBeUndefined();
  });

  it('always reports its variant, so a first poll is matched to the right conductor', async () => {
    const remote = new RecordingRemote();
    const conductor = makeConductor(remote, {
      config_path: `${CHECKOUT}/project.shop.config.js`,
    });

    await conductor.start();

    expect(remote.lastRegistration?.conductor_name).toBe('shop');
  });

  it('reports both once the serve loop claims the process', async () => {
    const remote = new RecordingRemote();
    const conductor = makeConductor(remote);

    conductor.claimServeProcess();
    await conductor.start();

    expect(remote.lastRegistration?.last_pid).toBe(process.pid);
    expect(remote.lastRegistration?.conductor_name).toBe('conductor');
  });

  it('reports its executor at start and on every heartbeat, also without the serve loop', async () => {
    const remote = new RecordingRemote();
    const conductor = makeConductor(remote, {
      executor: { ...fakeExecutor(), id: 'acme-term' },
    });

    await conductor.start();
    expect(remote.lastRegistration?.executor).toBe('acme-term');

    await conductor.tick();
    expect(remote.heartbeats.at(-1)?.executor).toBe('acme-term');
  });

  it('derives the conductor name from the config file it was loaded from', async () => {
    const remote = new RecordingRemote();
    const conductor = makeConductor(remote, {
      config_path: `${CHECKOUT}/project.shop.config.js`,
    });

    conductor.claimServeProcess();
    await conductor.start();

    expect(remote.lastRegistration?.conductor_name).toBe('shop');
  });

  it('keeps reporting both on every heartbeat, not only the first registration', async () => {
    const remote = new RecordingRemote();
    const conductor = makeConductor(remote);

    conductor.claimServeProcess();
    await conductor.start();
    await conductor.tick();

    expect(remote.heartbeats.length).toBeGreaterThan(0);
    const last = remote.heartbeats.at(-1);
    expect(last?.last_pid).toBe(process.pid);
    expect(last?.conductor_name).toBe('conductor');
  });

  it('gives two configs in one workspace two distinct names', async () => {
    const defaultRemote = new RecordingRemote();
    const shopRemote = new RecordingRemote();

    const a = makeConductor(defaultRemote);
    const b = makeConductor(shopRemote, {
      config_path: `${CHECKOUT}/project.shop.config.js`,
      conductor_id: 'mid-shop',
    });
    a.claimServeProcess();
    b.claimServeProcess();
    await a.start();
    await b.start();

    expect(defaultRemote.lastRegistration?.workspace).toBe(
      shopRemote.lastRegistration?.workspace,
    );
    expect(defaultRemote.lastRegistration?.conductor_name).toBe('conductor');
    expect(shopRemote.lastRegistration?.conductor_name).toBe('shop');
  });
});

describe('the local user the runner works as', () => {
  afterEach(() => os.userInfo.mockReset());

  it('is reported at start and on every heartbeat', async () => {
    os.userInfo.mockReturnValue({ username: 'coder' });
    const remote = new RecordingRemote();
    const conductor = makeConductor(remote);

    await conductor.start();
    expect(remote.lastRegistration?.ssh_user).toBe('coder');

    await conductor.tick();
    expect(remote.heartbeats.at(-1)?.ssh_user).toBe('coder');
  });

  it('is left out when the system does not know it, and the start succeeds', async () => {
    os.userInfo.mockImplementation(() => {
      throw new Error('uv_os_get_passwd returned ENOENT');
    });
    const remote = new RecordingRemote();

    await makeConductor(remote).start();

    expect(remote.lastRegistration).toBeDefined();
    expect(remote.lastRegistration).not.toHaveProperty('ssh_user');
  });
});

const CHECKOUT = '/tmp/bakers-conductor-identity-checkout';

/** A remote that keeps what the conductor actually sent. */
class RecordingRemote extends FakeBbRemote {
  lastRegistration?: ConductorRegistration;
  heartbeats: ConductorRegistration[] = [];

  override async registerConductor(
    reg: ConductorRegistration,
  ): Promise<string> {
    this.lastRegistration = reg;
    return super.registerConductor(reg);
  }

  override async heartbeat(
    reg: ConductorRegistration,
    load: number,
    lease?: number,
  ): Promise<string> {
    this.heartbeats.push(reg);
    this.lastRegistration = reg;
    return super.heartbeat(reg, load, lease);
  }
}

function makeConductor(
  remote: FakeBbRemote,
  overrides: Record<string, unknown> = {},
): Conductor {
  return new Conductor({
    config: {
      site: { base_url: 'http://web', jsonapi_prefix: '/jsonapi' },
      label: 'identity test',
      project: 'bakers',
      states: ['working'],
      max_parallel: 1,
      poll_interval_ms: 5000,
      lease_seconds: 300,
      conductor_id: 'mid-default',
      config_path: `${CHECKOUT}/project.config.js`,
      executor: fakeExecutor(),
      ...overrides,
    } as any,
    remote,
    executor: new FakeExecutor({ outcome: 'exited' }),
    workspace: new FakeWorkspace(),
    agents: resolvedAgents(),
    logger: silentLogger(),
    checkoutRoot: CHECKOUT,
  });
}

/** The 1-element ResolvedAgent[] the Conductor takes. */
function resolvedAgents(): ResolvedAgent[] {
  const agent: BbAgent = {
    id: 'claude',
    launchCommand: () => 'claude',
    getRunLog: async () => '',
    parseFootprint: () => ({}) as never,
  };
  return [{ id: agent.id, agent }];
}

function silentLogger() {
  const noop = () => {};
  return {
    debug: noop,
    info: noop,
    warn: noop,
    error: noop,
    child: () => silentLogger(),
  } as any;
}
