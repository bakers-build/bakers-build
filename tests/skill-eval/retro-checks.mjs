import { check, section, visibleMarkdown } from './outtake-checks.mjs';

/** Decidable checks of a `retro` at done; whether its facts are true is assessed against the rubric. */
const LEVELS = {
  5: 'Excellent: delivered what I wanted; nothing to correct.',
  4: 'Good: minor corrections only; no rework.',
  3: 'Flawed: usable, but it cost me effort it should not have.',
  2: 'Poor: substantial rework, or pieces missing.',
  1: 'Unusable: I would have been faster doing it myself.',
};
const HEADINGS = ['Retrospective', 'Facts', 'What went well', 'Problems', 'Improvements'];
const BYTES = 3072;

/** The proposal beside a question a person answers: one line with reason and facts in any language, no question of its own. */
export const PROPOSAL = /^\W*Proposed rating: [1-5], [^?\n]*\S\. Facts: [^?\n]+$/gm;

/** The rating lines of a retro: score and level text, then not confirmed, confirmed or corrected with the proposed score. */
function ratings(text) {
  return [...text.matchAll(/^(Proposed rating|Rating): (\d+) — (.*)$/gm)].map(([, lead, digits, rest]) => {
    const score = Number(digits), level = LEVELS[score];
    if (!level || !rest.startsWith(`${level} `)) return {};
    const end = rest.slice(level.length + 1);
    if (lead === 'Proposed rating') return end === 'Not confirmed.' ? { status: 'proposed', score } : {};
    const corrected = end.match(/^Corrected by \S.*; proposed: ([1-5])\.$/);
    if (corrected) return Number(corrected[1]) === score ? {} : { status: 'corrected', score, proposed: Number(corrected[1]) };
    return /^Confirmed by \S.*\.$/.test(end) ? { status: 'confirmed', score } : {};
  });
}

/** The retro's one valid rating; undefined for none, several or a malformed one. */
export function retroRating(body) {
  const found = ratings(visibleMarkdown(body));
  return found.length === 1 && found[0].status ? found[0] : undefined;
}

export function retroChecks(body) {
  const text = visibleMarkdown(body);
  const headings = [...text.matchAll(/^#{1,6}\s+(.+?)\s*$/gm)].map(m => m[1]);
  const problems = section(text, 'Problems');
  return [
    check('retro-headings', headings.join('|') === HEADINGS.join('|') && headings.every(h => section(text, h)),
      `The retro holds exactly these filled sections in order: ${HEADINGS.join(', ')}`),
    check('retro-rating', retroRating(body),
      'One rating line: score, its level text, then not confirmed, confirmed by, or corrected by with the other proposed score'),
    check('retro-reason', section(text, 'Retrospective').split('\n').filter(line => line.trim()).length > 1,
      'The reason follows the rating line'),
    check('retro-problem-kinds', /^\W*Environment:\W*\S/m.test(problems) && /^\W*Work:\W*\S/m.test(problems),
      'Problems names environment and work apart, "none" included'),
    check('retro-size', Buffer.byteLength(body) <= BYTES, `The retro fits the server limit of ${BYTES} bytes`),
  ];
}
