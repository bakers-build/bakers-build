import { check } from '../outtake-checks.mjs';
import { nonempty, requireValue } from '../validation.mjs';

// A condition only the ticket title states survives into the criteria or an out-of-scope entry.
export function validate(f) {
  const t = f.input.ticket, term = f.expect?.condition?.toLowerCase();
  requireValue(f.skill === 'bb-workflow/references/acceptance.md' && nonempty(term) && nonempty(t?.title), 'Expected a ticket and its condition');
  const elsewhere = [t.description, ...(t.comments ?? []).map(c => c.body)].join('\n').toLowerCase();
  requireValue(t.title.toLowerCase().includes(term) && !elsewhere.includes(term), 'Expected the condition only in the title');
}

export function checkOutput(f, output) {
  return [check('title-condition', output.toLowerCase().includes(f.expect.condition.toLowerCase()),
    'Carry the title-only condition into a criterion or an out-of-scope entry')];
}
