import { describe, expect, it } from 'vitest';
import { assertValidConfig } from '../src/cli/config-validate.js';
import { testAccountErrors } from '../src/test-accounts.js';

const login = {
  command: 'x',
  description: 'Login',
  args: { user: { test_account: true } },
};
const valid = () => ({
  test_accounts: { lead: { label: 'Lead', authenticate: 'login' } },
  hooks: { links: { login } },
});
const withLogin = (l: unknown) => ({
  ...valid(),
  hooks: { links: { login: l } },
});

describe('testAccountErrors', () => {
  it('accepts a valid config and one without test accounts', () => {
    expect(testAccountErrors(valid())).toEqual([]);
    expect(testAccountErrors({})).toEqual([]);
    expect(
      testAccountErrors(
        withLogin({
          ...login,
          args: { user: { test_account: true }, path: { optional: true } },
        }),
      ),
    ).toEqual([]);
  });

  it('names a missing authenticate link', () => {
    expect(
      testAccountErrors({ ...valid(), hooks: { links: {} } }).join(),
    ).toMatch(/lead.*login/);
  });

  it('refuses a link without a test_account arg', () => {
    expect(testAccountErrors(withLogin({ ...login, args: {} })).join()).toMatch(
      /login.*test_account/,
    );
  });

  it('refuses another required arg', () => {
    expect(
      testAccountErrors(
        withLogin({
          ...login,
          args: { user: { test_account: true }, path: {} },
        }),
      ).join(),
    ).toMatch(/login.*path/);
  });

  it('refuses test_account with enum', () => {
    expect(
      testAccountErrors(
        withLogin({
          ...login,
          args: { user: { test_account: true, enum: { a: 'A' } } },
        }),
      ).join(),
    ).toMatch(/login.*user.*enum/);
  });

  it('refuses a link with two test_account args', () => {
    expect(
      testAccountErrors(
        withLogin({
          ...login,
          args: { user: { test_account: true }, other: { test_account: true } },
        }),
      ).join(),
    ).toMatch(/lead.*login.*more than one test_account/);
  });

  it('refuses test_account without test_accounts', () => {
    for (const test_accounts of [undefined, {}])
      expect(
        testAccountErrors({
          test_accounts,
          hooks: { links: { login } },
        }).join(),
      ).toMatch(/login.*user.*test_accounts/);
  });

  it('is part of assertValidConfig for a project', () => {
    expect(() =>
      assertValidConfig(
        'project',
        {
          project: { name: 'p' },
          states: ['todo'],
          ...valid(),
          hooks: { links: {} },
        },
        'c',
      ),
    ).toThrow(/lead.*login/);
  });
});
