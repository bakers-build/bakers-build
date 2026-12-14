import { execFileSync } from 'node:child_process';
import {
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs';
import { tmpdir, userInfo } from 'node:os';
import { join } from 'node:path';
import { afterEach, beforeEach, expect, it } from 'vitest';
import {
  DDEV_PROXY_SCRIPT,
  DDEV_ROUTER_BIND_SCRIPT,
  DDEV_WEB_BIND_SCRIPT,
  ddevProxyArgs,
} from '../src/ddev-proxy.js';

let home: string;
let pem: string;
beforeEach(() => {
  home = mkdtempSync(join(tmpdir(), 'bb-ddev-proxy-'));
  pem = join(home, 'proxy-ca.crt');
  writeFileSync(pem, '-----BEGIN CERTIFICATE-----\nPROXYCA\n');
});
afterEach(() => rmSync(home, { recursive: true, force: true }));

/** The script as `sbx exec` runs it in a sandbox: the sandbox's proxy and trust in the env. */
const run = (env: Record<string, string> = {}) =>
  execFileSync(
    'sh',
    ['-c', DDEV_PROXY_SCRIPT, 'sh', ...ddevProxyArgs(['TOKEN'])],
    {
      env: {
        PATH: process.env.PATH as string,
        HOME: home,
        HTTPS_PROXY: 'http://gateway.docker.internal:3128',
        SSL_CERT_FILE: pem,
        ...env,
      },
      encoding: 'utf8',
      stdio: 'pipe',
    },
  );
const config = () =>
  readFileSync(join(home, '.ddev/global_config.yaml'), 'utf8');
const ca = `/home/${userInfo().username}/.bakers-sbx/ca-bundle.pem`;

it('gives the DDEV web container the placeholders, the sbx proxy and its CA', () => {
  run();
  expect(
    readFileSync(
      join(home, '.ddev/homeadditions/.bakers-sbx/ca-bundle.pem'),
      'utf8',
    ),
  ).toContain('PROXYCA');
  const yaml = config();
  for (const entry of [
    'TOKEN=bakers-sbx-TOKEN',
    'HTTP_PROXY=http://gateway.docker.internal:3128',
    'HTTPS_PROXY=http://gateway.docker.internal:3128',
    'https_proxy=http://gateway.docker.internal:3128',
    'NO_PROXY=localhost,127.0.0.1,::1,db,web,ddev-router,.ddev.site,host.docker.internal,solr,elasticsearch,opensearch,chrome,selenium-chrome,selenium-firefox,mailpit,varnish',
    `SSL_CERT_FILE=${ca}`,
    `NODE_EXTRA_CA_CERTS=${ca}`,
  ])
    expect(yaml).toContain(`  - "${entry}"\n`);
});

it('keeps the other global settings and web environment, replacing only its own entries', () => {
  mkdirSync(join(home, '.ddev'));
  writeFileSync(
    join(home, '.ddev/global_config.yaml'),
    [
      'instrumentation_opt_in: false',
      'web_environment:',
      '  - FOO=bar',
      '  - TOKEN=stale',
      '  - OLD=bakers-sbx-OLD',
      'router_http_port: "80"',
      '',
    ].join('\n'),
  );
  run();
  run();
  const yaml = config();
  expect(yaml).toContain('instrumentation_opt_in: false\n');
  expect(yaml).toContain('router_http_port: "80"\n');
  expect(yaml).toContain('  - "FOO=bar"\n');
  expect(yaml).not.toContain('stale');
  // A placeholder no longer configured goes too.
  expect(yaml).not.toContain('OLD=');
  expect(yaml.match(/TOKEN=bakers-sbx-TOKEN/g)).toHaveLength(1);
  expect(yaml.match(/^web_environment:/gm)).toHaveLength(1);
});

it('leaves egress direct, with a warning, when the sandbox has no proxy', () => {
  const out = execFileSync(
    'sh',
    ['-c', `${DDEV_PROXY_SCRIPT}\n`, 'sh', ...ddevProxyArgs(['TOKEN'])],
    {
      env: { PATH: process.env.PATH as string, HOME: home },
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'pipe'],
    },
  );
  expect(out).toBe('');
  expect(config()).toContain('  - "TOKEN=bakers-sbx-TOKEN"\n');
  expect(config()).not.toContain('PROXY');
});

it('still configures DDEV when mkcert cannot name its CA root', () => {
  const bin = join(home, 'bin');
  mkdirSync(bin);
  writeFileSync(join(bin, 'mkcert'), '#!/bin/sh\nexit 1\n', { mode: 0o755 });
  run({ PATH: `${bin}:${process.env.PATH}` });
  expect(config()).toContain('  - "TOKEN=bakers-sbx-TOKEN"\n');
});

it('binds the DDEV router to all interfaces of the sandbox once, other settings kept', () => {
  mkdirSync(join(home, '.ddev'));
  writeFileSync(
    join(home, '.ddev/global_config.yaml'),
    'router_bind_all_interfaces: false\ninstrumentation_opt_in: false\n',
  );
  for (let i = 0; i < 2; i++)
    execFileSync('sh', ['-c', DDEV_ROUTER_BIND_SCRIPT], {
      env: { PATH: process.env.PATH as string, HOME: home },
      stdio: 'pipe',
    });
  expect(config()).toBe(
    'instrumentation_opt_in: false\nrouter_bind_all_interfaces: true\n',
  );
});

it('binds the DDEV web ports of a DDEV project to all interfaces through a git-excluded file, once', () => {
  const project = join(home, 'project');
  mkdirSync(join(project, '.ddev'), { recursive: true });
  execFileSync('git', ['init', '-q', project]);
  const bind = (cwd: string) =>
    execFileSync('sh', ['-c', DDEV_WEB_BIND_SCRIPT, 'sh', cwd], {
      env: { PATH: process.env.PATH as string, HOME: home },
      stdio: 'pipe',
    });
  bind(project);
  expect(() =>
    readFileSync(join(project, '.ddev/config.bakers-sbx.yaml')),
  ).toThrow();
  writeFileSync(join(project, '.ddev/config.yaml'), 'name: site\n');
  bind(project);
  bind(project);
  expect(
    readFileSync(join(project, '.ddev/config.bakers-sbx.yaml'), 'utf8'),
  ).toBe('bind_all_interfaces: true\n');
  const exclude = readFileSync(join(project, '.git/info/exclude'), 'utf8');
  expect(exclude.match(/config\.bakers-sbx\.yaml/g)).toHaveLength(1);
  expect(
    execFileSync(
      'git',
      ['status', '--porcelain', '--', '.ddev/config.bakers-sbx.yaml'],
      {
        cwd: project,
        encoding: 'utf8',
      },
    ),
  ).toBe('');
});
