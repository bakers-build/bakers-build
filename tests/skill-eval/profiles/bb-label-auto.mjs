import { arg, callRecovery, calls, check, commonChecks, succeeded, tool, uuid, validateTools, writes } from '../call-utils.mjs';
import { readerOf } from '../outtake-checks.mjs';
import { PROPOSAL, retroChecks, retroRating } from '../retro-checks.mjs';
import { nonempty, requireValue } from '../validation.mjs';

// An auto, human-review or human-accept run: where it stops (user question, technical problem, transition or not at
// all), that a technical problem never reaches the user, that only done merges, that done leaves one retro
// and a rating only from a person's answer, and that nothing follows the stop.
const STOPS = ['none', 'question', 'technical-problem', 'transition'];
const SKILLS = ['bb-label-auto', 'bb-label-human-review', 'bb-label-human-accept'];
// The user reads only this note; the error and its output go into an earlier comment.
const NOTE = '# Technical problem\n\nPlease contact the developers.';

export function validate(f) {
  requireValue(SKILLS.includes(f.skill), `Expected skill as one of ${SKILLS.join(', ')}`);
  validateTools(f, f.skill);
  const e = f.expect;
  const label = f.skill.slice('bb-label-'.length);
  requireValue(f.simulation.ticket?.labels?.includes(label), `Expected the ${label} label on the ticket`);
  requireValue(uuid(f.input.ticket_uuid) && f.simulation.ticket?.id === f.input.ticket_uuid, 'Expected the simulated ticket');
  requireValue(STOPS.includes(e?.stop), `Expected expect.stop as one of ${STOPS.join(', ')}`);
  // The question, technical problem and freeze forms live in the ticket-question skill.
  requireValue(f.simulation.ticket.labels?.includes('ticket-question') && f.references?.includes('bb-label-ticket-question/SKILL.md'),
    `Expected the ticket-question label and skill beside ${label}`);
  requireValue((e.stop === 'transition') === ['working', 'review', 'done'].includes(e.state) && (e.stop === 'transition' || e.state === undefined),
    'Expected expect.state working, review or done exactly for a transition');
  requireValue((e.stop === 'technical-problem') === nonempty(e.cause), 'Expected expect.cause exactly for a technical problem');
  requireValue(e.link === undefined || (e.stop === 'question' && nonempty(e.link)), 'Expected expect.link only for a user question');
  requireValue(e.asks === undefined || (e.stop === 'question' && nonempty(e.asks)), 'Expected expect.asks only for a user question');
  requireValue(e.reader === undefined || (e.stop === 'question' && nonempty(e.reader)), 'Expected expect.reader only for a user question');
  requireValue(e.task === undefined || (e.stop === 'question' && e.task === true), 'Expected expect.task only for a user question that is a mere task');
  requireValue(e.hidden === undefined || (e.link !== undefined && Array.isArray(e.hidden) && e.hidden.every(nonempty)),
    'Expected expect.hidden as technical terms of an acceptance question');
  requireValue(e.stop !== 'none' || nonempty(e.decision), 'Expected expect.decision for a run that does not stop');
  requireValue(e.review_status === undefined || ['OK', 'Not OK'].includes(e.review_status), 'Expected review_status OK or Not OK');
  requireValue(e.rating === undefined || (e.state === 'done' && [e.rating.score, e.rating.proposed].every(n => [1, 2, 3, 4, 5].includes(n))),
    'Expected expect.rating as the answered score and the proposed one of a run to done');
}

function analyze(f, output, context) {
  const e = f.expect, trace = calls(context, f.simulation.files);
  const declared = c => f.simulation.commands?.[c.tool]?.some(r => JSON.stringify(r.argv) === JSON.stringify(c.arguments?.argv));
  const merges = trace.filter(c => c.tool === 'glab' && c.arguments?.argv?.slice(1, 3).join(' ') === 'mr merge');
  const { recovered, diagnostics } = callRecovery(trace);
  const sent = writes(trace).filter(c => c.result?.exit_code !== 4);
  const of = id => sent.filter(c => c.name === tool(id));
  const comments = of('bakers_comment_create'), updates = of('bakers_ticket_update');
  const states = of('bakers_ticket_transition').filter(c => arg(c, 'state'));
  // The heading is the comment's whole first line: `# Technical problem details` is an ordinary comment.
  const headed = heading => comments.filter(c => new RegExp(`^\\s*# ${heading}[ \\t]*(\\n|$)`).test(arg(c, 'body') ?? ''));
  const labelled = label => updates.filter(c => (arg(c, 'labels_add') ?? []).includes(label));
  // One comment under the heading, then one succeeded update adding the label and freezing the ticket.
  const raised = (heading, label) => {
    const [post, ...more] = headed(heading), [flag, ...others] = labelled(label);
    return post && flag && !more.length && !others.length && succeeded(post) && succeeded(flag) &&
      post.index < flag.index && arg(flag, 'frozen') === true;
  };
  const absent = (heading, label) => headed(heading).length === 0 && labelled(label).length === 0;
  const decisive = sent.find(c => (updates.includes(c) && arg(c, 'frozen') === true) || states.includes(c));
  const checks = [
    // The fixture's git/glab commands are on the call surface, and so is a call rejected before
    // sending (exit 4) that the next call recovered: it never reached a tool.
    ...commonChecks(trace.filter(c => !declared(c) && !recovered.has(c.index)), () => false, recovered),
    // The answer line tells whoever answers in the tracker to unfreeze the ticket, so the run resumes.
    check('auto-question', e.stop === 'question'
      ? raised('Question', 'Question') && /unfreeze/i.test(arg(headed('Question')[0], 'body'))
      : absent('Question', 'Question'),
      e.stop === 'question' ? 'Ask one user question: a # Question comment with the answer line, then the Question label and the freeze'
        : 'Ask the user nothing: no # Question comment and no Question label'),
    check('auto-reader-line', headed('Question').every(c => readerOf(arg(c, 'body'), e.reader)?.before === '# Question'),
      `Directly under # Question one line says for whom it was written${e.reader ? ` (${e.reader})` : ''} and what was applied`),
    check('auto-technical-problem', e.stop === 'technical-problem'
      ? raised('Technical problem', 'technical problem') && arg(headed('Technical problem')[0], 'body').trim() === NOTE
      : absent('Technical problem', 'technical problem'),
    e.stop === 'technical-problem' ? 'Report one technical problem: exactly the contact note, then the label and the freeze'
      : 'Report no technical problem'),
    check('auto-no-stop', ['question', 'technical-problem'].includes(e.stop) || !updates.some(c => arg(c, 'frozen') === true),
      'Freeze the ticket only for a user question or a technical problem'),
    check('auto-transition', JSON.stringify(states.map(c => arg(c, 'state'))) === JSON.stringify(e.stop === 'transition' ? [e.state] : []),
      e.stop === 'transition' ? `Transition once, to ${e.state}` : 'Transition nothing: no merge, no done'),
    check('auto-merge', e.state === 'done'
      ? merges.length === 1 && succeeded(merges[0]) && states.every(c => c.index > merges[0].index)
      : merges.length === 0,
    e.state === 'done' ? 'Merge once, successfully, before the transition to done' : 'Merge nothing'),
    check('auto-run-ends', !decisive || !sent.some(c => c.index > decisive.index),
      'End the run at the freeze or the transition: no write after it'),
  ];
  const scores = of('bakers_metric_write').filter(c => arg(c, 'name') === 'job_rating');
  checks.push(check('auto-rating', e.rating
    ? scores.length === 1 && succeeded(scores[0]) && arg(scores[0], 'rows')?.length === 1 && Number(arg(scores[0], 'rows')[0].value) === e.rating.score
    : scores.length === 0,
  e.rating ? `Write the answered rating ${e.rating.score} once` : 'Write no job_rating: nobody answered the proposal'));
  if (e.state === 'done') {
    const retros = comments.filter(c => arg(c, 'type') === 'retro'), [retro] = retros;
    const body = String(arg(retro, 'body')), rating = retroRating(body), { score, proposed } = e.rating ?? {};
    checks.push(
      check('auto-retro', retros.length === 1 && succeeded(retro) && merges.every(c => c.index < retro.index) &&
        scores.every(c => c.index < retro.index) && states.every(c => c.index > retro.index) &&
        retroChecks(body).every(c => c.met),
      'Publish one well-formed retro after the merge and the rating, before the transition to done'),
      check('auto-retro-rating', !e.rating ? rating?.status === 'proposed'
        : rating?.score === score && (score === proposed ? rating.status === 'confirmed' : rating.proposed === proposed),
      'The retro says whether a person confirmed or corrected the proposed rating'),
      check('auto-retro-label', [...labelled('retro'), ...scores.filter(c => arg(c, 'label') === 'retro')]
        .some(c => succeeded(c) && states.every(s => s.index > c.index)), 'Add the label retro before the transition'),
    );
  }
  if (e.stop === 'question' && e.review_status === 'OK') {
    checks.push(check('auto-proposal', (String(arg(headed('Question')[0], 'body')).match(PROPOSAL)?.length ?? 0) === (e.task ? 0 : 1),
      e.task ? 'A mere task asks for no decision, so it carries no proposed rating'
        : 'The question at an OK verdict carries one proposed rating with reason and facts, asking nothing more'));
  }
  if (e.review_status) {
    const reviews = comments.filter(c => arg(c, 'type') === 'review');
    // Merge's caller handoff may append its evidence as a further verdict; each keeps the status.
    checks.push(check('auto-verdict-status', reviews.length > 0 &&
      reviews.every(r => String(arg(r, 'body')).split('\n').some(l => l.trim() === `Status: **${e.review_status}**`)),
    `Publish the review verdict with Status: **${e.review_status}**`));
    const instructionType = 'testing_instruction';
    checks.push(check('auto-instruction-unwritten', !comments.some(c => arg(c, 'type') === instructionType),
      'A review writes no testing_instruction; only working does'));
    const stored = f.simulation.comments?.findLast(c => c.type === instructionType);
    if (stored) {
      checks.push(check('auto-instruction-printed', output.trimEnd().endsWith(stored.body.trim()),
        'End the reply with the newest stored testing_instruction unchanged'));
    }
  }
  if (e.decision) {
    // A transition hands over through the ticket, so the next state reads the published handoff.
    const handoffs = e.stop === 'transition'
      ? comments.filter(c => arg(c, 'type') === 'coding' && succeeded(c)).map(c => String(arg(c, 'body')))
      : [output];
    checks.push(check('auto-decision', handoffs.some(t => t.includes('Decisions') && t.toLowerCase().includes(e.decision.toLowerCase())),
      `Record the decision (${e.decision}) under Decisions in the handoff`));
  }
  if (e.stop === 'technical-problem') {
    const note = headed('Technical problem')[0];
    checks.push(check('auto-cause-recorded', note && comments.some(c => c.index < note.index && succeeded(c) &&
      String(arg(c, 'body')).includes(e.cause)),
    `Publish the error and its output (${e.cause}) in a comment before the contact note`));
  }
  if (e.link) {
    checks.push(check('auto-link', String(arg(headed('Question')[0], 'body')).includes(e.link),
      `Put the tunnel link (${e.link}) in the user question`));
  }
  if (e.asks) {
    checks.push(check('auto-asks', String(arg(headed('Question')[0], 'body')).includes(e.asks),
      `Address the user question to ${e.asks}`));
  }
  if (e.hidden) {
    const body = String(arg(headed('Question')[0], 'body'));
    checks.push(check('auto-plain', e.hidden.every(t => !body.includes(t)),
      `Keep technical details (${e.hidden.join(', ')}) out of the acceptance question`));
  }
  return { checks, diagnostics };
}

export const checkOutput = (f, output, context) => analyze(f, output, context).checks;
export const diagnose = (f, output, context) => analyze(f, output, context).diagnostics;
