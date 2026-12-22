import { expect, it } from 'vitest';
import { BASE_HOSTS, netArgs } from '../src/network.js';

const values = (args: string[], flag: string) =>
  args.flatMap((arg, i) => (args[i - 1] === flag ? [arg] : []));

it('denies egress by default and opens web ports per host only', () => {
  const args = netArgs(
    {
      allowHosts: ['ftp.drupal.org', '*.example.com', 'db.example.net:5432'],
      network: { allow: ['ftp.drupal.org', 'getcomposer.org'] },
    },
    { host: 'api.anthropic.com', names: ['ANTHROPIC_API_KEY'] },
  );
  expect(values(args, '--net-default-egress')).toEqual(['deny']);
  // Denying ingress too would close the published preview ports.
  expect(args).not.toContain('--net-default');
  expect(args).not.toContain('--net');
  const rules = values(args, '--net-rule');
  expect(rules).toEqual([...new Set(rules)]);
  for (const host of [
    ...BASE_HOSTS,
    'ftp.drupal.org',
    '*.example.com',
    'getcomposer.org',
    'api.anthropic.com',
  ]) {
    expect(rules).toContain(`allow@${host}:tcp:443`);
    expect(rules).toContain(`allow@${host}:tcp:80`);
  }
  expect(rules.filter((r) => r.includes('db.example.net'))).toEqual([
    'allow@db.example.net:tcp:5432',
  ]);
  expect(rules.join()).not.toMatch(/public|private|host\b(?!s)|:22/);
});

it('intercepts TLS only for secret hosts, so other containers need no msb CA', () => {
  const args = netArgs(
    {
      allowHosts: ['*.example.com', 'packagist.org', 'db.example.net:5432'],
      secrets: {
        TOKEN: { value: 'real-value', hosts: ['git.example.com', 'b.test.io'] },
      },
    },
    { host: 'api.anthropic.com', names: ['CLAUDE_CODE_OAUTH_TOKEN'] },
  );
  expect(values(args, '--secret')).toEqual([
    'CLAUDE_CODE_OAUTH_TOKEN@api.anthropic.com',
    'TOKEN@git.example.com,b.test.io',
  ]);
  expect(args.join(' ')).not.toContain('real-value');
  const bypass = values(args, '--tls-bypass');
  expect(bypass).toEqual(
    expect.arrayContaining(['packagist.org', ...BASE_HOSTS]),
  );
  // A bypass that covers a secret's host would send the placeholder out unchanged.
  for (const host of [
    '*.example.com',
    'git.example.com',
    'b.test.io',
    'api.anthropic.com',
  ])
    expect(bypass).not.toContain(host);
  const rules = values(args, '--net-rule');
  expect(rules).toContain('allow@git.example.com:tcp:443');
});

it.each([
  { secretHost: '*.github.com', allowHosts: [], host: 'api.github.com' },
  {
    secretHost: '*.example.com',
    allowHosts: ['git.example.com', '*.eu.example.com'],
    host: 'git.example.com',
  },
])('intercepts $host for a secret of $secretHost', ({
  secretHost,
  allowHosts,
  host,
}) => {
  const args = netArgs({
    allowHosts,
    secrets: { GH: { value: 'real-value', hosts: [secretHost] } },
  });
  const bypass = values(args, '--tls-bypass');
  expect(values(args, '--net-rule')).toContain(`allow@${host}:tcp:443`);
  // msb fills in no secret on a bypassed host.
  expect(bypass).not.toContain(host);
  expect(bypass).not.toContain('*.eu.example.com');
  expect(bypass).toContain('ddev.com');
});

it('bypasses nothing without a secret: nothing is intercepted then', () => {
  const args = netArgs({ allowHosts: ['packagist.org'] });
  expect(values(args, '--tls-bypass')).toEqual([]);
  expect(values(args, '--secret')).toEqual([]);
});

it.each([
  'host.microsandbox.internal',
  '*.microsandbox.internal',
  'public',
  'a.example.com,allow@private',
  'x@y.example',
])('refuses %s, which would open the host or a whole group', (host) => {
  expect(() => netArgs({ network: { allow: [host] } })).toThrow(
    /runtime-microsandbox: .*network\.allow/,
  );
});
