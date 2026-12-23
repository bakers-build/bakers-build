import { type VmHost, vmContract } from '../../runtime-vm/tests/contract.js';
import { sbxRuntime } from '../src/backend.js';

vmContract('sbx', () => {
  const vms = new Map<string, boolean>();
  const host: VmHost = {
    vms,
    processes: [],
    cli: 'sbx',
    failRemove: false,
    unsupported: [],
    runtime: sbxRuntime,
    async exec(_file, args) {
      const [verb, name = ''] = args;
      if (verb === 'ls')
        return {
          stdout: args.includes('--json')
            ? JSON.stringify(
                [...vms].map(([n, up]) => ({
                  name: n,
                  status: up ? 'running' : 'stopped',
                  mounts: [],
                })),
              )
            : [...vms.keys()].join('\n'),
        };
      if (verb === 'create')
        vms.set(args[args.indexOf('--name') + 1] ?? '', true);
      if (verb === 'stop') vms.set(name, false);
      if (verb === 'exec') vms.set(name, true);
      if (verb === 'rm') {
        if (host.failRemove) throw new Error('500 Internal Server Error');
        vms.delete(args.at(-1) ?? '');
      }
      return { stdout: verb === 'policy' ? '{}' : '' };
    },
  };
  return host;
});
