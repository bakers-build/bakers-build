import { describe, expect, it } from 'vitest';
import { isPluggableTransportManaged } from '../src/deps-node.js';

describe('isPluggableTransportManaged (BB-681 Task 4)', () => {
  it('recognizes an addon-ports-cloudflare-quick managed process (private route-dir --config marker)', () => {
    const cmdline =
      'cloudflared --config /home/op/.bakers/ports/quick/abc123/gen-1/config.yaml --no-autoupdate tunnel --url http://127.0.0.1:6006 --no-tls-verify=false';
    expect(isPluggableTransportManaged(cmdline)).toBe(true);
  });

  it('recognizes a Named Cloudflare connector (`tunnel run`)', () => {
    expect(
      isPluggableTransportManaged('cloudflared tunnel run my-tunnel'),
    ).toBe(true);
  });

  it('does not flag an unrelated legacy quick-tunnel invocation (reap must still be able to kill those)', () => {
    expect(
      isPluggableTransportManaged(
        'cloudflared tunnel --url http://127.0.0.1:9999',
      ),
    ).toBe(false);
  });
});
