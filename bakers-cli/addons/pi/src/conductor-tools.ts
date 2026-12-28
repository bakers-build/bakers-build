// Loaded by Pi with `-e` for a read-only run: Pi takes MCP servers from its own
// files or an extension, and such a run has no shell for `bakers conductor tools`.
interface PiApi {
  registerMcpServer(name: string, server: object): void;
}

export default function conductorTools(pi: PiApi): void {
  const url = process.env.BAKERS_CONDUCTOR_URL;
  if (!url) return;
  pi.registerMcpServer('bakers', {
    url,
    // biome-ignore lint/suspicious/noTemplateCurlyInString: Pi expands the reference itself.
    headers: { Authorization: 'Bearer ${BAKERS_CONDUCTOR_TOKEN}' },
    exposure: 'direct',
  });
}
