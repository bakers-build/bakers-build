import { describe, expect, it } from 'vitest';
import { type Device, render } from '../src/policy.js';

const UUID = 'b0770000-0000-4000-8000-000000000001';
const OTHER = 'b0770000-0000-4000-8000-000000000002';
const node = (
  name: string,
  ip = '100.64.0.7',
  tags = ['tag:bb-machine'],
): Device => ({
  id: name,
  name: `${name}.tailnet.example`,
  addresses: [ip, 'fd7a:115c:a1e0::7'],
  tags,
});
const quiet = () => {};

describe('render', () => {
  it('denies by default: no visibility renders only the ownerless machine tag', () => {
    expect(render([], [node('bb-box')], quiet)).toEqual({
      tagOwners: { 'tag:bb-machine': [] },
      hosts: {},
      acls: [],
      ssh: [],
    });
  });

  it('grants one viewer exactly port 22 and, without a set user, ssh as bakers on its own tag', () => {
    const policy = render(
      [
        {
          machine_id: 'Box',
          uuid: UUID,
          viewers: ['ann@example.com'],
        },
      ],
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
          dst: [`tag:bb-m-${UUID}`],
          users: ['bakers'],
        },
      ],
    });
    expect(JSON.stringify(policy)).not.toContain('*');
  });

  it('gives no rule to a machine without a viewer, without a node, with two nodes or with an untagged node', () => {
    const lines: string[] = [];
    const policy = render(
      [
        { machine_id: 'lonely', uuid: UUID, viewers: [] },
        {
          machine_id: 'nonode',
          uuid: UUID,
          viewers: ['ann@example.com'],
        },
        {
          machine_id: 'twice',
          uuid: UUID,
          viewers: ['ann@example.com'],
        },
        {
          machine_id: 'untagged',
          uuid: UUID,
          viewers: ['ann@example.com'],
        },
        {
          machine_id: 'not a host',
          uuid: UUID,
          viewers: ['ann@example.com'],
        },
      ],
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

  it('gives no rule to a machine ID that more than one owner registered, whatever its case', () => {
    const lines: string[] = [];
    const policy = render(
      [
        {
          machine_id: 'box',
          uuid: UUID,
          viewers: ['ann@example.com'],
        },
        {
          machine_id: 'Box',
          uuid: UUID,
          viewers: ['eve@example.com'],
        },
        {
          machine_id: 'solo',
          uuid: UUID,
          viewers: ['ann@example.com'],
        },
      ],
      [node('bb-box'), node('bb-solo', '100.64.0.8')],
      (line) => lines.push(line),
    );
    expect(policy.hosts).toEqual({ 'bb-solo': '100.64.0.8/32' });
    expect(policy.acls).toEqual([
      { action: 'accept', src: ['ann@example.com'], dst: ['bb-solo:22'] },
    ]);
    expect(lines.join('\n')).toMatch(/skip machine box: .*more than once/);
    expect(lines.join('\n')).toMatch(/skip machine Box: .*more than once/);
  });

  it('skips and logs a viewer that is not a plain e-mail, and keeps the others', () => {
    for (const viewer of [
      '*',
      'autogroup:member',
      'group:all',
      'ann',
      'admin@localhost',
    ]) {
      const lines: string[] = [];
      const policy = render(
        [
          {
            machine_id: 'box',
            uuid: UUID,
            viewers: [viewer, 'ann@example.com'],
          },
          { machine_id: 'odd', uuid: OTHER, viewers: [viewer] },
        ],
        [node('bb-box'), node('bb-odd', '100.64.0.8')],
        (line) => lines.push(line),
      );
      expect(policy.hosts).toEqual({ 'bb-box': '100.64.0.7/32' });
      expect(policy.acls).toEqual([
        { action: 'accept', src: ['ann@example.com'], dst: ['bb-box:22'] },
      ]);
      expect(policy.ssh.map((rule) => rule.src)).toEqual([['ann@example.com']]);
      expect(lines).toContain(
        `skip viewer ${viewer} of machine box: not an e-mail`,
      );
    }
  });

  it('refuses a node address outside the tailnet range', () => {
    for (const ip of ['10.0.0.1', '100.128.0.1', '100.63.255.255']) {
      expect(() =>
        render(
          [
            {
              machine_id: 'box',
              uuid: UUID,
              viewers: ['ann@example.com'],
            },
          ],
          [node('bb-box', ip)],
          quiet,
        ),
      ).toThrow(/outside 100.64.0.0\/10/);
    }
  });

  const two = (first: unknown, second?: unknown) => {
    const lines: string[] = [];
    const policy = render(
      [
        {
          machine_id: 'one',
          uuid: UUID,
          viewers: ['bob@example.com', 'ann@example.com'],
          ssh_user: first,
        },
        {
          machine_id: 'two',
          uuid: OTHER,
          viewers: ['ann@example.com'],
          ssh_user: second,
        },
      ],
      [node('bb-one'), node('bb-two', '100.64.0.8')],
      (line) => lines.push(line),
    );
    return { policy, lines };
  };

  it('opens each machine for its own user only, on its own tag', () => {
    const { policy } = two('coder', 'cw');
    expect(policy.ssh).toEqual([
      {
        action: 'accept',
        src: ['ann@example.com', 'bob@example.com'],
        dst: [`tag:bb-m-${UUID}`],
        users: ['coder'],
      },
      {
        action: 'accept',
        src: ['ann@example.com'],
        dst: [`tag:bb-m-${OTHER}`],
        users: ['cw'],
      },
    ]);
  });

  it.each([
    'root',
    'Root',
    '*',
    'autogroup:nonroot',
    'a b',
    '-x',
    'coder\n',
    '',
    'x'.repeat(33),
    7,
    null,
  ])('gives no rule for the SSH user %j, and other machines keep theirs', (user) => {
    const { policy, lines } = two(user, 'cw');
    expect(policy.ssh.map(({ users }) => users)).toEqual([['cw']]);
    expect(policy.acls.map(({ dst }) => dst)).toEqual([['bb-two:22']]);
    expect(lines).toEqual([
      'skip machine one: its SSH user is not a plain local user name',
    ]);
  });
});
