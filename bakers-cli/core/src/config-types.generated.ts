// Generated from core/schema/*.schema.json by core/scripts/schema-types.mjs.
// Do not edit: change the schema and run `node core/scripts/schema-types.mjs`.

/** A project's committed conductor configuration: .bakers/project.config.js and its variants .bakers/project.<name>.config.js. */
export interface ProjectConfig {
  /** Configuration schema version. */
  schema_version?: 1;
  /** The bakers.build project this repository belongs to. */
  project: {
    /** Project name on the server; BAKERS_PROJECT overrides it. */
    name: string;
    /** Team workspace the project belongs to. */
    workspace?: string;
  };
  permissions?: {
    mode?: "sandbox" | "system" | "yolo";
    sandbox?: {
      deny_read?: Array<string>;
      allow_write?: Array<string>;
      trusted_commands?: Array<string>;
    };
  };
  /** Addons this project uses. */
  addons?: Array<string | {
    use: string;
    alias?: string;
    /** The addon's options. */
    with?: unknown;
    priority?: (...args: never[]) => unknown;
  }>;
  /** Explicit server slot; wins over an addon's. */
  server?: { kind: string; [key: string]: unknown } | {
    use: string;
    export?: string;
    /** Options passed to the factory. */
    with?: unknown;
  };
  /** Explicit executor slot; the machine's wins over it. */
  executor?: { kind: string; [key: string]: unknown } | {
    use: string;
    export?: string;
    /** Options passed to the factory. */
    with?: unknown;
  };
  /** Explicit worktree slot; wins over an addon's. */
  worktree?: { kind: string; [key: string]: unknown } | {
    use: string;
    export?: string;
    /** Options passed to the factory. */
    with?: unknown;
  };
  /** States this conductor serves; empty or absent serves all. */
  states?: Array<string>;
  /** Agent prompt; placeholders {identifier}, {state}, {run_uuid}, {ticket_uuid}. */
  prompt?: string;
  /** Poll interval in milliseconds. Default 5000. */
  poll_interval_ms?: number;
  /** Run lease in seconds. Default 300. */
  lease_seconds?: number;
  /** Restart the foreground conductor when a config file changes. Default true. */
  restart_on_change?: boolean;
  /** Upload transcripts where the server allows it. Default true. */
  capture_logs?: boolean;
  /** Areas the code_changes tool counts a ticket's changed code in: a name and its Git pathspecs (glob mode, relative to the repository root). The first matching area wins. generated adds to the known lock files and is checked first; other holds the rest. Without it every top-level folder is an area. */
  code_areas?: {
    [key: string]: Array<string>;
  };
  /** Accounts testers and agents can log in as, by name. Each logs in through the hooks.links entry named by authenticate. */
  test_accounts?: {
    [key: string]: {
      label: string;
      /** Key of the hooks.links entry that logs in; it has a test_account arg and no other required arg. */
      authenticate: string;
      /** What the account should meet: denied or read-only. */
      expect?: "denied" | "read-only";
      /** A free trait name such as unconfirmed; a label only, the project sets the state up. */
      state?: string;
    };
  };
  /** Shell commands the conductor runs in a ticket's worktree. */
  hooks?: {
    after_create?: string;
    before_run?: string;
    after_run?: string;
    after_done?: string;
    on_freeze?: string;
    on_resume?: string;
    /** Command, or commands by profile, offered to runs as provision_up(profile?). A profile is a command, or { command, description } to tell the agent what it does. */
    provision_up?: string | {
      [key: string]: string | {
        command: string;
        /** One line for the agent, listed in the provision_up tool description: what the profile brings up and when to use it. */
        description?: string;
      };
    };
    /** Commands by key, offered to runs as provision_exec(key, args). A string is a fixed command that takes no arguments; { command, args: true } also passes the run's arguments as argv after --, never through a shell; an optional description tells the agent what the key does. */
    provision_exec?: {
      [key: string]: string | {
        command: string;
        /** Pass the run's arguments to the command. */
        args?: boolean;
        /** One line for the agent, listed in the provision_exec tool description: what the key runs and which args it takes. */
        description?: string;
      };
    };
    /** Commands by key, offered to runs as link(key, args) and to ticket members as entry points. The command prints the URL as its last http(s) line; args reach it as BAKERS_LINK_<NAME> env variables, never argv. */
    links?: {
      [key: string]: {
        command: string;
        /** One line for the agent and the ticket form: what the link opens. */
        description: string;
        /** The URL grants access (such as a one-time login); never copy it into comments or ticket links. */
        secret?: boolean;
        args?: {
          [key: string]: {
            description?: string;
            /** Allowed values, each with its display label. Without it the arg is free text of at most 2048 characters. */
            enum?: {
              [key: string]: string;
            };
            pattern?: string;
            optional?: boolean;
            /** The arg takes a key of test_accounts; they become its allowed values. Excludes enum. */
            test_account?: boolean;
          };
        };
      };
    };
  };
  /** Agent plugin marketplaces every run of this project installs. */
  marketplaces?: Array<{
    /** a remote Git URL (https, ssh or git@) */
    url: string;
    /** Branch or tag. */
    ref: string;
    /** Plugins to install from this marketplace, at least one. */
    plugins: Array<string>;
  }>;
  /** Function choosing the agent for a ticket; replaces the shipped selection. */
  select_agent?: (...args: never[]) => unknown;
  runtime?: {
    /** Your container image, used for every agent and never built. Default: the shipped image, built on first use. */
    image?: string;
    /** Run clones borrow the parent repository's objects (git clone --shared) instead of copying them, for every workspace addon. Faster and smaller, but never prune or repack the parent with -d while a run is open. */
    shared?: boolean;
    /** Appended to every run's prompt on this runtime: what a run may or may not do there, e.g. whether it may install software. Default: the runtime's own text; the host's is "Not isolated: touch no file outside the worktree. Install only the project's own dependencies, inside the worktree or its containers.", the isolating runtimes have none. An empty string adds nothing. */
    prompt?: string;
    /** Network access of every run on an isolating runtime that reads it. Machine and project lists are unioned, never replaced. A blocked host outside ignore is logged once per run with the fix; the run goes on. */
    network?: {
      /** Hosts the run may reach, exact or *.suffix. */
      allow?: Array<string>;
      /** Hosts that stay blocked without failing the run, e.g. one.one.one.one (DDEV's internet check); exact or *.suffix. */
      ignore?: Array<string>;
    };
    /** Machine runtime aliases this project may use; absent allows all. */
    enabled?: Array<string>;
    /** Runtime alias for tickets no label or machine route places. */
    default?: string;
    /** removed: set runtime.<alias>.locked per runtime */
    read_only?: unknown;
    /** Kits every ticket VM of this project gets beside the machine's (runtime-sbx, runtime-microsandbox): a kit of its own in the folder kits/ beside this config, else one a listed addon offers, else a bundled one (ddev, node). Needs no machine allow. */
    kits?: {
      [key: string]: {
        [key: string]: string;
      };
    };
    [key: string]: unknown;
  };
  /** Agent slot keys for every agent addon; a value applies only for a key in the machine's agents.allow. */
  agents?: {
    /** Extra command-line arguments appended to the agent launch, each shell-quoted. */
    args?: Array<string>;
    /** Model the agent runs. */
    model?: string;
    /** Reasoning effort the agent runs at. */
    effort?: string;
    /** Permission mode: how strictly a run starts; see the addon's Security section. */
    permissions?: "sandbox" | "system" | "yolo" | "custom";
    /** Sandbox lists; only valid with `permissions: 'sandbox'`. Each key set replaces its default; lists are not merged. */
    sandbox?: {
      /** Commands that run outside the sandbox. */
      trusted_commands?: Array<string>;
      /** Paths the agent may not read. */
      deny_read?: Array<string>;
      /** Paths the agent may write besides the worktree and the temporary directory. */
      allow_write?: Array<string>;
      /** Hosts the agent may reach; `*` allows every host. */
      network?: Array<string>;
      /** MCP servers of a sandboxed run, in the agent's own shape; the `bakers` server is always added. */
      mcp_servers?: {
        [key: string]: unknown;
      };
    };
    /** The agent's own permission configuration; required with, and only valid with, `permissions: 'custom'`. */
    config?: {
      [key: string]: unknown;
    };
    /** Ticket environment variable names (`*` globs) removed from the run environment; replaces the default list. */
    env_deny?: Array<string>;
  };
}

/** This machine's private configuration: ~/.bakers/machine.config.js. */
export interface MachineConfig {
  /** Configuration schema version. */
  schema_version?: 1;
  /** Host key; bakers init writes a UUID. */
  machine_id: string;
  /** Display name for people. */
  label: string;
  /** Public SSH or HTTPS connection address; null clears it at the next conductor start. */
  connection_url?: string | null;
  /** Selection policy for the agents the addons contribute, and the agent slot keys every agent addon reads. */
  agents?: {
    /** Extra command-line arguments appended to the agent launch, each shell-quoted. */
    args?: Array<string>;
    /** Model the agent runs. */
    model?: string;
    /** Reasoning effort the agent runs at. */
    effort?: string;
    /** Permission mode: how strictly a run starts; see the addon's Security section. */
    permissions?: "sandbox" | "system" | "yolo" | "custom";
    /** Sandbox lists; only valid with `permissions: 'sandbox'`. Each key set replaces its default; lists are not merged. */
    sandbox?: {
      /** Commands that run outside the sandbox. */
      trusted_commands?: Array<string>;
      /** Paths the agent may not read. */
      deny_read?: Array<string>;
      /** Paths the agent may write besides the worktree and the temporary directory. */
      allow_write?: Array<string>;
      /** Hosts the agent may reach; `*` allows every host. */
      network?: Array<string>;
      /** MCP servers of a sandboxed run, in the agent's own shape; the `bakers` server is always added. */
      mcp_servers?: {
        [key: string]: unknown;
      };
    };
    /** The agent's own permission configuration; required with, and only valid with, `permissions: 'custom'`. */
    config?: {
      [key: string]: unknown;
    };
    /** Ticket environment variable names (`*` globs) removed from the run environment; replaces the default list. */
    env_deny?: Array<string>;
    /** Agent slot keys the project's agents block may set; absent: none. */
    allow?: Array<"args" | "model" | "effort" | "permissions" | "sandbox" | "config" | "env_deny">;
    /** Extra agent variants built from installed harnesses. */
    catalog?: Array<{
      harness: string;
      alias?: string;
      /** The harness options. */
      with?: unknown;
    }>;
    enabled?: Array<string>;
    disabled?: Array<string>;
    /** Named routes from states (or *) to aliases; routes.default is the automatic one. */
    routes?: {
      [key: string]: {
        [key: string]: string;
      };
    };
    /** Function (aliases, ticket) => alias replacing the default agent order. */
    select?: (...args: never[]) => unknown;
  };
  /** Where agent runs start, chosen per ticket. Absent: the addon runtime, else the host (system). Also the runtime slot keys every runtime addon reads. */
  runtime?: {
    /** Your container image, used for every agent and never built. Default: the shipped image, built on first use. */
    image?: string;
    /** Run clones borrow the parent repository's objects (git clone --shared) instead of copying them, for every workspace addon. Faster and smaller, but never prune or repack the parent with -d while a run is open. */
    shared?: boolean;
    /** Appended to every run's prompt on this runtime: what a run may or may not do there, e.g. whether it may install software. Default: the runtime's own text; the host's is "Not isolated: touch no file outside the worktree. Install only the project's own dependencies, inside the worktree or its containers.", the isolating runtimes have none. An empty string adds nothing. */
    prompt?: string;
    /** Network access of every run on an isolating runtime that reads it. Machine and project lists are unioned, never replaced. A blocked host outside ignore is logged once per run with the fix; the run goes on. */
    network?: {
      /** Hosts the run may reach, exact or *.suffix. */
      allow?: Array<string>;
      /** Hosts that stay blocked without failing the run, e.g. one.one.one.one (DDEV's internet check); exact or *.suffix. */
      ignore?: Array<string>;
    };
    /** Runtime slot keys the project's runtime block may set; absent: none. */
    allow?: Array<"image" | "shared" | "prompt" | "network">;
    /** Runtime entries; the alias system is the host and always present. */
    catalog?: Array<{
      alias: string;
      use: string;
      /** The runtime addon's options. */
      with?: unknown;
    }>;
    /** Named routes from states (or *) to aliases; routes.default is the automatic one. */
    routes?: {
      [key: string]: {
        [key: string]: string;
      };
    };
    /** Function (aliases, ticket) => alias replacing the default runtime order. */
    select?: (...args: never[]) => unknown;
    /** Let a runtime:<alias> label choose a runtime that does not isolate. Default false. */
    allow_unsandboxed?: boolean;
    /** Removed: ignored with a load warning. Commands run where their runtime places them. */
    placement?: {
      [key: string]: "host";
    };
  };
  /** Addons this machine uses. */
  addons?: Array<string | {
    use: string;
    alias?: string;
    /** The addon's options. */
    with?: unknown;
    priority?: (...args: never[]) => unknown;
  }>;
  /** Share local preview links through bakers ports. Default false. */
  tunnel?: boolean;
  permissions?: {
    mode?: "sandbox" | "system" | "yolo";
    sandbox?: {
      deny_read?: Array<string>;
      allow_write?: Array<string>;
      trusted_commands?: Array<string>;
    };
  };
  /** This machine's executor; overrides every project's. */
  executor?: { kind: string; [key: string]: unknown } | {
    use: string;
    export?: string;
    /** Options passed to the factory. */
    with?: unknown;
  };
}

/** A connection to a bakers.build server: ~/.bakers/connections/<id>.js, or a project's .bakers/connection.config.js. dropsh reads the same file. */
export interface ConnectionConfig {
  /** Configuration schema version. */
  schema_version?: 1;
  site: {
    /** The server's absolute HTTP(S) URL. */
    base_url: string;
    /** JSON:API path prefix. Default /jsonapi. */
    jsonapi_prefix?: string;
  };
  /** Workspace bakers ui starts focused on. */
  workspace_id?: string;
  /** dropsh plugins: { plugin, export?, with?, options? }, or constructed plugins. */
  plugins?: Array<unknown | {
    [key: string]: unknown;
  }>;
  /** Conductor server slot for this connection; a project server slot or server addon wins. Default @bakers-build/addon-remote-drupal. */
  server?: { kind: string; [key: string]: unknown } | {
    use: string;
    export?: string;
    /** Options passed to the factory. */
    with?: unknown;
  };
  /** Connection addons, such as auth providers. */
  addons?: Array<string | {
    use: string;
    alias?: string;
    /** The addon's options. */
    with?: unknown;
    priority?: (...args: never[]) => unknown;
  }>;
}
