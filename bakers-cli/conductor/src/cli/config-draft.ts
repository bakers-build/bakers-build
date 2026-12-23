import {
  type ConfigFileReport,
  type ConfigFinding,
  type ConfigFindingCode,
  shellQuote,
} from '@bakers-build/core';
import { ConfigSourceEditor } from './config-source-edit.js';

/** The proposed sources and planning errors that every migration step works on. */
export class ConfigDraft {
  constructor(
    readonly machine: ConfigFileReport,
    readonly editors: Map<string, ConfigSourceEditor>,
    readonly errors: ConfigFinding[],
    private readonly recheck: string,
  ) {}

  problem(
    file: ConfigFileReport,
    code: ConfigFindingCode,
    key: string | null,
    expected: string,
    related: ConfigFinding['related'] = [],
  ) {
    const p = key ? this.editors.get(file.path)?.property(key) : undefined;
    this.errors.push({
      code,
      severity: 'error',
      stage: 'planning',
      path: file.path,
      key,
      expected,
      observed:
        p?.staticallyDetermined && !/secret|client_id|url/i.test(key ?? '')
          ? (p.value ?? null)
          : '[REDACTED]',
      owner: file.layer,
      related,
      statically_determined: p?.staticallyDetermined ?? false,
      remediation:
        code === 'out_of_scope_write_required'
          ? 'bakers config upgrade --scope all'
          : `Resolve ${key ?? 'configuration'} in ${shellQuote(file.path)}, then run ${this.recheck}.`,
      recheck: this.recheck,
      ...(p ? { line: p.line, column: p.column } : {}),
    });
  }

  isProtected(file: ConfigFileReport) {
    return this.errors.some(
      (e) =>
        e.path === file.path &&
        [
          'unsupported_schema_version',
          'version_marker_disagreement',
          'syntax_error',
          'unreadable_file',
        ].includes(e.code),
    );
  }

  /** The file's editor; an absent file starts as an empty config. */
  editor(file: ConfigFileReport) {
    let e = this.editors.get(file.path);
    if (!e) {
      e = new ConfigSourceEditor('export default {};\n');
      this.editors.set(file.path, e);
    }
    return e;
  }

  /** Sets a value only where the source has none. */
  fill(file: ConfigFileReport, key: string, value: unknown) {
    const e = this.editor(file);
    const p = e.property(key);
    if (
      value !== undefined &&
      (!p || (p.staticallyDetermined && (p.value === '' || p.value === null)))
    )
      e.set(key, JSON.stringify(value));
  }
}
