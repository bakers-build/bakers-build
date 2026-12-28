// The "New thread" popup as a declaration over the form kernel: a title and
// nothing else, since a thread always runs on the current runner. No I/O here.
import { declareForm, type FormState } from '../../../Form/index.js';

export { keyToIntent } from '../../../Form/index.js';

interface ThreadCreateValues {
  title: string;
}

export const THREAD_CREATE_FORM = declareForm<
  ThreadCreateValues,
  Record<string, never>,
  ThreadCreateValues
>({
  fields: (f) => [f.text('title', 'Title')],
  toObject: (v) => ({ title: v.title.trim() }),
});

export type ThreadCreateState = FormState<ThreadCreateValues>;

const MAX_TITLE = 255;

/** Why the site would refuse this title, or undefined. */
export function titleProblem(title: string): string | undefined {
  // Characters, as the site counts them, not UTF-16 units.
  const length = [...title.trim()].length;
  if (length === 0) return 'Enter a title.';
  return length > MAX_TITLE
    ? `The title has ${length} characters; at most ${MAX_TITLE} are allowed.`
    : undefined;
}
