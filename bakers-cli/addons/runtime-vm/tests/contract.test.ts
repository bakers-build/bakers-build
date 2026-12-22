import { type VmBackend, vmRuntime } from '@bakers-build/addon-runtime-vm';
import { type VmHost, vmContract } from './contract.js';

/** A backend in memory: `full` has every optional part, the other none. */
const memoryHost = (id: string, full: boolean) => (): VmHost => {
  const vms = new Map<string, boolean>();
  const line = (name: string, words: string) => `mem exec ${words} ${name}`;
  const host: VmHost = {
    vms,
    processes: [],
    cli: 'mem',
    failRemove: false,
    unsupported: full ? [] : ['secrets', 'network', 'allowHosts', 'warm'],
    exec: async () => ({ stdout: '' }),
    runtime(options, deps) {
      const backend: VmBackend = {
        id,
        label: `runtime-${id}`,
        cli: 'mem',
        nodeHelp: 'put Node into the image',
        list: async () =>
          [...vms].map(([name, running]) => ({ name, running })),
        exists: async (name) => vms.has(name),
        async create({ name }) {
          vms.set(name, true);
        },
        async stop(name) {
          vms.set(name, false);
        },
        async remove(name) {
          if (host.failRemove) throw new Error('busy');
          vms.delete(name);
        },
        async exec(name) {
          if (!vms.has(name)) throw new Error(`no ${name}`);
          vms.set(name, true);
          return { stdout: '' };
        },
        agentLine: (name, { command }, env) =>
          `${line(name, Object.keys(env).join(' '))} sh -c '${command}'`,
        toolLine: (name, cwd, envNames, command) =>
          `${line(name, `-w ${cwd} ${envNames.join(' ')}`)} sh -c '${command}' sh "$@"`,
        scriptLine: (name, script) => `${line(name, '')} sh -c '${script}'`,
        removeCommand: (name) => `mem rm ${name}`,
        removeHelp: (name) => `Run mem rm ${name}`,
        prepareLaunch: async (_name, _launch, env) => env,
        ...(full
          ? {
              ready: async () => {},
              allow: async () => {},
              record: () => ({ size: 1 }),
              mismatch: () => undefined,
              cleanupRun: async () => {},
              blocked: { source: 'mem log', counts: async () => new Map() },
              warm: {
                variant: [],
                supports: () => true,
                templateOf: (name: string) => name,
                listed: async () => false,
                build: async () => 'saved' as const,
              },
            }
          : { unsupported: ['secrets', 'network', 'allowHosts'] as const }),
      } as VmBackend;
      return vmRuntime(backend, options, deps);
    },
  };
  return host;
};

vmContract('full', memoryHost('full', true));
vmContract('bare', memoryHost('bare', false));
