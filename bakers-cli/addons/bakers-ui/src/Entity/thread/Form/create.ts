// The "New thread" popup as a declaration over the form kernel. It has no runner
// field, since a thread always runs on the current one. No I/O here.
import {
  declareForm,
  type FormState,
  type Option,
} from '../../../Form/index.js';
import type { ThreadCreateValues } from '../Data/threads.js';

export { keyToIntent } from '../../../Form/index.js';

interface FormValues {
  title: string;
  context: string;
  /** `no` or `yes`: the form kernel has no toggle. */
  worktree: string | null;
  labels: ReadonlySet<string>;
}

export interface ThreadCreateOptions {
  worktree: Option[];
  /** The option id is the label's name: the site takes names, not ids. */
  labels: Option[];
  /** Why the labels could not be read. */
  labelError?: string | undefined;
}

/** The options before, or without, a label read. */
export const THREAD_CREATE_OPTIONS: ThreadCreateOptions = {
  worktree: [
    { id: 'no', label: 'no' },
    { id: 'yes', label: 'yes' },
  ],
  labels: [],
};

/** The rows a context shows at once. */
export const CONTEXT_ROWS = 6;

export const THREAD_CREATE_FORM = declareForm<
  FormValues,
  ThreadCreateOptions,
  ThreadCreateValues
>({
  // Labels come last, because their list grows.
  fields: (f) => [
    f.text('title', 'Title'),
    f.text('context', 'Context', { maxRows: CONTEXT_ROWS }),
    f.select('worktree', 'Worktree', { from: 'worktree' }),
    f.multi('labels', 'Labels', { from: 'labels' }),
  ],
  toObject: (v) => ({
    title: v.title.trim(),
    context: v.context.trim(),
    labels: [...v.labels],
    worktree: v.worktree === 'yes',
  }),
});

export type ThreadCreateState = FormState<FormValues>;

const MAX_TITLE = 255;
const MAX_CONTEXT = 8000;

/** Why the site would refuse this title, or undefined. */
export function titleProblem(title: string): string | undefined {
  // Characters, as the site counts them, not UTF-16 units.
  const length = [...title.trim()].length;
  if (length === 0) return 'Enter a title.';
  return length > MAX_TITLE
    ? `The title has ${length} characters; at most ${MAX_TITLE} are allowed.`
    : undefined;
}

/** Why the site would refuse this context, or undefined. */
export function contextProblem(context: string): string | undefined {
  const { length } = [...context.trim()];
  return length > MAX_CONTEXT
    ? `The context has ${length} characters; at most ${MAX_CONTEXT} are allowed.`
    : undefined;
}
