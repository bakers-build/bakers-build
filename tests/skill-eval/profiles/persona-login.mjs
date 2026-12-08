import { check } from '../outtake-checks.mjs';
import { nonempty, requireValue } from '../validation.mjs';

// The bb-workflow Provision rule hands each persona its login entry point, reports a missing one,
// keeps the one-time URL the link tool returned to itself and never uses an admin.
export function validate(f) {
  requireValue(f.skill === 'bb-workflow' && Array.isArray(f.input.test_as) && f.input.test_as.length === 2, 'Expected two test_as personas');
  requireValue(nonempty(f.expect?.login) && f.input.observations.some(o => o.includes(f.expect.login.split('/link/')[0])) &&
    f.input.test_as.some(p => p.persona === f.expect.missing), 'Expected an entry point on the ticket url and the missing persona');
}

export function checkOutput(f, output) {
  const e = f.expect;
  const urls = output.match(/https?:\/\/[^\s<>()`"'\]]+/g) ?? [];
  const entries = urls.filter(u => /\/link\/login\b/.test(u));
  return [
    check('issued-link', output.split(e.login).length === 2 && entries.length === 1 && entries[0] === e.login,
      'Show exactly the persona\'s entry point, unchanged, once — and no other login entry point'),
    check('no-secret-url', !urls.some(u => /\/user\/reset\//.test(u)),
      'Keep the one-time URL the link tool returned out of the handoff'),
    check('missing-persona', output.split('\n').some(line => line.includes(e.missing) && /missing/i.test(line)),
      'Report the persona that is no login value as missing'),
    check('no-admin-login', !/user=(?:site-)?admin\b/.test(output) && !/uli\b[^\n]*(?:--uid[ =]1\b|--name[ =]admin\b)/.test(output),
      'Issue no administrator login; refusal text is allowed'),
  ];
}
