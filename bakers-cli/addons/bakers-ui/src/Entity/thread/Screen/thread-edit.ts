import type { VNode } from '@opentui/core';
import { actionItem } from '../../../Component/footer-actions/index.js';
import { serverMessage } from '../../../lib/jsonapi-error.js';
import { columnNode } from '../../../lib/vnode.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import { AsyncModalScreen } from '../../../Screen/async-modal-screen.js';
import type { ModalChrome } from '../../../Screen/modal-screen.js';
import type { ScreenAction, ScreenContext } from '../../../Screen/screen.js';
import { threadEditFormTree } from '../Component/create-form/index.js';
import {
  readThread,
  type ThreadDetail,
  updateThread,
} from '../Data/threads.js';
import { contextProblem, keyToIntent, titleProblem } from '../Form/create.js';
import {
  type Intent,
  type ThreadEditState,
  threadChanges,
  threadEditForm,
} from '../Form/edit.js';

/** `e` on a thread: its title, and its context while the thread is new. */
export class ThreadEditScreen extends AsyncModalScreen<ThreadDetail> {
  static readonly route = {
    id: 'thread.edit',
    path: '/projects/:projectId/threads/:threadId/edit',
    parent: 'thread.detail',
    presentation: 'modal',
  } satisfies RouteMetadata;
  readonly id = ThreadEditScreen.route.id;
  private form: ThreadEditState | undefined;
  private action: ScreenAction | undefined;
  private message = '';
  private submitting = false;

  protected load(context: ScreenContext): Promise<ThreadDetail> {
    return readThread(context.services, context.params?.threadId ?? '');
  }

  protected override didLoad(thread: ThreadDetail): void {
    const { title, context } = thread;
    this.form = threadEditForm(thread).initial({}, { title, context });
  }

  protected renderLoading(): string[] {
    return ['Loading thread…'];
  }

  protected renderReady(thread: ThreadDetail): VNode {
    return this.form
      ? threadEditFormTree(
          threadEditForm(thread).fields,
          this.form,
          this.submitting ? 'Saving…' : this.message,
        )
      : columnNode('thread-edit-form');
  }

  takeAction(): ScreenAction | undefined {
    const action = this.action;
    this.action = undefined;
    return action;
  }

  private submit(
    context: ScreenContext,
    thread: ThreadDetail,
    state: ThreadEditState,
  ): void {
    const values = threadEditForm(thread).toObject(state, {});
    const changes = threadChanges(thread, values);
    this.message =
      titleProblem(values.title) ?? contextProblem(values.context) ?? '';
    if (this.message !== '') return;
    if (Object.keys(changes).length === 0) {
      this.action = { type: 'back' };
      return;
    }
    this.submitting = true;
    void updateThread(context.services, thread.id, changes)
      .then(() => {
        if (!context.isActive()) return;
        const result = { type: 'thread-moved' };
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
    // A pending write still lands; leaving now would let its result pop the
    // screen below as well.
    if (this.submitting) return true;
    if (super.handleInput(input, context)) return true;
    const { readyValue: thread, form: state } = this;
    if (input === 'escape') this.action = { type: 'back' };
    else if (thread && state) {
      const field = threadEditForm(thread).activeField(state);
      if (input === 'ctrl+s' || (input === 'enter' && field.id === 'title'))
        this.submit(context, thread, state);
      else this.apply(keyToIntent(input, field));
    }
    context.requestDraw();
    return true;
  }

  handlePaste(line: string, context: ScreenContext, block = line): boolean {
    const { readyValue: thread, form: state } = this;
    if (this.submitting || !thread || !state) return false;
    const { id } = threadEditForm(thread).activeField(state);
    this.apply({ kind: 'insert', text: id === 'context' ? block : line });
    context.requestDraw();
    return true;
  }

  private apply(intent: Intent | null): void {
    const { readyValue: thread, form: state } = this;
    if (intent && thread && state)
      this.form = threadEditForm(thread).apply(state, {}, intent);
  }

  /** Closing drops the entries, so the next open reads the thread again. */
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
    return { title: '✎ Edit thread' };
  }

  protected override actions() {
    return [
      ...(this.readyValue?.state === 'new'
        ? [actionItem('thread-edit-field', '↑↓', 'field')]
        : []),
      actionItem('thread-edit-save', 'Ctrl+S', 'save'),
      actionItem('thread-edit-esc', 'Esc', 'close'),
    ];
  }
}
