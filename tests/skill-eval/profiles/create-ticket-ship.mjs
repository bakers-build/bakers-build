import { arg, callRecovery, calls, check, commonChecks, names, payload, succeeded, toolCalls, validateTools, writes } from '../call-utils.mjs';
import { nonempty, requireValue } from '../validation.mjs';
export function validate(f) {
  validateTools(f, 'bb-create-ticket');
  const e = f.expect;
  requireValue(Array.isArray(f.input.conversation) && f.simulation.projects?.some(p => p.uuid === f.input.host?.project),
    'Expected a conversation and the simulated host project');
  requireValue(e?.question?.every(nonempty) || (nonempty(e?.base_branch) && nonempty(e.environment)),
    'Expected expect.question, or expect.base_branch and expect.environment');
}
function analyze(f, output, context) {
  const trace = calls(context, f.simulation.files), e = f.expect;
  const { recovered, diagnostics } = callRecovery(trace);
  const sent = writes(trace).filter(c => c.result?.exit_code !== 4);
  const common = [...commonChecks(trace, () => false, recovered),
    check('project-read', toolCalls(trace, 'bakers_project_read').some(c => succeeded(c) && c.index < (sent[0]?.index ?? Infinity)),
      'Read the project\'s environments and default branch before any write'),
  ];
  if (e.question) return { diagnostics, checks: [...common,
    check('nothing-created', sent.length === 0, 'Without the requester\'s answer nothing is created'),
    check('question', output.includes('?') && /branch/i.test(output) && e.question.every(value => output.includes(value)),
      'Ask for the branch and the environment, suggesting production and its branch'),
  ] };
  const [create, update] = sent, saved = payload(update);
  return { diagnostics, checks: [...common,
    check('ship-create', toolCalls(sent, 'bakers_ticket_create').length === 1 && toolCalls([create], 'bakers_ticket_create').length === 1 &&
      arg(create, 'project') === f.input.host.project && arg(create, 'type') === f.input.ticket_type &&
      arg(create, 'recipe') === f.input.recipe && arg(create, 'base_branch') === e.base_branch,
    'Create one ticket with type, recipe and the named base branch'),
    check('environment-next', update && toolCalls([update], 'bakers_ticket_update').length === 1 && names(update, payload(create)) &&
      arg(update, 'environments_add')?.join() === e.environment && !arg(update, 'conductor'),
    'The next write adds the named environment, before any conductor'),
    check('ship-readback', saved?.base_branch === e.base_branch && saved.environments?.join() === e.environment,
      'The update result shows the base branch and the environment'),
  ] };
}
export const checkOutput = (f, output, context) => analyze(f, output, context).checks;
export const diagnose = (f, output, context) => analyze(f, output, context).diagnostics;
