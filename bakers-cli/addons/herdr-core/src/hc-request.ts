/**
 * Runs `hc <args>` with optional stdin; resolves with stdout, rejects on a
 * non-zero exit or once `signal` aborts.
 */
export type HcExec = (
  args: string[],
  input?: string,
  signal?: AbortSignal,
) => Promise<string>;

/** An error herdr-core answered; `kind` is its stable name for it. */
export class HcRequestError extends Error {
  constructor(
    method: string,
    readonly kind: string,
    message: string,
  ) {
    super(`hc ${method} failed (${kind}): ${message}`);
    this.name = 'HcRequestError';
  }
}

/**
 * One JSON-RPC request over `hc connect`. hc answers an error with exit 0, so
 * the reply decides.
 */
export async function hcRequest(
  hc: HcExec,
  method: string,
  params: object,
  signal?: AbortSignal,
): Promise<unknown> {
  const reply = JSON.parse(
    await hc(
      ['connect', '--json'],
      `${JSON.stringify({ jsonrpc: '2.0', id: 1, method, params })}\n`,
      signal,
    ),
  ) as {
    result?: unknown;
    error?: { message?: string; data?: { kind?: string } };
  };
  if (reply.error)
    throw new HcRequestError(
      method,
      reply.error.data?.kind ?? 'error',
      reply.error.message ?? 'no message',
    );
  return reply.result;
}
