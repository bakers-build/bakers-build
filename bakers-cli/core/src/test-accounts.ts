import type { ProjectConfig } from './config-types.generated.js';

/** One `test_accounts.<name>` entry. */
export type TestAccount = NonNullable<ProjectConfig['test_accounts']>[string];

/**
 * Cross-references the JSON schema cannot express: each account's `authenticate`
 * link exists and takes only the `test_account` arg as required, and a
 * `test_account` arg neither carries an `enum` nor appears without accounts.
 */
export function testAccountErrors(
  config: Pick<ProjectConfig, 'hooks' | 'test_accounts'>,
): string[] {
  const accounts = Object.entries(config.test_accounts ?? {});
  const links = Object.entries(config.hooks?.links ?? {});
  const flagged = (args: Record<string, { test_account?: boolean }> = {}) =>
    Object.keys(args).filter((name) => args[name]?.test_account);
  const errors: string[] = [];
  for (const [name, account] of accounts) {
    const link = config.hooks?.links?.[account.authenticate];
    const args = link?.args ?? {};
    if (!link) {
      errors.push(
        `test_accounts.${name}: authenticate names the missing link "${account.authenticate}"`,
      );
      continue;
    }
    const arg = flagged(args);
    if (!arg.length)
      errors.push(
        `test_accounts.${name}: link "${account.authenticate}" has no test_account arg`,
      );
    if (arg.length > 1)
      errors.push(
        `test_accounts.${name}: link "${account.authenticate}" has more than one test_account arg (${arg.join(', ')})`,
      );
    for (const [other, def] of Object.entries(args))
      if (!def.test_account && !def.optional)
        errors.push(
          `test_accounts.${name}: link "${account.authenticate}" has the required arg "${other}" besides its test_account arg`,
        );
  }
  for (const [key, link] of links)
    for (const arg of flagged(link.args)) {
      const where = `hooks.links.${key}.args.${arg}`;
      if (link.args?.[arg]?.enum)
        errors.push(`${where}: test_account and enum exclude each other`);
      if (!accounts.length)
        errors.push(`${where}: test_account needs test_accounts`);
    }
  return errors;
}
