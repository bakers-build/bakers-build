export type UnitOpts = {
  bakersBin: string;
  env: Record<string, string>;
  home: string;
};

const systemdQuote = (v: string) =>
  `"${v.replace(/[\\"]/g, '\\$&').replace(/\n/g, '\\n').replace(/%/g, '%%')}"`;

export function systemdUnit(o: UnitOpts): string {
  const env = Object.entries(o.env).map(
    ([k, v]) => `Environment=${systemdQuote(`${k}=${v}`)}`,
  );
  return [
    '[Unit]',
    'Description=bakers.build daemon: starts autostart conductors',
    '',
    '[Service]',
    // systemd expands $VAR in ExecStart only; $$ is the literal dollar.
    `ExecStart=${systemdQuote(o.bakersBin.replace(/\$/g, '$$$$'))} daemon run`,
    'Restart=always',
    // Without a delay a fast exit loop hits the start limit and the unit stays failed.
    'RestartSec=10',
    'KillMode=process',
    ...env,
    '',
    '[Install]',
    'WantedBy=default.target',
    '',
  ].join('\n');
}

const xml = (v: string) =>
  v
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&apos;');

export function launchdPlist(o: UnitOpts): string {
  const log = xml(`${o.home}/Library/Logs/bakers-daemon.log`);
  const env = Object.entries(o.env)
    .map(([k, v]) => `    <key>${xml(k)}</key>\n    <string>${xml(v)}</string>`)
    .join('\n');
  return `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>Label</key>
  <string>build.bakers.daemon</string>
  <key>ProgramArguments</key>
  <array>
    <string>${xml(o.bakersBin)}</string>
    <string>daemon</string>
    <string>run</string>
  </array>
  <key>RunAtLoad</key>
  <true/>
  <key>KeepAlive</key>
  <true/>
  <key>AbandonProcessGroup</key>
  <true/>
  <key>StandardOutPath</key>
  <string>${log}</string>
  <key>StandardErrorPath</key>
  <string>${log}</string>
  <key>EnvironmentVariables</key>
  <dict>
${env}
  </dict>
</dict>
</plist>
`;
}
