import type { VNode } from '@opentui/core';
import { columnNode } from '../../../lib/vnode.js';
import { AsyncModalScreen } from '../../../Screen/async-modal-screen.js';
import type { ScreenAction, ScreenContext } from '../../../Screen/screen.js';
import {
  createOptionLoader,
  type OptionLoader,
  type OptionSources,
  primeSources,
} from '../../../Widget/option-source.js';
import {
  FIELDS_REGION,
  renderDeclaredFieldsTree,
} from '../../../Widget/render.js';
import { type declareForm, type FormState, keyToIntent } from '../Form/keys.js';

/**
 * A ticket-list filter picked in a one-field modal: type to search (debounced),
 * browse the suggestions, Enter commits and backs out with the result, Esc
 * leaves the criteria as they were.
 */
export abstract class FilterFormScreen<
  V extends object,
  O extends { errors?: Record<string, string | undefined> | undefined },
  Out,
> extends AsyncModalScreen<O> {
  protected abstract readonly spec: ReturnType<typeof declareForm<V, O, Out>>;
  /** The candidates' bag in the options, and what to call them when they fail to load. */
  protected abstract readonly bag: string;
  protected abstract readonly bagLabel: string;
  private form: FormState<V> | undefined;
  private action: ScreenAction | undefined;
  protected context: ScreenContext | undefined;
  private sources: OptionSources = {};
  private optionLoader: OptionLoader | undefined;

  /** The candidate source per FIELD id; throws when the context lacks what it needs. */
  protected abstract optionSources(context: ScreenContext): OptionSources;
  /** What the list receives for a pick, or for null when the filter is cleared. */
  protected abstract result(picked: Out | null): unknown;

  get options(): O | undefined {
    return this.readyValue;
  }

  protected async load(context: ScreenContext): Promise<O> {
    this.context = context;
    this.sources = this.optionSources(context);
    // The empty query: a source either offers its most recent candidates for it
    // or, with a two-character gate, answers an empty bag without a request.
    const { bags, errors } = await primeSources(this.sources);
    return {
      ...bags,
      ...(Object.keys(errors).length > 0 ? { errors } : {}),
    } as O;
  }

  protected override didLoad(options: O): void {
    this.form = this.spec.initial(options);
    this.optionLoader = createOptionLoader<O>({
      sources: this.sources,
      ...(this.context?.options?.debounce
        ? { debounce: this.context.options.debounce }
        : {}),
      current: () => this.readyValue ?? null,
      onLoaded: (next) => {
        this.replaceReady(next);
        this.context?.requestDraw();
      },
    });
  }

  protected renderReady(options: O): VNode {
    // Unreachable, `didLoad` builds the form; the same root id lets a frame that
    // did hit it patch the standing tree.
    if (!this.form) return columnNode(FIELDS_REGION);
    const failure = options.errors?.[this.bag];
    return renderDeclaredFieldsTree(this.spec.fields, this.form, options, {
      width: 58,
      errorFor: (field) =>
        field.from === this.bag && failure !== undefined
          ? `${this.bagLabel} options could not be loaded: ${failure}`
          : undefined,
    });
  }

  takeAction(): ScreenAction | undefined {
    const action = this.action;
    this.action = undefined;
    return action;
  }

  /** What a key's meaning may depend on besides the field; see `KeyContext`. */
  protected keyContext(
    _query: string | undefined,
  ): Parameters<typeof keyToIntent>[2] {
    return {};
  }

  private back(context: ScreenContext, result: unknown): void {
    if (context.back) context.back(result);
    else this.action = { type: 'back', result };
  }

  override handleInput(input: string, context: ScreenContext): boolean {
    if (super.handleInput(input, context)) return true;
    const options = this.readyValue;
    if (!options || !this.form) return false;
    const field = this.spec.activeField(this.form);
    const intent = keyToIntent(
      input,
      field,
      this.keyContext(this.queryOf(field.query)),
    );
    if (!intent) return true;
    if (intent.kind === 'cancel') {
      if (context.back) context.back();
      else this.action = { type: 'back' };
      context.requestDraw();
      return true;
    }
    this.form = this.spec.apply(this.form, options, intent);
    if (intent.kind === 'pick') {
      // Null: nothing under the cursor is pickable, so the picker stays open.
      const picked = this.spec.toObject(this.form, options);
      if (picked !== null) this.back(context, this.result(picked));
    } else if (intent.kind === 'clear') {
      this.back(context, this.result(null));
    } else if (intent.kind === 'insert' || intent.kind === 'backspace') {
      const query = this.queryOf(field.query);
      if (query !== undefined) this.optionLoader?.reload(field.id, query);
    }
    context.requestDraw();
    return true;
  }

  /** The text typed into the field, `undefined` for a field without a query. */
  private queryOf(key: string | undefined): string | undefined {
    if (key === undefined) return undefined;
    const query = (this.form as Record<string, unknown> | undefined)?.[key];
    return typeof query === 'string' ? query : '';
  }

  override reset(): void {
    this.form = undefined;
    this.action = undefined;
    this.context = undefined;
    this.optionLoader?.cancel();
    this.optionLoader = undefined;
    this.sources = {};
    super.reset();
  }
}
