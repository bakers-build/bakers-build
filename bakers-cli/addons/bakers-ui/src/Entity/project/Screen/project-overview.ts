import { dirname } from 'node:path';
import type { VNode } from '@opentui/core';
import { actionItem } from '../../../Component/footer-actions/index.js';
import {
  sectionRowNode,
  sectionRows,
} from '../../../Component/section-list/index.js';
import { workloadSummaryRows } from '../../../Component/workload-summary/index.js';
import { columnNode } from '../../../lib/vnode.js';
import { waitUntil } from '../../../lib/wait.js';
import type { RouteMetadata } from '../../../Routing/route.js';
import { AsyncScreen } from '../../../Screen/async-screen.js';
import type { FullScreenChrome } from '../../../Screen/full-screen.js';
import { runRowAction } from '../../../Screen/row-action.js';
import type { ScreenAction, ScreenContext } from '../../../Screen/screen.js';
import {
  type CheckoutRunner,
  readCheckoutRunners,
} from '../../conductor/Data/checkout-runners.js';
import { createConductorProcessHost } from '../../conductor/Data/process.js';
import {
  type RunnerVariantPicked,
  RunnerVariantPickerScreen,
  type RunnerVariantRequest,
} from '../../conductor/Screen/runner-variant-picker.js';
import {
  loadProjectWorkload,
  type ProjectWorkContext,
  type ProjectWorkloadResult,
} from '../Data/workload.js';

const contextLines = (project: ProjectWorkContext): string[] => [
  ...(project.key ? [`Identifier prefix: ${project.key}`] : []),
  ...(project.group ? [`Group: ${project.group}`] : []),
  ...(project.teams.length > 0 ? [`Teams: ${project.teams.join(', ')}`] : []),
  ...(project.repository ? [`Repository: ${project.repository}`] : []),
];

/** How long a start without a record waits for the runner to register: the process host's budget. */
const REGISTER_WAIT = { attempts: 11, intervalMs: 1000 };

/** This checkout's runners, or why they could not be read. */
type CheckoutRunners = CheckoutRunner[] | { error: string };

export type ProjectOverview = ProjectWorkloadResult & {
  runners: CheckoutRunners;
};

const runnerLines = (runners: CheckoutRunners): string[] =>
  'error' in runners
    ? [`Runner status unavailable: ${runners.error}`]
    : runners.map((runner) => `${runner.stem}: ${runner.status}`);

/**
 * The project landing tab: project context and a current-work summary.
 *
 * The per-ticket lists live on the Tickets tab; this overview carries only the
 * project's identity and the open/running/waiting/unassigned counts. Opened in
 * a checkout of this project, it also shows and starts or stops that
 * checkout's runner, registered or not.
 */
export class ProjectOverviewScreen extends AsyncScreen<ProjectOverview> {
  readonly frameId = 'project-overview';
  static readonly route = {
    id: 'project.overview',
    path: '/projects/:projectId',
    tab: { id: 'overview', label: 'Overview', scope: 'project', weight: 1 },
    fallback: { routeId: 'projects' },
  } satisfies RouteMetadata;
  readonly id = ProjectOverviewScreen.route.id;
  private readonly busyIds = new Set<string>();

  reload(context: ScreenContext): Promise<void> {
    return this.retry(context);
  }

  protected async load(context: ScreenContext): Promise<ProjectOverview> {
    const services = context.services;
    if (!services) throw new Error('Project Overview requires services');
    const projectId = context.project?.id ?? context.params?.projectId;
    if (!projectId) throw new Error('Project Overview requires projectId');
    const result = await loadProjectWorkload(services.client, projectId);
    if (!services.bakersDir) return { ...result, runners: [] };
    // A failed runner read must not take the overview down with it.
    try {
      return {
        ...result,
        runners: await this.readRunners(context, result.project),
      };
    } catch (caught) {
      const error = caught instanceof Error ? caught.message : String(caught);
      return { ...result, runners: { error } };
    }
  }

  private async readRunners(
    context: ScreenContext,
    project: { id: string; name: string },
  ): Promise<CheckoutRunner[]> {
    const services = context.services;
    if (!services) return [];
    const host = services.conductorProcess ?? createConductorProcessHost();
    return readCheckoutRunners({
      bakersDir: services.bakersDir,
      projectId: project.id,
      projectName: project.name,
      client: services.client,
      thisHostKey: await host.thisHostKey(),
      now: context.nowSeconds?.() ?? Math.floor(Date.now() / 1000),
    });
  }

  protected renderLoading(): string[] {
    return ['Loading project overview…'];
  }

  protected renderReady(result: ProjectOverview): VNode {
    const runners = runnerLines(result.runners);
    const rows = [
      ...sectionRows([
        { heading: 'Project', lines: contextLines(result.project) },
      ]),
      ...sectionRows([
        {
          heading: 'Current work',
          lines: workloadSummaryRows([
            ['Open', result.workload.open.length],
            ['Running', result.workload.running.length],
            ['Waiting', result.workload.waiting.length],
            ['Unassigned', result.workload.unassigned.length],
          ]),
        },
      ]),
      ...(runners.length > 0
        ? sectionRows([{ heading: 'Runner on this machine', lines: runners }])
        : []),
    ].map((row) => sectionRowNode('project-overview', row));
    return columnNode('project-overview', ...rows);
  }

  protected chrome(context: ScreenContext): FullScreenChrome {
    const name =
      this.readyValue?.project.name ??
      context.project?.name ??
      context.params?.projectName ??
      context.params?.projectSlug ??
      context.params?.projectId ??
      'project';
    return {
      title: `${name} · overview`,
      meta: `${this.readyValue?.workload.open.length ?? 0} open ticket(s)  ·  ${context.services?.baseUrl ?? ''}`,
    };
  }

  private runners(): CheckoutRunner[] {
    const runners = this.readyValue?.runners;
    return runners && !('error' in runners) ? runners : [];
  }

  /** The runners an action fits: start the ones not online, stop the online ones. */
  private fitting(input: string): CheckoutRunner[] {
    if (input !== 's' && input !== 'x') return [];
    return this.runners().filter(
      (r) => (r.status === 'online') === (input === 'x'),
    );
  }

  /** A key is offered, and answers, only when its action fits a runner. */
  protected actions() {
    return [
      actionItem('project-overview-tab', 'Tab', 'tabs'),
      ...(this.fitting('s').length > 0
        ? [actionItem('project-runner-start', 's', 'start runner')]
        : []),
      ...(this.fitting('x').length > 0
        ? [actionItem('project-runner-stop', 'x', 'stop runner')]
        : []),
    ];
  }

  override handleInput(input: string, context: ScreenContext): boolean {
    if (super.handleInput(input, context)) return true;
    const [runner, ...others] = this.fitting(input);
    if (!runner || others.length > 0) return false;
    this.act(input === 's' ? 'start' : 'stop', runner, context);
    return true;
  }

  /** Several fitting variants: ask which one first (AC-4). */
  actionForInput(input: string): ScreenAction | undefined {
    const runners = this.fitting(input);
    if (runners.length < 2) return undefined;
    const request: RunnerVariantRequest = {
      action: input === 's' ? 'start' : 'stop',
      runners,
    };
    return {
      type: 'navigate',
      routeId: RunnerVariantPickerScreen.route.id,
      params: {},
      result: request,
    };
  }

  receiveResult(result: unknown, context: ScreenContext): void {
    const picked = result as RunnerVariantPicked | undefined;
    if (picked?.type !== 'runner-variant-picked') return;
    const runner = this.runners().find((r) => r.stem === picked.stem);
    if (runner) this.act(picked.action, runner, context);
  }

  /**
   * The runner detail's start and stop, on this checkout's runner: `starting …`
   * at once, "already online" decided on a fresh read, the host watching the
   * record until the runner settles, and a failure as `<action> failed: …`.
   * A runner without a record has nothing for the host to watch, so this
   * screen waits until it registers online.
   */
  private act(
    action: 'start' | 'stop',
    runner: CheckoutRunner,
    context: ScreenContext,
  ): void {
    const { stem } = runner;
    const services = context.services;
    const bakersDir = services?.bakersDir;
    const project = this.readyValue?.project;
    if (!services || !bakersDir || !project || this.busyIds.has(stem)) return;
    if (action === 'start') this.toast = `starting ${stem} …`;
    const host = services.conductorProcess ?? createConductorProcessHost();
    const guard = this.captureLifecycle(context);
    const stillWanted = () => this.actionStillCurrent(guard, context);
    const current = () => this.runners().find((r) => r.stem === stem);
    runRowAction({
      rowId: stem,
      busy: this.busyIds,
      context,
      perform: async () => {
        if (action === 'start') await this.reload(context);
        const fresh = action === 'start' ? current() : runner;
        if (!fresh) throw new Error(`${stem} status unavailable`);
        if (action === 'start' && fresh.status === 'online')
          return { message: `${stem} is already online` };
        const record = fresh.record;
        const watch = { id: record?.id, client: services.client, stillWanted };
        const result =
          action === 'start'
            ? await host.start({
                ...watch,
                workspaceRoot: dirname(bakersDir),
                conductorName: stem,
                hostKey: await host.thisHostKey(),
                priorLastSeen: record?.lastSeen || undefined,
              })
            : await host.stop({
                ...watch,
                pid: record?.lastPid,
                hostKey: record?.hostKey,
              });
        if (!result.ok) throw new Error(result.message);
        if (action === 'stop' || record) return result;
        const outcome = await waitUntil(
          async () =>
            (await this.readRunners(context, project)).some(
              (r) => r.stem === stem && r.status === 'online',
            ),
          { ...REGISTER_WAIT, stillWanted },
        );
        if (outcome === 'timeout')
          throw new Error(
            `${stem} did not come online within ${((REGISTER_WAIT.attempts - 1) * REGISTER_WAIT.intervalMs) / 1000} s`,
          );
        return outcome === 'reached'
          ? { message: `${stem} is online` }
          : result;
      },
      refresh: (ctx) => this.reload(ctx),
      setStatus: (status) => {
        this.toast = status;
      },
      captureLifecycle: () => this.captureLifecycle(context),
      // The fresh read before a start moves `generation`; only leaving ends the action.
      lifecycleIsCurrent: (guard, ctx) => this.actionStillCurrent(guard, ctx),
      failPrefix: `${action} failed`,
    });
  }

  override reset(): void {
    this.busyIds.clear();
    super.reset();
  }
}
