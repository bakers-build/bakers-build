import { describe, expect, it } from 'vitest';
import { type Device, render } from '../src/policy.js';

const node = (
  name: string,
  ip = '100.64.0.7',
  tags = ['tag:bb-machine'],
): Device => ({
  id: name,
  name: `${name}.tailnet.example`,
  user: 'bot@example.com',
  addresses: [ip, 'fd7a:115c:a1e0::7'],
  tags,
});
const quiet = () => {};

describe('render', () => {
  it('denies by default: no visibility renders only the ownerless machine tag', () => {
    expect(
      render({ machines: [], blocked: [] }, [node('bb-box')], quiet),
    ).toEqual({
      tagOwners: { 'tag:bb-machine': [] },
      hosts: {},
      acls: [],
      ssh: [],
    });
  });

  it('grants one viewer exactly port 22 and ssh as bakers on the machine node', () => {
    const policy = render(
      {
        machines: [{ machine_id: 'Box', viewers: ['ann@example.com'] }],
        blocked: [],
      },
      [node('bb-box')],
      quiet,
    );
    expect(policy).toEqual({
      tagOwners: { 'tag:bb-machine': [] },
      hosts: { 'bb-box': '100.64.0.7/32' },
      acls: [
        { action: 'accept', src: ['ann@example.com'], dst: ['bb-box:22'] },
      ],
      ssh: [
        {
          action: 'accept',
          src: ['ann@example.com'],
          dst: ['tag:bb-machine'],
          users: ['bakers'],
        },
      ],
    });
    expect(JSON.stringify(policy)).not.toContain('*');
  });

  it('gives no rule to a machine without a viewer, without a node, with two nodes or with an untagged node', () => {
    const lines: string[] = [];
    const policy = render(
      {
        machines: [
          { machine_id: 'lonely', viewers: [] },
          { machine_id: 'nonode', viewers: ['ann@example.com'] },
          { machine_id: 'twice', viewers: ['ann@example.com'] },
          { machine_id: 'untagged', viewers: ['ann@example.com'] },
          { machine_id: 'not a host', viewers: ['ann@example.com'] },
        ],
        blocked: [],
      },
      [
        node('bb-lonely'),
        node('bb-twice'),
        node('bb-twice', '100.64.0.8'),
        node('bb-untagged', '100.64.0.9', []),
      ],
      (line) => lines.push(line),
    );
    expect(policy).toEqual({
      tagOwners: { 'tag:bb-machine': [] },
      hosts: {},
      acls: [],
      ssh: [],
    });
    expect(lines.join('\n')).toMatch(/twice: 2 nodes/);
    expect(lines.join('\n')).toMatch(/not a host: not a valid host label/);
  });

  it('refuses to render a source that is not an e-mail', () => {
    for (const viewer of ['*', 'autogroup:member', 'group:all', 'ann']) {
      expect(() =>
        render(
          { machines: [{ machine_id: 'box', viewers: [viewer] }], blocked: [] },
          [node('bb-box')],
          quiet,
        ),
      ).toThrow(/refusing to write the policy/);
    }
  });

  it('refuses a node address outside the tailnet range', () => {
    for (const ip of ['10.0.0.1', '100.128.0.1', '100.63.255.255']) {
      expect(() =>
        render(
          {
            machines: [{ machine_id: 'box', viewers: ['ann@example.com'] }],
            blocked: [],
          },
          [node('bb-box', ip)],
          quiet,
        ),
      ).toThrow(/outside 100.64.0.0\/10/);
    }
  });
});
