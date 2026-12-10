import { describe, expect, it } from 'vitest';
import {
  RunnerVariantPickerScreen,
  runnerVariantRequestContext,
} from '../../../../src/Entity/conductor/Screen/runner-variant-picker.js';
import { ContextBag } from '../../../../src/Routing/context.js';
import type { ScreenContext } from '../../../../src/Screen/screen.js';
import { renderTree } from '../../../render-tree.js';

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));

const runners = [
  { stem: 'conductor', status: 'never started' as const },
  { stem: 'review', status: 'offline' as const },
];

const context: ScreenContext = {
  sessionGeneration: 1,
  contexts: ContextBag.empty().set(runnerVariantRequestContext, {
    action: 'start',
    runners,
  }),
  requestDraw: () => {},
  isActive: () => true,
};

describe('runner variant picker', () => {
  it('lists every variant with its status', async () => {
    const screen = new RunnerVariantPickerScreen();
    screen.enter(context);
    await tick();
    const text = renderTree(screen.present(context).body).join('\n');
    expect(text).toContain('conductor');
    expect(text).toContain('never started');
    expect(text).toContain('review');
    expect(text).toContain('offline');
  });

  it('reopened with another request, it acts on the new one', async () => {
    const screen = new RunnerVariantPickerScreen();
    screen.enter(context);
    await tick();
    screen.handleInput('j', context);
    screen.leave();
    const stopContext: ScreenContext = {
      ...context,
      contexts: ContextBag.empty().set(runnerVariantRequestContext, {
        action: 'stop',
        runners,
      }),
    };
    screen.enter(stopContext);
    await tick();
    expect(screen.handleInput('enter', stopContext)).toBe(true);
    expect(screen.takeAction()).toEqual({
      type: 'back',
      result: {
        type: 'runner-variant-picked',
        action: 'stop',
        stem: 'conductor',
      },
    });
  });

  it('Enter on the second row returns its stem and the action', async () => {
    const screen = new RunnerVariantPickerScreen();
    screen.enter(context);
    await tick();
    expect(screen.handleInput('j', context)).toBe(true);
    expect(screen.handleInput('enter', context)).toBe(true);
    expect(screen.takeAction()).toEqual({
      type: 'back',
      result: {
        type: 'runner-variant-picked',
        action: 'start',
        stem: 'review',
      },
    });
  });
});
