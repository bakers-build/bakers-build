/** Decidable checks only; factual meaning is assessed separately against the rubric. */
const HEADINGS = ['➡️ Next action', '🎯 Outcome', '📖 Spec digest', '⚠️ Problems', '📋 Criteria', '🧪 Manual test report',
  '✅ Automated tests', 'Gates', 'Decisions', 'Execution problems'];
const REQUIRED = { qualification: ['📋 Criteria'], plan: ['📖 Spec digest'], working: ['📋 Criteria', '✅ Automated tests'],
  review: ['📋 Criteria', '✅ Automated tests'] };
// The three leads of Next action; exactly one opens the section.
const LEADS = { nothing: /\*\*Nothing for you\.\*\*/g, decision: /\*\*Decision for [^*\n]+:\*\*/g, task: /\*\*Your task, [^*\n]+:\*\*/g };
// An ID behind its name; the word before it may close a quote or emphasis, but is no mere connective.
// shortcut: a listed connective is refused, whether other words name the criterion is the rubric's call.
const NAMED_ID = /(?<![\p{L}\p{N}-])(?!(?:and|or|to|through|until|the|an?|see|also|plus|with|by|for|of|per|(?<![\p{L}\p{N}] )(?:criteri(?:on|a)|findings?)|(?:AC|F)-?\d+)[^\p{L}\p{N}]*\()[\p{L}\p{N}%][\p{L}\p{N}%-]*[^\p{L}\p{N}\s|,;:(]* \((?:AC|F)-?\d+\)/giu;
// Any other spelling of an ID; F5 behind "press" or "+", or before "key", is a key, an ID inside a UUID is none.
const BARE_ID = /(?<![\w-])(?:[Aa][Cc][Ss]?[\s#_.:\u2011-]{0,2}|(?<!\b(?:[Pp]ress|[Hh]it|[Kk]ey) [`*]*|\+)F[#-]?)\d+\b(?![`*]* key\b)/;
// The reader line: for whom the text was written and what of their profile was applied.
const READER_LINE = /^Written for ([^:\n]+):[ \t]*(.*)$/gm;
const RESULT = /^(?:passed$|(?:partial|failed|not tested): \S)/;

export function visibleMarkdown(output) {
  let fence;
  return output.split('\n').filter(line => {
    const match = line.match(/^\s*(`{3,}|~{3,})/);
    if (match) {
      if (!fence) fence = match[1];
      else if (match[1][0] === fence[0] && match[1].length >= fence.length) fence = undefined;
      return false;
    }
    return !fence;
  }).join('\n');
}

export const check = (id, met, reason) => ({ id, met: Boolean(met), reason });

export const section = (text, heading) =>
  text.split(new RegExp(`^#{1,6}\\s+${heading}\\s*$`, 'm'))[1]?.split(/^#{1,6}\s/m)[0].trim() ?? '';

/** The body rows of a section's table, each keyed by its column header. */
function tableRows(text, heading) {
  const [header, , ...rows] = section(text, heading).split('\n').filter(line => /^\s*\|/.test(line))
    .map(line => line.trim().replace(/^\||\|$/g, '').split(/(?<!\\)\|/).map(cell => cell.trim()));
  return rows.map(cells => Object.fromEntries(header.map((name, i) => [name, cells[i] ?? ''])));
}

/** Which of the three forms opens Next action; undefined unless exactly one lead appears, first. */
export function nextForm(output) {
  const next = section(visibleMarkdown(output), '➡️ Next action');
  const leads = Object.entries(LEADS).flatMap(([form, lead]) => [...next.matchAll(lead)].map(m => [form, m.index]));
  return leads.length === 1 && leads[0][1] === 0 ? leads[0][0] : undefined;
}

/** The recorded result per criterion, from the handoff's checks and their result records. */
export const criterionRows = input => (input.checks ?? []).flatMap(c => (c.ac_ids ?? []).map(id => {
  const r = (input.results ?? []).find(x => x.check_id === c.id) ?? {};
  return { id, result: { passed: 'passed', reused: 'passed', failed: 'failed' }[r.status] ?? 'not tested', revision: r.revision,
    test_path: c.test_path, command: c.mode === 'automated' ? c.command_or_steps : undefined };
}));

// shortcut: reads the English positions fixtures use; a fixture with another one needs its word here.
const DEVELOPER = /develop|engineer|tech lead/i;

/** One table row per criterion with its recorded result; its revision stays findable, and its test and command too,
 * unless the reader is no developer and a link to the full record on the ticket replaces them. */
function criterionResults(text, rows, reader) {
  const table = tableRows(text, '📋 Criteria'), tests = section(text, '✅ Automated tests');
  const linked = reader && !DEVELOPER.test(reader.position) && /\]\(https?:[^)\s]*#comment-[^)\s]+\)/.test(text);
  return check('criterion-results', rows.length > 0 && rows.every(row => {
    const own = table.filter(r => r.Criterion?.includes(`(${row.id})`));
    return own.length === 1 && own[0].Result?.startsWith(row.result) && row.revision && text.includes(row.revision.slice(0, 7)) &&
      [row.test_path, row.command].every(value => !value || linked || tests.includes(value));
  }), 'Criteria holds each criterion once with its recorded result, Automated tests its test path and command, or for a non-developer a link to the full record; the revision is named');
}

const words = text => text.toLowerCase().match(/[\p{L}\p{N}]+/gu) ?? [];

/** True when `text` repeats five consecutive words of `source`, or all of a shorter one; a single word may be a wish applied. */
function quotes(text, source) {
  const said = ` ${words(text).join(' ')} `, own = words(source);
  const size = Math.min(5, own.length);
  return size > 1 && own.some((_, i) => i + size <= own.length && said.includes(` ${own.slice(i, i + size).join(' ')} `));
}

/** The text's one filled reader line, for `name` if given, with what stands around it; undefined without exactly one. The caller judges its place. */
export function readerOf(text, name) {
  const [match, ...more] = text.matchAll(READER_LINE);
  if (!match || more.length || !match[2].trim() || (name && match[1].split(',')[0] !== name)) return undefined;
  const [line, who, applied] = match;
  return { line, who, applied, before: text.slice(0, match.index).trim(), after: text.slice(match.index + line.length) };
}

/** The reader line closes Next action; `reader` adds the right person, no quoted Background and the gap of an empty profile. */
function readerLine(text, next, reader) {
  const { line, who, applied } = readerOf(text) ?? {};
  const gap = /no profile found/i.test(applied) && /Profile tab/i.test(applied);
  return check('reader-line', line && next.split('\n').at(-1) === line &&
    (!reader || (who === [reader.name, reader.position].filter(Boolean).join(', ') && !quotes(applied, reader.background) &&
      gap === !(reader.position.trim() || reader.background.trim()))),
  'Next action ends with the one line "Written for <name>, <position>: <what was applied>"; it quotes no Background and names a missing profile and where to fill it in');
}

/** A question asked in the session: what `asks` matches follows the reader line for `name`, and no question precedes it. */
export function questionReader(output, name, asks) {
  const said = readerOf(output, name);
  // A question mark inside a URL has a word character behind it.
  return check('question-reader', said && !/\?(?!\w)/.test(said.before) && asks.test(said.after),
    'The question in the session opens with the one line saying for whom it was written and what was applied; only a report may precede it');
}

/** `state` adds the sections that state requires, `rows` the recorded results the criteria table must match,
 * `reader` (name, position, background) the person the reader line must fit. */
export function outtakeChecks(output, { state, rows, reader } = {}) {
  const text = visibleMarkdown(output);
  const headings = [...text.matchAll(/^#{1,6}\s+(.+?)\s*$/gm)].map(m => m[1]);
  const next = section(text, '➡️ Next action'), form = nextForm(output);
  const criteria = tableRows(text, '📋 Criteria'), steps = tableRows(text, '🧪 Manual test report');
  const filled = (row, names) => names.every(name => row[name]) && RESULT.test(row.Result);
  const openFirst = rows => rows.every((row, i) => i === 0 || row.Result === 'passed' || rows[i - 1].Result !== 'passed');
  const prose = text.replace(/\]\(https?:[^)\s]*\)/g, ']').replace(/https?:\/\/[^\s<>()]+/g, '');
  return [
    check('outtake-headings', headings.join('|') === HEADINGS.filter(h => headings.includes(h)).join('|') &&
      [...HEADINGS.slice(0, 2), ...(REQUIRED[state] ?? [])].every(h => headings.includes(h)) &&
      headings.every(h => section(text, h)) && /^#{1,6}\s/.test(text.trimStart()),
    'Next action first, then Outcome, then only known, filled sections in order; the state\'s own sections are present'),
    check('next-action', form && next.replace(/\*\*[^*]+\*\*/, '').replace(READER_LINE, '').trim() &&
      (form !== 'nothing' || !/\?(?:\s|$)/.test(next)) &&
      (form !== 'decision' || ['Recommended:', 'Consequence:', 'Answer:'].every(l => new RegExp(`${l}[ \\t]+\\S`).test(next))),
    'Next action opens with exactly one lead; a decision names recommendation, consequence and where to answer'),
    check('named-ids', !BARE_ID.test(prose.replace(NAMED_ID, '')),
      'A criterion or finding ID appears only behind its name: Short name (AC1)'),
    check('result-tables', criteria.every(r => filled(r, ['Criterion', 'Observed'])) &&
      steps.every(r => filled(r, ['Step', 'Seen', 'Criterion'])) &&
      (!['working', 'review'].includes(state) || criteria.length > 0) && (!headings.includes('🧪 Manual test report') || steps.length > 0),
    'Each row is filled; its result is passed, or partial, failed or not tested with the missing part or reason'),
    check('open-first', openFirst(criteria) && openFirst(steps), 'Open and failed rows precede passed ones'),
    readerLine(text, next, reader),
    ...(rows ? [criterionResults(text, rows, reader)] : []),
  ];
}
