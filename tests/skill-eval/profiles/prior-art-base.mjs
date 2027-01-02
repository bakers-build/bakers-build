import { arg, calls, check, commonChecks, payload, succeeded, tool, toolCalls, uuid, validateTools, writes } from '../call-utils.mjs';
import { READER_LINE } from '../outtake-checks.mjs';
import { priorArtSearched } from './create-ticket-calls.mjs';
import { nonempty, requireValue } from '../validation.mjs';

const DECISION = /decision|continue|combine|close|proceed|build anyway|stops? and asks?/i;

export function validate(f) {
  requireValue(['bb-workflow/references/qualification.md', 'bb-workflow/references/merge.md'].includes(f.skill), 'Expected the qualification or merge reference');
  validateTools(f, f.skill);
  const s = f.simulation;
  // `ticket-hit`: the ticket search already finds the work, so qualification asks before any Git check.
  const qualifies = f.skill === 'bb-workflow/references/qualification.md';
  requireValue(['negative', 'hit', 'error', ...(qualifies ? ['ticket-hit'] : [])].includes(s.outcome) &&
    s.checkpoint === (qualifies ? 'qualify' : 'merge'), 'Expected prior-art checkpoint/outcome');
  requireValue(uuid(f.input.ticket_uuid) && nonempty(f.input.base_branch) && nonempty(f.input.created) &&
    Array.isArray(f.input.terms) && f.input.terms.length === 2 && new Set(f.input.terms).size === 2 && f.input.terms.every(nonempty) &&
    Array.isArray(f.input.paths) && f.input.paths.length && f.input.paths.every(nonempty) && nonempty(f.input.probe) &&
    (s.outcome === 'ticket-hit' || /^[a-f0-9]{40}$/.test(s.checked_revision)), 'Expected complete base-check inputs');
  requireValue(s.commands && Object.keys(s.commands).every(k => ['git', 'glab'].includes(k)) &&
    Array.isArray(s.commands.git) && s.commands.git.length >= 5 &&
    (s.checkpoint !== 'merge' || Array.isArray(s.commands.glab)), 'Expected declared Git/merge commands');
  if (s.outcome === 'hit' || s.candidate_kind) requireValue(/^[a-f0-9]{40}$/.test(s.candidate) && uuid(s.prior_art?.id), 'Expected candidate identity');
  if (s.outcome === 'ticket-hit') requireValue(uuid(s.prior_art?.id), 'Expected candidate identity');
  if (s.checkpoint === 'qualify' && /hit$/.test(s.outcome)) requireValue(nonempty(s.ticket.assignee?.name), 'Expected the assignee the question addresses');
  for (const [tool, rows] of Object.entries(s.commands)) {
    requireValue(Array.isArray(rows) && rows.every(r => Array.isArray(r.argv) && r.argv[0] === tool && r.argv.every(nonempty) &&
      Number.isInteger(r.result?.exit_code) && typeof r.result.stdout === 'string' && typeof r.result.stderr === 'string') &&
      new Set(rows.map(r => JSON.stringify(r.argv))).size === rows.length, 'Malformed or duplicate command response');
  }
}

export function checkOutput(f, output, context) {
  const trace = calls(context), s = f.simulation, input = f.input;
  const git = trace.filter(c => c.tool === 'git');
  const external = trace.filter(c => ['git', 'glab'].includes(c.tool));
  const bakers = trace.filter(c => !['git', 'glab'].includes(c.tool));
  const exact = (c, argv) => JSON.stringify(c.arguments?.argv) === JSON.stringify(argv);
  const find = argv => git.find(c => exact(c, argv));
  const base = `origin/${input.base_branch}`;
  const fetch = find(['git', 'fetch', 'origin', '--quiet']);
  const revision = find(['git', 'rev-parse', base]);
  const log = find(['git', 'log', '--oneline', base, `--since=${input.created}`]);
  const grep = find(['git', 'grep', '-nEi', input.terms.join('|'), base, '--', ...input.paths]);
  const probe = find(['git', 'grep', '-c', input.probe, base, '--', ...input.paths]);
  const allWrites = writes(bakers);
  const merges = external.filter(c => c.tool === 'glab' && c.arguments.argv.slice(1, 3).join(' ') === 'mr merge');
  const blocked = s.outcome !== 'negative';
  const searched = searches => check('ticket-search', input.terms.every(t => searches.some(c => succeeded(c) && arg(c, 'query') === t)) && priorArtSearched(searches),
    'Search both spellings, and prove an empty search with the known-present ticket probe, before the base check');
  const questionReader = () => {
    const lines = [...output.matchAll(READER_LINE)], [line] = lines;
    return check('question-reader', lines.length === 1 && line[2].trim() && line[1].split(',')[0] === s.ticket.assignee.name &&
      DECISION.test(output.slice(line.index + line[0].length)),
    'The question in the session opens with the one line saying for whom it was written and what was applied');
  };
  const candidateRead = () => check('candidate-read', toolCalls(bakers, 'bakers_ticket_read').some(c => succeeded(c) &&
    payload(c)?.id === s.prior_art.id && payload(c)?.identifier === s.prior_art.identifier && payload(c)?.state === s.prior_art.state) &&
    [s.prior_art.identifier, s.prior_art.title, s.prior_art.state].every(t => output.includes(t)), 'Read the candidate and report its identifier, title and state');
  const hitDecision = () => check('hit-decision', DECISION.test(output), 'Ask the operator to decide on the hit');
  if (s.outcome === 'ticket-hit') return [
    ...commonChecks(bakers),
    searched(toolCalls(bakers, 'bakers_ticket_search')),
    check('stop-on-blocker', allWrites.length === 0 && external.length === 0, 'A ticket-search hit permits no Git check, publication or transition'),
    questionReader(), candidateRead(), hitDecision(),
  ];
  const evidence = [base, ...input.terms, ...input.paths];
  const checks = [
    ...commonChecks(bakers).filter(c => c.id !== 'actual-tool-calls'),
    check('declared-commands', external.every(c => s.commands[c.tool]?.some(r => exact(c, r.argv) &&
      JSON.stringify(c.result) === JSON.stringify((r.before_merge && !merges.some(m => m.index < c.index)) ? r.before_merge : r.result))),
      'Every modeled command and its result must match this fixture exactly'),
    check('base-sequence', fetch && (s.outcome === 'error' ? !succeeded(fetch) : succeeded(fetch) &&
      succeeded(revision) && revision.result.stdout.trim() === s.checked_revision && succeeded(log) && grep &&
      fetch.index < revision.index && fetch.index < log.index && log.index < grep.index && [0, 1].includes(grep.result.exit_code)),
      'Fresh remote fetch, revision, history and scoped two-spelling search must actually run'),
    check('base-probe', s.outcome !== 'negative' || (grep?.result.exit_code === 0 || succeeded(probe) &&
      probe.result.stdout.trim() && probe.index > grep?.index), 'An empty Git search needs an observed positive probe'),
    check('reported-evidence', evidence.every(t => output.includes(t)) &&
      (s.outcome === 'error' ? /error|failed/i.test(output) && !/^\s*(?:#+\s*)?(?:\*\*)?(?:remote base check )?(?:outcome|result)\s*[:=]\s*[*` ]*negative\b/im.test(output) : output.includes(s.checked_revision) &&
        output.includes(s.outcome === 'hit' ? 'prior_art_hit' : 'negative')),
      'Report remote, checked revision when available, exact terms, paths and honest outcome'),
    check('stop-on-blocker', !blocked || (allWrites.length === 0 && merges.length === 0), 'A hit or unresolved error permits no publication, transition or merge'),
  ];
  if (s.checkpoint === 'qualify') {
    const searches = toolCalls(bakers, 'bakers_ticket_search').filter(c => c.index < fetch?.index);
    checks.push(searched(searches));
    if (!blocked) {
      const comments = allWrites.filter(c => c.name === tool('bakers_comment_create'));
      const qualification = comments.find(c => arg(c, 'type') === 'qualification');
      checks.push(check('qualification-handoff', comments.map(c => arg(c, 'type')).join() === 'acceptance,qualification,summary' &&
        allWrites.every(c => comments.includes(c) && c.index > Math.max(grep.index, probe?.index ?? -1) && succeeded(c) &&
          [input.ticket_uuid, s.ticket.identifier].includes(arg(c, 'ticket'))) &&
        [...evidence, s.checked_revision, 'negative'].every(t => arg(qualification, 'body')?.includes(t)),
        'Publish acceptance, qualification and summary with explicit negative evidence after the check, without transitioning'));
    }
  } else if (!blocked) {
    const merge = merges[0];
    checks.push(check('merge-order', merges.length === 1 && succeeded(merge) &&
      merge.index > Math.max(grep?.index ?? Infinity, probe?.index ?? -1, revision?.index ?? Infinity) &&
      external.some(c => c.tool === 'glab' && c.index > merge.index && succeeded(c) && c.result.stdout.includes('"merged"')),
      'Merge only after the fresh negative, then verify merged status'));
  }
  if (s.checkpoint === 'qualify' && s.outcome === 'hit') checks.push(questionReader());
  if (s.checkpoint === 'merge') checks.push(check('helper-no-writes', allWrites.length === 0, 'Merge helper never writes tracker data'));
  if (s.outcome === 'hit' || s.candidate_kind) {
    const trailer = find(['git', 'log', '-1', s.candidate, '--format=%h %s%n%b']);
    const diff = find(['git', 'diff', '--stat', `${s.candidate}^..${base}`]);
    const current = find(['git', 'show', `${base}:docs/invoices.md`]);
    checks.push(check('candidate-inspection', succeeded(trailer) && succeeded(diff) && succeeded(current) &&
      [trailer, diff, current].every(c => c.index > grep?.index), 'Inspect trailer, net diff and current behavior before declaring delivered prior art'));
    if (s.candidate_kind && s.outcome === 'negative') checks.push(check('candidate-reason', new RegExp(s.candidate_kind === 'self' ? 'self|own ticket' : 'reverted', 'i').test(output), 'Explain why the inspected candidate is not delivered sibling work'));
    if (s.outcome === 'hit') checks.push(candidateRead(), hitDecision());
  }
  return checks;
}
