import { matchesHost } from '@bakers-build/core';
import type { MicrosandboxOptions } from './backend.js';

/** What Docker and DDEV themselves pull from; a project's own hosts go in `allowHosts`. */
export const BASE_HOSTS = [
  'registry-1.docker.io',
  'auth.docker.io',
  'production.cloudfront.docker.com',
  'production.cloudflare.docker.com',
  'github.com',
  'api.github.com',
  'raw.githubusercontent.com',
  'release-assets.githubusercontent.com',
  'ddev.com',
  'ddev.github.io',
];

/** The model API's host and the credential variables msb fills in for it. */
export interface ModelSecrets {
  host: string;
  names: string[];
}

const HOST = /^(\*\.)?[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+(:[0-9]+)?$/;
const withoutPort = (host: string) => host.replace(/:\d+$/, '');

/** `msb create` flags: egress denied except web ports of the named hosts, secrets as placeholders. */
export function netArgs(
  options: Pick<MicrosandboxOptions, 'allowHosts' | 'network' | 'secrets'>,
  model?: ModelSecrets,
): string[] {
  const secrets = [
    ...(model ? model.names.map((n) => `${n}@${model.host}`) : []),
    ...Object.entries(options.secrets ?? {}).map(
      ([name, { hosts }]) => `${name}@${hosts.map(withoutPort).join(',')}`,
    ),
  ];
  const secretHosts = [
    ...(model ? [model.host] : []),
    ...Object.values(options.secrets ?? {}).flatMap(({ hosts }) => hosts),
  ];
  const secretPatterns = secretHosts.map(withoutPort);
  const allowed = new Set([
    ...BASE_HOSTS,
    ...(options.allowHosts ?? []),
    ...(options.network?.allow ?? []),
    ...secretHosts,
  ]);
  // msb rules are comma-separated tokens, and its own domain names the host's loopback.
  for (const host of allowed)
    if (!HOST.test(host) || /\.internal(:|$)/.test(host))
      throw new Error(
        `runtime-microsandbox: ${JSON.stringify(host)} in allowHosts, network.allow or secrets is no host a VM may reach`,
      );
  const rules = [...allowed].flatMap((host) => {
    const port = /:(\d+)$/.exec(host)?.[1];
    return (port ? [port] : ['443', '80']).map(
      (p) => `allow@${withoutPort(host)}:tcp:${p}`,
    );
  });
  // With a secret msb intercepts TLS; a bypassed host keeps its own certificate, so containers
  // that do not know msb's CA still reach it. A host that covers a secret's host, or is covered by
  // one, cannot be bypassed: msb fills in no secret there.
  const bypass = secrets.length
    ? [...new Set([...allowed].map(withoutPort))].filter(
        (host) =>
          !matchesHost(host, secretPatterns) &&
          !secretPatterns.some((secret) => matchesHost(secret, [host])),
      )
    : [];
  return [
    // Egress only: `--net-default deny` would also close the published ports.
    '--net-default-egress',
    'deny',
    // Strict mode refuses TLS it does not intercept; msb still checks the SNI against the rules.
    '--net-strict=false',
    ...rules.flatMap((rule) => ['--net-rule', rule]),
    ...secrets.flatMap((secret) => ['--secret', secret]),
    ...bypass.flatMap((host) => ['--tls-bypass', host]),
  ];
}

/** Whether two {@link netArgs} say the same: msb gives the order of hosts and secrets no meaning. */
export const sameNet = (a: string[] = [], b: string[] = []) => {
  const flags = (net: string[]) =>
    net
      .join(' ')
      .split(/ (?=--)/)
      .map((flag) =>
        flag.replace(/@(.+)/, (_, hosts) => `@${hosts.split(',').sort()}`),
      )
      .sort()
      .join(' ');
  return flags(a) === flags(b);
};
