import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import {
  validateArgs,
  validateMessageDefinition,
  validateResult,
} from '../src/schema.js';

describe('MessageDefinition', () => {
  it('accepts a parameterless view message', () => {
    expect(
      validateMessageDefinition({
        label: 'Tunnel-Links bereitstellen',
        access: 'view',
      }).ok,
    ).toBe(true);
  });

  it('accepts a message with a flat scalar input', () => {
    expect(
      validateMessageDefinition({
        label: 'Stop',
        access: 'update',
        input: {
          type: 'object',
          required: ['port'],
          properties: { port: { type: 'integer', minimum: 1, maximum: 65535 } },
        },
      }).ok,
    ).toBe(true);
  });

  it('rejects confirm/icon/views/scope as unknown properties', () => {
    expect(validateMessageDefinition({ label: 'x', confirm: 'Sure?' }).ok).toBe(
      false,
    );
    expect(validateMessageDefinition({ label: 'x', icon: '<svg/>' }).ok).toBe(
      false,
    );
    expect(validateMessageDefinition({ label: 'x', scope: 'ticket' }).ok).toBe(
      false,
    );
  });

  it('rejects a default that does not match the field type', () => {
    expect(
      validateMessageDefinition({
        label: 'x',
        input: {
          type: 'object',
          properties: { port: { type: 'integer', default: 'not-a-number' } },
        },
      }).ok,
    ).toBe(false);
  });

  it('rejects minimum/maximum on a string field', () => {
    expect(
      validateMessageDefinition({
        label: 'x',
        input: {
          type: 'object',
          properties: { name: { type: 'string', minimum: 1 } },
        },
      }).ok,
    ).toBe(false);
  });
});

describe('validateArgs', () => {
  it('accepts undefined payload for a parameterless message', () => {
    expect(validateArgs(undefined, undefined).ok).toBe(true);
  });

  it('rejects unknown keys for a parameterless message', () => {
    expect(validateArgs(undefined, { unexpected: 1 }).ok).toBe(false);
  });

  it('rejects a missing required field', () => {
    expect(
      validateArgs(
        {
          type: 'object',
          required: ['port'],
          properties: { port: { type: 'integer' } },
        },
        {},
      ).ok,
    ).toBe(false);
  });
});

describe('enumLabels', () => {
  const withLabels = (enumLabels: Record<string, string>) => ({
    label: 'Login',
    input: {
      type: 'object' as const,
      properties: {
        user: { type: 'string' as const, enum: ['a', 'b'], enumLabels },
      },
    },
  });

  it('accepts labels for enum members', () => {
    expect(validateMessageDefinition(withLabels({ a: 'Alice' })).ok).toBe(true);
  });

  it('rejects a label for a non-member', () => {
    expect(validateMessageDefinition(withLabels({ z: 'Zed' }))).toEqual({
      ok: false,
      errors: ['input.properties.user.enumLabels: z is not in enum'],
    });
  });

  it('keeps both schema copies byte-identical', () => {
    const file = 'message-definition.v2.schema.json';
    const read = (p: string) => readFileSync(new URL(p, import.meta.url));
    expect(
      read(`../schemas/${file}`).equals(
        read(`../../../web/modules/custom/bb_inbox/schemas/${file}`),
      ),
    ).toBe(true);
  });
});

describe('MessageResult', () => {
  it('accepts a Markdown-only result, including empty string', () => {
    expect(
      validateResult({ markdown: '[Preview](https://example.test)' }).ok,
    ).toBe(true);
    expect(validateResult({ markdown: '' }).ok).toBe(true);
  });

  it('rejects extra fields like rows/columns from the retired contract', () => {
    expect(validateResult({ markdown: '', rows: [] }).ok).toBe(false);
  });

  it('rejects markdown over the 1,048,576 character limit', () => {
    expect(validateResult({ markdown: 'x'.repeat(1_048_577) }).ok).toBe(false);
  });

  it('rejects a missing markdown field', () => {
    expect(validateResult({}).ok).toBe(false);
  });

  it('accepts access credentials next to the markdown', () => {
    expect(
      validateResult({
        markdown: '',
        access: { user: 'preview', password: 'pw' },
      }).ok,
    ).toBe(true);
  });

  it.each([
    ['an empty user', { user: '', password: 'pw' }],
    ['an empty password', { user: 'preview', password: '' }],
    ['a missing password', { user: 'preview' }],
    ['an extra key', { user: 'preview', password: 'pw', realm: 'r' }],
  ])('rejects access with %s', (_, access) => {
    expect(validateResult({ markdown: '', access }).ok).toBe(false);
  });
});
