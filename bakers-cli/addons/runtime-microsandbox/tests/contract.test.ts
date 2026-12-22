import { join } from 'node:path';
import { type VmHost, vmContract } from '../../runtime-vm/tests/contract.js';
import { microsandboxRuntime } from '../src/backend.js';

vmContract('microsandbox', () => {
  const vms = new Map<string, boolean>();
  let port = 41000;
  const host: VmHost = {
    vms,
    processes: [],
    cli: 'msb',
    failRemove: false,
    replaces: true,
    unsupported: [],
    runtime: (options, deps) =>
      microsandboxRuntime(options, {
        ...deps,
        msbHome: join(deps.cachePath, '../msb'),
        version: '1',
        dockerImageDir: '/docker',
        imageDir: '/image',
        imageHash: 'h',
        uid: 1000,
        gid: 1000,
        hostPath: '/usr/bin',
        home: '/home/operator',
        configDir: '/project/.bakers',
        freePort: async () => port++,
        portIsFree: async () => true,
      }),
    async exec(file, args) {
      if (file !== 'msb') return { stdout: '' };
      const [verb, name = ''] = args;
      if (verb === 'ls')
        return {
          stdout: JSON.stringify(
            [...vms].map(([n, up]) => ({
              name: n,
              status: up ? 'Running' : 'Stopped',
            })),
          ),
        };
      if (verb === 'image' || verb === 'snapshot') return { stdout: '[]' };
      if (verb === 'create') vms.set(args[args.indexOf('-n') + 1] ?? '', true);
      if (verb === 'start') vms.set(name, true);
      if (verb === 'stop') vms.set(name, false);
      if (verb === 'rm') {
        if (host.failRemove) throw new Error('disk busy');
        vms.delete(args.at(-1) ?? '');
      }
      return { stdout: '' };
    },
  };
  return host;
});
