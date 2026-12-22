// BB-540 — the My work PARENT-FILTER picker as a one-field modal screen over
// the BB-236 kernel, mirroring the BB-284 `ParentFilterScreen` but for the
// no-project case: the candidate read is NOT project-scoped (see
// `my-work-parent-source.ts`), so the screen requires NO project context.
// Everything else is the project-scoped picker's.

import type { RouteMetadata } from '../../../Routing/route.js';
import type { ModalChrome } from '../../../Screen/modal-screen.js';
import type { ScreenContext } from '../../../Screen/screen.js';
import type { OptionSources } from '../../../Widget/option-source.js';
import { myWorkParentOptionSource } from '../Form/my-work-parent-source.js';
import { ParentFilterScreen } from './parent-filter-form.js';

export class MyWorkParentFilterScreen extends ParentFilterScreen {
  static override readonly route = {
    id: 'my.work.parent-filter',
    path: '/work/parent',
    parent: 'my.work',
    presentation: 'modal',
  } satisfies RouteMetadata;
  override readonly id: string = MyWorkParentFilterScreen.route.id;

  protected override optionSources(context: ScreenContext): OptionSources {
    if (!context.services)
      throw new Error('My work parent filter requires services context');
    return { parent: myWorkParentOptionSource(context.services.client) };
  }

  protected override modalChrome(_context: ScreenContext): ModalChrome {
    return { title: '⚡ Filter by parent' };
  }
}
