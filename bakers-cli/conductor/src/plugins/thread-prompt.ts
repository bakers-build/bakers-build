/** How the prompt of every thread begins. */
export const THREAD_PROMPT_START =
  'This is a thread, a conversation with the person at this terminal.';

/**
 * Whether a session's raw JSON has a text that begins like a thread's prompt.
 * Threads and runs share folders, and a conversation must never become a run's
 * log. A quotation of the prompt inside another text does not count.
 * shortcut: a fresh session begun inside a thread (`/new`) lacks the prompt; tell it apart by session id once every agent can pin one.
 */
export function isThreadSession(json: string): boolean {
  return new RegExp(`(?<!\\\\)"${THREAD_PROMPT_START}`).test(json);
}
