// BB-224 (Finding 6, decision 8): the fake workspace — formerly
// `@bakers-build/core`'s `plugins/workspace/fake.ts` — folded into the fake fixture
// addon next to its paired executor, retiring the addon's old
// `@bakers-build/core/plugins` import.
import type {
  BbWorkspace,
  ConductorFileConfig,
  EnsuredWorkspace,
  WorkspacePlugin,
  WorktreeTeardown,
} from '@bakers-build/conductor/contract';

type FakeInstructions = EnsuredWorkspace['instructions'];

export class FakeWorkspace implements BbWorkspace {
  /** `instructions: null` models a worktree without `WORKFLOW.md`; default: a loaded file. */
  constructor(
    private readonly opts: { instructions?: FakeInstructions } = {},
  ) {}

  async ensure(identifier: string, _title?: string): Promise<EnsuredWorkspace> {
    const instructions =
      this.opts.instructions === undefined
        ? { path: `/fake/${identifier}/WORKFLOW.md`, sha256: 'fake', text: '' }
        : this.opts.instructions;
    return { path: `/fake/${identifier}`, instructions, created: true };
  }

  async remove(
    _branch: string,
    _worktreePath?: string,
  ): Promise<WorktreeTeardown> {
    // Nothing on disk: the fake worktree is torn down as soon as it is asked to.
    return 'removed';
  }
}

export function fakeWorkspace(): WorkspacePlugin {
  const workspace = new FakeWorkspace();
  return {
    kind: 'worktree',
    id: 'fake',
    requiredModules: [],
    async createWorkspace(_config: ConductorFileConfig) {
      return workspace;
    },
  };
}
