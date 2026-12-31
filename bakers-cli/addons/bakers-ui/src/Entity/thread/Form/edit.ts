// The "Edit thread" popup as two declarations over the form kernel: the agent
// reads the context only at the start, so a started thread has a title alone.
import { declareForm, type FormState } from '../../../Form/index.js';

export type { FieldDecl, Intent } from '../../../Form/index.js';

import type { ThreadChanges, ThreadDetail } from '../Data/threads.js';
import { CONTEXT_ROWS } from './create.js';

interface FormValues {
  title: string;
  context: string;
}

export type ThreadEditState = FormState<FormValues>;

const toObject = (v: FormValues): FormValues => ({
  title: v.title.trim(),
  context: v.context.trim(),
});

const NEW_THREAD = declareForm<FormValues, object, FormValues>({
  fields: (f) => [
    f.text('title', 'Title'),
    f.text('context', 'Context', { maxRows: CONTEXT_ROWS }),
  ],
  toObject,
});

const STARTED_THREAD = declareForm<FormValues, object, FormValues>({
  fields: (f) => [f.text('title', 'Title')],
  toObject,
});

/** The form for a thread in this state. */
export const threadEditForm = ({ state }: ThreadDetail) =>
  state === 'new' ? NEW_THREAD : STARTED_THREAD;

/** What was changed, so an untouched value is not written. */
export const threadChanges = (
  thread: ThreadDetail,
  { title, context }: FormValues,
): ThreadChanges => ({
  ...(title === thread.title ? {} : { title }),
  ...(context === thread.context ? {} : { context }),
});
