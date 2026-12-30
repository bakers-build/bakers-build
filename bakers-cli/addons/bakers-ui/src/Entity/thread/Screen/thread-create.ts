import type { VNode } from '@opentui/core';
import { actionItem } from '../../../Component/footer-actions/index.js';
import { serverMessage } from '../../../lib/jsonapi-error.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import { AsyncModalScreen } from '../../../Screen/async-modal-screen.js';
import type { ModalChrome } from '../../../Screen/modal-screen.js';
import type { ScreenAction, ScreenContext } from '../../../Screen/screen.js';
import { OwnerIdentity } from '../../conductor/Data/own-rows.js';
import { listTerms } from '../../term/Data/terms.js';
import { resolveWhoCandidate } from '../../user/Data/users.js';
import {
  threadCreateFormTree,
  threadCreateReasonTree,
} from '../Component/create-form/index.js';
import { createThread } from '../Data/threads.js';
import {
  contextProblem,
  keyToIntent,
  THREAD_CREATE_FORM,
  THREAD_CREATE_OPTIONS,
  type ThreadCreateOptions,
  type ThreadCreateState,
  titleProblem,
} from '../Form/create.js';
import { type CurrentRunners, readCurrentRunners } from './current-runner.js';
import type { ThreadCreatedResult } from './threads.js';

interface ThreadCreateData {
  target: CurrentRunners['target'];
  options: ThreadCreateOptions;
}

/**
 * `n` beside a list of threads: a title, and optionally a context, a worktree and
 * labels, creates and starts a thread on the current runner. Without a running one the popup only says why.
 */
export class ThreadCreateScreen extends AsyncModalScreen<ThreadCreateData> {
  static readonly route = {
    id: 'thread.create',
    path: '/projects/:projectId/threads/new',
    parent: 'project.threads',
    presentation: 'modal',
  } satisfies RouteMetadata;
  readonly id = ThreadCreateScreen.route.id;
  private readonly identity = new OwnerIdentity(resolveWhoCandidate);
  private form: ThreadCreateState = THREAD_CREATE_FORM.initial(
    THREAD_CREATE_OPTIONS,
  );
  private action: ScreenAction | undefined;
  private message = '';
  private submitting = false;

  protected async load(context: ScreenContext): Promise<ThreadCreateData> {
    const [{ target }, labels] = await Promise.all([
      readCurrentRunners(context, this.identity),
      context.services && listTerms(context.services.client, 'label'),
    ]);
    return {
      target,
      options: {
        ...THREAD_CREATE_OPTIONS,
        labels: (labels?.rows ?? []).map(({ label }) => ({ id: label, label })),
        labelError: labels?.error,
      },
    };
  }

  protected renderLoading(): string[] {
    return ['Loading runner and labels…'];
  }

  protected renderReady({ target, options }: ThreadCreateData): VNode {
    return 'reason' in target
      ? threadCreateReasonTree(target.reason)
      : threadCreateFormTree(
          this.form,
          options,
          target.label,
          this.submitting ? 'Creating…' : this.message,
        );
  }

  private get runner(): { id: string } | undefined {
    const target = this.readyValue?.target;
    return target && 'id' in target ? target : undefined;
  }

  private get options(): ThreadCreateOptions {
    return this.readyValue?.options ?? THREAD_CREATE_OPTIONS;
  }

  takeAction(): ScreenAction | undefined {
    const action = this.action;
    this.action = undefined;
    return action;
  }

  private submit(context: ScreenContext, runnerId: string): void {
    const values = THREAD_CREATE_FORM.toObject(this.form, this.options);
    this.message =
      titleProblem(values.title) ?? contextProblem(values.context) ?? '';
    if (this.message !== '') return;
    this.submitting = true;
    void createThread(
      context.services,
      runnerId,
      values,
      context.params?.ticketId,
    )
      .then((created) => {
        if (!context.isActive()) return;
        const result: ThreadCreatedResult = {
          type: 'thread-created',
          ...created,
        };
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
    // screen below as well, and a second press would create a second thread.
    if (this.submitting) return true;
    if (super.handleInput(input, context)) return true;
    const { runner } = this;
    const field = THREAD_CREATE_FORM.activeField(this.form);
    if (input === 'escape' || (input === 'enter' && this.readyValue && !runner))
      this.action = { type: 'back' };
    else if (
      runner &&
      (input === 'ctrl+s' || (input === 'enter' && field.id !== 'context'))
    )
      this.submit(context, runner.id);
    else if (runner) {
      const intent = keyToIntent(input, field);
      if (intent)
        this.form = THREAD_CREATE_FORM.apply(this.form, this.options, intent);
    }
    context.requestDraw();
    return true;
  }

  handlePaste(line: string, context: ScreenContext, block = line): boolean {
    if (this.submitting || !this.runner) return false;
    const { id } = THREAD_CREATE_FORM.activeField(this.form);
    this.form = THREAD_CREATE_FORM.apply(this.form, this.options, {
      kind: 'insert',
      text: id === 'context' ? block : line,
    });
    context.requestDraw();
    return true;
  }

  /** Closing drops the entries and the runner, so the next open reads again. */
  override leave(): void {
    this.reset();
    super.leave();
  }

  override reset(): void {
    this.identity.reset();
    this.form = THREAD_CREATE_FORM.initial(THREAD_CREATE_OPTIONS);
    this.action = undefined;
    this.message = '';
    this.submitting = false;
    super.reset();
  }

  protected modalChrome(): ModalChrome {
    return { title: '+ New thread' };
  }

  protected override actions() {
    return [
      ...(this.runner
        ? [
            actionItem('thread-field', '↑↓', 'field'),
            actionItem('thread-change', '←→', 'change'),
            actionItem('thread-select', 'Space', 'select'),
            THREAD_CREATE_FORM.activeField(this.form).id === 'context'
              ? actionItem('thread-save', 'Ctrl+S', 'create')
              : actionItem('thread-save', 'Enter', 'create'),
          ]
        : []),
      actionItem('thread-esc', 'Esc', 'close'),
    ];
  }
}
