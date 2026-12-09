// BAKERS-525 AC-4: a checkout with several runner configs for one project asks
// which one the overview's start or stop is meant for.
import type { VNode } from '@opentui/core';
import { actionItem } from '../../../Component/footer-actions/index.js';
import { columnNode, textNode } from '../../../lib/vnode.js';
import { defineContext } from '../../../Routing/context.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import { AsyncModalScreen } from '../../../Screen/async-modal-screen.js';
import type { ModalChrome } from '../../../Screen/modal-screen.js';
import type { ScreenAction, ScreenContext } from '../../../Screen/screen.js';
import type { CheckoutRunner } from '../Data/checkout-runners.js';

export interface RunnerVariantRequest {
  action: 'start' | 'stop';
  runners: CheckoutRunner[];
}

/** What the picker hands back to the screen that opened it. */
export interface RunnerVariantPicked {
  type: 'runner-variant-picked';
  action: 'start' | 'stop';
  stem: string;
}

export const runnerVariantRequestContext = defineContext<RunnerVariantRequest>(
  'runner-variant-request',
  'input',
);

export class RunnerVariantPickerScreen extends AsyncModalScreen<
  CheckoutRunner[]
> {
  static readonly route = {
    id: 'conductor.runner-variant-picker',
    path: '/runner/variant',
    presentation: 'modal',
    context: (_params, state, base) =>
      state
        ? base.set(runnerVariantRequestContext, state as RunnerVariantRequest)
        : base,
  } satisfies RouteMetadata;
  readonly id = RunnerVariantPickerScreen.route.id;
  private request: RunnerVariantRequest | undefined;
  private action: ScreenAction | undefined;
  private selected = 0;

  protected load(context: ScreenContext): Promise<CheckoutRunner[]> {
    this.request = context.contexts?.has(runnerVariantRequestContext)
      ? context.contexts.get(runnerVariantRequestContext)
      : undefined;
    return Promise.resolve(this.request?.runners ?? []);
  }

  protected renderLoading(): string[] {
    return ['Loading…'];
  }

  protected renderReady(runners: CheckoutRunner[]): VNode {
    return columnNode(
      'runner-variant-picker',
      ...runners.map((runner, index) =>
        textNode({
          id: `runner-variant-${runner.stem}`,
          content: `${index === this.selected ? '▸' : ' '} ${runner.stem}  ${runner.status}`,
          selected: index === this.selected,
        }),
      ),
    );
  }

  protected modalChrome(): ModalChrome {
    return {
      title: `Which runner to ${this.request?.action ?? 'start'}?`,
    };
  }

  protected override actions() {
    return [
      actionItem('runner-variant-rows', '↑↓', 'row'),
      actionItem(
        'runner-variant-enter',
        'Enter',
        this.request?.action ?? 'start',
      ),
    ];
  }

  takeAction(): ScreenAction | undefined {
    const action = this.action;
    this.action = undefined;
    return action;
  }

  override handleInput(input: string, context: ScreenContext): boolean {
    if (super.handleInput(input, context)) return true;
    const runners = this.readyValue ?? [];
    if (input === 'j' || input === 'down')
      this.selected = Math.min(this.selected + 1, runners.length - 1);
    else if (input === 'k' || input === 'up')
      this.selected = Math.max(this.selected - 1, 0);
    else if (input === 'enter') {
      const runner = runners[this.selected];
      if (!runner || !this.request) return false;
      const result: RunnerVariantPicked = {
        type: 'runner-variant-picked',
        action: this.request.action,
        stem: runner.stem,
      };
      if (context.back) context.back(result);
      else this.action = { type: 'back', result };
    } else return false;
    context.requestDraw();
    return true;
  }

  /** Each open is a new request: a ready screen would otherwise keep the last one. */
  override leave(): void {
    this.reset();
    super.leave();
  }

  override reset(): void {
    this.selected = 0;
    this.action = undefined;
    this.request = undefined;
    super.reset();
  }
}
