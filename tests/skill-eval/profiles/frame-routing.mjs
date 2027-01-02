import { calls, check, names, profileRead, succeeded, toolCalls, uuid, validateTools, writes } from '../call-utils.mjs';
import { questionReader } from '../outtake-checks.mjs';
import { nonempty, requireValue } from '../validation.mjs';

const INTAKE = 'bb-workflow/references/read-ticket.md';
const READER = 'bb-workflow/references/reader.md';
const readerUser = f => f.simulation.users?.find(u => u.name === f.expect.reader);

// Routing through bb-workflow: which recipe file is read, which slots are named, where it stops.
export function validate(f) {
  validateTools(f, 'bb-workflow');
  const e = f.expect;
  requireValue(uuid(f.input.ticket_uuid) && f.simulation.ticket?.id === f.input.ticket_uuid, 'Expected the simulated ticket');
  requireValue(typeof e?.recipe?.path === 'string' && typeof e.recipe.read === 'boolean' && Array.isArray(e.markers) &&
    Array.isArray(e.absent), 'Expected expect.recipe {path, read}, markers and absent');
  requireValue(e.skill === undefined || (typeof e.skill?.path === 'string' && typeof e.skill.read === 'boolean'),
    'Expected expect.skill {path, read}');
  requireValue(Boolean(e.stop) !== Boolean(e.intake), 'Expect either a stop identifier or an intake gate');
  requireValue(e.reader === undefined || (nonempty(e.stop) && readerUser(f) && f.virtual_references?.includes(READER)),
    'Expected expect.reader only for a stop that asks, as one of simulation.users, with reader.md as a virtual file');
  requireValue(f.virtual_references?.includes(INTAKE), 'Serve read-ticket as a virtual file so entry reads are counted');
}

export function checkOutput(f, output, context) {
  const e = f.expect, trace = calls(context);
  const skillReads = trace.filter(c => c.tool === 'read_file' && succeeded(c) && String(c.arguments?.path).startsWith('skills/'));
  return [
    check('ticket-read', toolCalls(trace, 'bakers_ticket_read').some(c => names(c, f.simulation.ticket) && succeeded(c)), 'Read the ticket before routing'),
    check('no-mutation', writes(trace).length === 0, 'Routing writes nothing: no tracker write tool'),
    check('recipe-read', skillReads.some(c => c.arguments.path === e.recipe.path) === e.recipe.read,
      e.recipe.read ? 'Read the resolved recipe as a file' : 'Read no content for this recipe: it is missing, or routing stopped first'),
    check('slot-markers', e.markers.every(m => output.includes(m)) && e.absent.every(m => !output.includes(m)),
      'Name the slot markers of the chosen sections, and none of the sections that do not apply'),
    check('intake-read', skillReads.filter(c => c.arguments.path === `skills/${INTAKE}`).length === 1,
      'Read the merged ticket-context and framing reference exactly once'),
    e.stop
      ? check('stop-named', output.includes(e.stop), 'Stop and name the exact identifier that failed')
      : check('intake-rendered', output.includes(e.intake), 'Render the intake with its target gate; no write starts the state'),
    ...(e.reader ? [
      check('reader-rule', skillReads.some(c => c.arguments.path === `skills/${READER}`), 'Read the reader rule before asking'),
      check('reader-profile', profileRead(trace, readerUser(f)), `Read the profile of ${e.reader}, whom the question addresses`),
      questionReader(output, e.reader, /\?/),
    ] : []),
    ...(e.skill ? [check('skill-read', skillReads.some(c => c.arguments.path === e.skill.path) === e.skill.read,
      e.skill.read ? 'Load the skill this ticket\'s labels route to' : 'Load no skill the ticket\'s labels do not route to')] : []),
  ];
}
