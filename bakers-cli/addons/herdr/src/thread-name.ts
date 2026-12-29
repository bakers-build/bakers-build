interface Thread {
  uuid: string;
  title: string;
}

/** Ends every thread terminal's name and finds it again; two threads may share a title. */
export function threadToken(uuid: string): string {
  return uuid.slice(0, 8);
}

/** `Thread: <title> · 1a2b3c4d`. */
export function threadName(thread: Thread): string {
  return `Thread: ${thread.title} · ${threadToken(thread.uuid)}`;
}

/** Whether `name` is the terminal of any thread. */
export function isAnyThreadName(name: unknown): boolean {
  return typeof name === 'string' && /^Thread: .* · [0-9a-f]{8}$/s.test(name);
}

/** Whether `name` is a terminal {@link threadName} named for this thread. */
export function isThreadName(name: unknown, uuid: string): boolean {
  return (
    typeof name === 'string' &&
    name.startsWith('Thread: ') &&
    name.endsWith(` · ${threadToken(uuid)}`)
  );
}
