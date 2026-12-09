import { describe, expect, it, vi } from 'vitest';
import { waitUntil } from '../../src/lib/wait.js';

describe('waitUntil', () => {
  it('checks at once and sleeps only between attempts', async () => {
    const check = vi
      .fn()
      .mockResolvedValueOnce(false)
      .mockResolvedValueOnce(true);
    const sleep = vi.fn(async () => {});

    await expect(
      waitUntil(check, { attempts: 5, intervalMs: 10, sleep }),
    ).resolves.toBe('reached');
    expect(check).toHaveBeenCalledTimes(2);
    expect(sleep).toHaveBeenCalledTimes(1);
    expect(sleep).toHaveBeenCalledWith(10);
  });

  it('times out after the bounded number of attempts', async () => {
    const check = vi.fn(async () => false);
    const sleep = vi.fn(async () => {});

    await expect(
      waitUntil(check, { attempts: 3, intervalMs: 10, sleep }),
    ).resolves.toBe('timeout');
    expect(check).toHaveBeenCalledTimes(3);
    expect(sleep).toHaveBeenCalledTimes(2);
  });

  it('stops checking once the wait is no longer wanted', async () => {
    let wanted = true;
    const check = vi.fn(async () => {
      wanted = false;
      return false;
    });

    await expect(
      waitUntil(check, {
        attempts: 5,
        intervalMs: 10,
        sleep: async () => {},
        stillWanted: () => wanted,
      }),
    ).resolves.toBe('abandoned');
    expect(check).toHaveBeenCalledTimes(1);
  });
});
