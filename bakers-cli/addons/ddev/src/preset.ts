// The ddev addon on the conductor surface: agent tools for the run's own
// DDEV project (the worktree is its approot). Listed in a conductor's
// `addons[]`, the conductor serves them through its MCP server. All are
// command tools: the worktree's runtime decides where `ddev` runs. Which ones
// a run gets follows where its runtime runs the environment.

const onHost =
  "DDEV runs on the host, outside this run: it is reached only through these tools and the project's `provision_exec` keys.";

export const tools = {
  contract: 1 as const,
  tools: {
    ddev_status: {
      description: `Summary of this worktree's DDEV project: status, primary URL, services. ${onHost}`,
      kind: 'command' as const,
      environment: 'host' as const,
    },
    ddev_start: {
      description: `Start this worktree's DDEV project (up to 10 minutes). ${onHost}`,
      kind: 'command' as const,
      environment: 'host' as const,
    },
    ddev: {
      description:
        "Run `ddev` with these arguments in this worktree's project, e.g. `['drush', 'cr']` or `['exec', '-s', 'db', 'mysql', '-e', 'SELECT 1']`. The project environment runs inside this run, so everything ddev may do is allowed: start, stop, exec, drush, logs and the rest. Arguments pass as separate argv entries, never through a shell. Returns the exit code and the output tail; waits up to 30 minutes.",
      kind: 'command' as const,
      environment: 'run' as const,
      input: {
        type: 'object' as const,
        required: ['args'],
        properties: {
          args: {
            type: 'array' as const,
            items: { type: 'string' as const },
            description: 'The arguments after `ddev`.',
          },
        },
      },
    },
  },
  handlers: () => import('./tools.js').then((m) => m.ddevTools()),
};
