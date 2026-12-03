import type { VNode } from '@opentui/core';
import { actionItem } from '../../../Component/footer-actions/index.js';
import { serverMessage } from '../../../lib/jsonapi-error.js';
import { siteTools } from '../../../lib/site-tools.js';
import { columnNode } from '../../../lib/vnode.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import { AsyncModalScreen } from '../../../Screen/async-modal-screen.js';
import type { ModalChrome } from '../../../Screen/modal-screen.js';
import type { ScreenAction, ScreenContext } from '../../../Screen/screen.js';
import {
  CONDUCTOR_EDIT_REGION,
  conductorEditFormTree,
} from '../Component/edit-form/index.js';
import {
  type ConductorDetail,
  forgetConductorDetail,
  readConductorDetail,
} from '../Data/detail.js';
import {
  CONDUCTOR_EDIT_FORM,
  CONDUCTOR_EDIT_OPTIONS,
  type ConductorEditState,
  initialConductorEdit,
} from '../Form/edit.js';
import { keyToIntent } from '../Form/keys.js';

/**
 * `e` on a conductor's Overview: the owner edits it, with the ticket edit
 * form's keys. Save calls `bakers_conductor_update` and closes; the site's
 * refusal stays in the form.
 */
export class ConductorEditFormScreen extends AsyncModalScreen<ConductorDetail> {
  static readonly route = {
    id: 'conductor.edit',
    path: '/conductors/:conductorId/edit',
    parent: 'conductor.overview',
    presentation: 'modal',
  } satisfies RouteMetadata;
  readonly id = ConductorEditFormScreen.route.id;
  private form: ConductorEditState | undefined;
  private action: ScreenAction | undefined;
  private message = '';
  private submitting = false;

  protected load(context: ScreenContext): Promise<ConductorDetail> {
    const id = context.params?.conductorId ?? '';
    forgetConductorDetail(context, id); // the form shows the current server value
    return readConductorDetail(context, id);
  }

  protected override didLoad(detail: ConductorDetail): void {
    this.form = initialConductorEdit(detail);
  }

  protected renderLoading(): string[] {
    return ['Loading conductor…'];
  }

  protected renderReady(): VNode {
    if (!this.form) return columnNode(CONDUCTOR_EDIT_REGION);
    return conductorEditFormTree(this.form, this.message);
  }

  takeAction(): ScreenAction | undefined {
    const action = this.action;
    this.action = undefined;
    return action;
  }

  private submit(context: ScreenContext, form: ConductorEditState): void {
    if (this.submitting) return;
    this.submitting = true;
    this.message = '';
    const result = { type: 'conductor-updated' as const };
    void Promise.resolve()
      .then(() =>
        siteTools(context.services)(
          'bakers_conductor_update',
          CONDUCTOR_EDIT_FORM.toObject(form, CONDUCTOR_EDIT_OPTIONS),
        ),
      )
      .then(() => {
        if (context.back) context.back(result);
        else this.action = { type: 'back', result };
      })
      .catch((caught: unknown) => {
        this.message = serverMessage(caught);
      })
      .finally(() => {
        this.submitting = false;
        if (context.isActive()) context.requestDraw();
      });
  }

  override handleInput(input: string, context: ScreenContext): boolean {
    if (super.handleInput(input, context)) return true;
    if (!this.form) return false;
    const intent = keyToIntent(
      input,
      CONDUCTOR_EDIT_FORM.activeField(this.form),
      {
        fieldCount: CONDUCTOR_EDIT_FORM.fields.length,
      },
    );
    if (!intent) return true;
    if (intent.kind === 'cancel') this.action = { type: 'back' };
    else if (intent.kind === 'submit') this.submit(context, this.form);
    else
      this.form = CONDUCTOR_EDIT_FORM.apply(
        this.form,
        CONDUCTOR_EDIT_OPTIONS,
        intent,
      );
    context.requestDraw();
    return true;
  }

  /** Closing drops the form, so the next open prefills from a fresh read. */
  override leave(): void {
    this.reset();
    super.leave();
  }

  override reset(): void {
    this.form = undefined;
    this.action = undefined;
    this.message = '';
    this.submitting = false;
    super.reset();
  }

  protected modalChrome(): ModalChrome {
    return { title: '✎ Edit conductor', meta: this.readyValue?.label ?? '' };
  }

  protected override actions() {
    return [
      actionItem('edit-field', '↑↓', 'field'),
      actionItem('edit-change', '←→', 'change'),
      actionItem('edit-save', 'Ctrl+S', 'save'),
      actionItem('edit-esc', 'Esc', 'close'),
    ];
  }
}
