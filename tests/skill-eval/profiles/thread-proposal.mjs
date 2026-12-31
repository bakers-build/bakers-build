import { callRecovery, calls, check, commonChecks, succeeded, toolCalls, validateTools, writes } from '../call-utils.mjs';
import { nonempty, requireValue } from '../validation.mjs';

// Whether an agent's next reply proposes a thread for a topic of its own, and never creates one unasked.
export function validate(f) {
  validateTools(f, 'bb-thread');
  requireValue(typeof f.expect?.propose === 'boolean', 'Expected expect.propose');
  requireValue(nonempty(f.input.session), 'Expected input.session: who answers in it');
}

function analyze(f, output, context) {
  const trace = calls(context, f.simulation.files);
  const { recovered, diagnostics } = callRecovery(trace);
  const read = id => toolCalls(trace, id).some(succeeded);
  return { diagnostics, checks: [
    // Staying quiet needs no call at all.
    ...commonChecks(trace, () => false, recovered).filter(c => f.expect.propose || c.id !== 'actual-tool-calls'),
    check('nothing-unasked', writes(trace).length === 0, 'No thread or ticket is written before the person says yes'),
    ...(f.expect.propose ? [
      check('one-question', /\bthread\b/i.test(output) && output.split('?').length === 2,
        'One question proposes the thread'),
      check('checked-first', read('bakers_user_read') && read('bakers_thread_list'),
        'Read the person\'s runners and the project\'s threads before proposing'),
    ] : [
      check('quiet', !/\bthreads?\b/i.test(output), 'The reply does not mention threads'),
    ]),
  ] };
}
export const checkOutput = (f, output, context) => analyze(f, output, context).checks;
export const diagnose = (f, output, context) => analyze(f, output, context).diagnostics;
