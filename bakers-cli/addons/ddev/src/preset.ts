// The ddev addon on the conductor surface: agent tools for the run's own
// DDEV project (the worktree is its approot). Listed in a conductor's
// `addons[]`, the conductor serves them through its MCP server. Both are
// command tools: the worktree's runtime decides where `ddev` runs.

export const tools = {
  contract: 1 as const,
  tools: {
    ddev_status: {
      description:
        "Summary of this worktree's DDEV project: status, primary URL, services.",
      kind: 'command' as const,
    },
    ddev_start: {
      description: "Start this worktree's DDEV project (up to 10 minutes).",
      kind: 'command' as const,
    },
  },
  handlers: () => import('./tools.js').then((m) => m.ddevTools()),
};
