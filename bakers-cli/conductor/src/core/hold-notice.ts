import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import type { ConductorLogger } from '@bakers-build/core';
import type { SiteToolClient } from '../plugins/remote.js';

/**
 * Tells a ticket once why its runs are held until a person acts. What was shown
 * is kept in `file`: a config change causes such holds and restarts the runner.
 */
export class HoldNotices {
  /** The message shown last, by ticket uuid. */
  private shown: Map<string, string> | undefined;

  constructor(
    /** Absent: in memory only. */
    private readonly file: string | undefined,
    private readonly logger: ConductorLogger,
  ) {}

  /** Comments `message` unless the ticket shows it already; never rejects. */
  async show(
    ticket: string,
    message: string,
    conductorId: string,
    siteTools: SiteToolClient | undefined,
  ): Promise<void> {
    if (!siteTools || this.load().get(ticket) === message) return;
    try {
      await siteTools.call('tool_api__bakers_comment_create', {
        ticket,
        type: 'comment',
        body: `Runs of this ticket are held until a person acts on the machine of the runner \`${conductorId}\`:\n\n${message}`,
      });
    } catch (err) {
      this.logger.warn({ ticket, err: String(err) }, 'hold comment failed');
      return;
    }
    this.load().set(ticket, message);
    this.save();
  }

  /** The hold is over: the same one is shown again when it returns. */
  clear(ticket: string): void {
    if (this.load().delete(ticket)) this.save();
  }

  private load(): Map<string, string> {
    if (this.shown) return this.shown;
    this.shown = new Map();
    if (this.file && existsSync(this.file))
      try {
        this.shown = new Map(
          Object.entries(JSON.parse(readFileSync(this.file, 'utf8'))),
        );
      } catch (err) {
        this.logger.warn(
          { file: this.file, err: String(err) },
          'shown holds unreadable — starting empty',
        );
      }
    return this.shown;
  }

  private save(): void {
    if (!this.file) return;
    try {
      mkdirSync(dirname(this.file), { recursive: true });
      writeFileSync(
        this.file,
        `${JSON.stringify(Object.fromEntries(this.load()))}\n`,
      );
    } catch (err) {
      this.logger.warn(
        { file: this.file, err: String(err) },
        'shown holds not saved',
      );
    }
  }
}
