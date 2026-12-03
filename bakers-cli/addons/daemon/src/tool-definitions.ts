// The daemon tools' definitions, apart from their handlers so the preset
// stays import-light (the handlers load lazily).

import type { ToolDefinition } from '@bakers-build/conductor/contract';

export const DAEMON_TOOL_DEFINITIONS: Record<string, ToolDefinition> = {
  daemon_install: {
    description:
      "Install and start this machine's bakers daemon, the user service that starts the conductors flagged autostart; returns the daemon status as JSON.",
  },
  daemon_uninstall: {
    description:
      "Stop and remove this machine's bakers daemon; running conductors keep running. Returns the daemon status as JSON.",
  },
  daemon_status: {
    description:
      "This machine's bakers daemon as JSON: installed, running, and the conductors it manages (autostart on).",
  },
};
