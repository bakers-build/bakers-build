import { describe, expect, it } from 'vitest';
import { launchdPlist, systemdUnit } from '../src/units.js';

const o = {
  bakersBin: '/usr/bin/bakers',
  env: { PATH: '/a:/b', ODD: 'x "y" <&>' },
  home: '/home/u',
};

describe('systemdUnit', () => {
  const u = systemdUnit(o);
  it('runs the daemon with restart and process kill mode', () => {
    expect(u).toContain('ExecStart="/usr/bin/bakers" daemon run');
    expect(u).toContain('Restart=always');
    // A fast exit loop must not hit the default start limit.
    expect(u).toContain('RestartSec=10');
    expect(u).toContain('KillMode=process');
    expect(u).toContain('WantedBy=default.target');
  });
  it('has one quoted Environment line per variable', () => {
    expect(u.match(/^Environment=/gm)).toHaveLength(2);
    expect(u).toContain('Environment="PATH=/a:/b"');
    expect(u).toContain('Environment="ODD=x \\"y\\" <&>"');
  });
});

describe('systemdUnit escaping', () => {
  it('doubles % in Environment values', () => {
    const u = systemdUnit({ ...o, env: { P: '100%h' } });
    expect(u).toContain('Environment="P=100%%h"');
  });
  it('quotes ExecStart and doubles % in it', () => {
    const u = systemdUnit({ ...o, bakersBin: '/opt/my dir/100%/bakers' });
    expect(u).toContain('ExecStart="/opt/my dir/100%%/bakers" daemon run');
  });
  it('doubles $ in ExecStart but not in Environment values', () => {
    const u = systemdUnit({
      ...o,
      bakersBin: '/opt/cost$5/bakers',
      env: { COST: 'a$b' },
    });
    expect(u).toContain('ExecStart="/opt/cost$$5/bakers" daemon run');
    expect(u).toContain('Environment="COST=a$b"');
  });
});

describe('launchdPlist', () => {
  const p = launchdPlist(o);
  it('declares the service keys and log path', () => {
    expect(p).toContain('<string>build.bakers.daemon</string>');
    for (const k of ['RunAtLoad', 'KeepAlive', 'AbandonProcessGroup'])
      expect(p).toMatch(new RegExp(`<key>${k}</key>\\s*<true/>`));
    expect(
      p.match(/\/home\/u\/Library\/Logs\/bakers-daemon\.log/g),
    ).toHaveLength(2);
  });
  it('XML-escapes env values', () => {
    expect(p).toContain('x &quot;y&quot; &lt;&amp;&gt;');
    expect(p).not.toContain('<&>');
  });
});
