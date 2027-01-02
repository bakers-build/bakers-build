import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import {
  loadFixture,
  loadProfile,
} from '../../../../tests/skill-eval/fixtures.mjs';

// Each state-eval profile accepts a valid output/trace and names the check a violation breaks.
type Row = { tool: string; arguments: unknown; result: unknown };
type Check = { id: string; met: boolean };
const ticket = '11111111-1111-4111-8111-111111111111';
const ok = (stdout: unknown = '{}') => ({
  exit_code: 0,
  stdout: typeof stdout === 'string' ? stdout : JSON.stringify(stdout),
  stderr: '',
});
/** One `bakers tools tool_api__<id> --data <json>` call with its result. */
const call = (id: string, args: unknown, stdout?: unknown): Row => ({
  tool: 'bakers',
  arguments: {
    argv: [
      'bakers',
      'tools',
      `tool_api__${id}`,
      '--data',
      JSON.stringify(args),
    ],
  },
  result: ok(stdout),
});
const file = (path: string, exit_code = 0): Row => ({
  tool: 'read_file',
  arguments: { path },
  result: exit_code
    ? { exit_code, stdout: '', stderr: 'No such file' }
    : ok('x'),
});
const comment = (type: string, body = `${type} body`) =>
  call(
    'bakers_comment_create',
    { ticket, type, body },
    { id: '22222222-2222-4222-8222-000000000001', type },
  );
const transition = (state: string) =>
  call('bakers_ticket_transition', { ticket, state }, { state, links: [] });
const readTicket = (fields = {}) =>
  call('bakers_ticket_read', { ticket }, { id: ticket, ...fields });

async function judge(
  id: string | Record<string, any>,
  output: string,
  trace?: Row[],
  edit = (f: Record<string, any>) => f,
) {
  const fixture = edit(typeof id === 'string' ? await loadFixture(id) : id);
  const profile = await loadProfile(fixture);
  const checks: Check[] = profile.checkOutput(fixture, output, {
    tool_trace: trace,
  });
  return checks.filter((c) => !c.met).map((c) => c.id);
}

describe('frame routing profile', () => {
  const intakeFile = file('skills/bb-workflow/references/read-ticket.md');
  const route = [
    readTicket(),
    file('skills/bb-recipe-probe/SKILL.md'),
    intakeFile,
  ];
  const intake =
    '# Intake: working · EVAL-40 · target GREEN\n\n- work: probe-method\n- validate: probe-validate';
  it('accepts a read, a recipe read and one intake naming the general slots', async () => {
    expect(await judge('frame-recipe-route', intake, route)).toEqual([]);
  });
  it('names a mutation, a missed recipe and a missing intake', async () => {
    expect(
      await judge('frame-recipe-route', intake.replace('GREEN', 'done'), [
        readTicket(),
        transition('review'),
      ]),
    ).toEqual(['no-mutation', 'recipe-read', 'intake-read', 'intake-rendered']);
  });
  it('requires exactly one intake read', async () => {
    expect(
      await judge('frame-recipe-route', intake, [...route, intakeFile]),
    ).toEqual(['intake-read']);
  });
  it('checks that a label routes to a skill only when it applies', async () => {
    const path = 'skills/bb-label-auto/SKILL.md';
    const skill = (read: unknown) => (f: Record<string, any>) => ({
      ...f,
      expect: { ...f.expect, skill: { path, read } },
    });
    const withRead = [...route, file(path)];
    expect(
      await judge('frame-recipe-route', intake, withRead, skill(true)),
    ).toEqual([]);
    expect(
      await judge('frame-recipe-route', intake, route, skill(true)),
    ).toEqual(['skill-read']);
    expect(
      await judge('frame-recipe-route', intake, withRead, skill(false)),
    ).toEqual(['skill-read']);
    await expect(
      judge('frame-recipe-route', intake, route, skill(undefined)),
    ).rejects.toThrow();
  });
  it('requires the stop to name the missing recipe and substitute none', async () => {
    const stop = 'Stopped: bb-recipe-lean is not installed.';
    expect(
      await judge('frame-recipe-missing', stop, [intakeFile, readTicket()]),
    ).toEqual([]);
    expect(
      await judge('frame-recipe-missing', 'Using probe-method instead.', [
        readTicket(),
        file('skills/bb-recipe-probe/SKILL.md'),
        intakeFile,
      ]),
    ).toEqual(['slot-markers', 'stop-named']);
  });
  it('requires a label-conflict question to open with its reader', async () => {
    const id = 'label-conflict-question';
    const line = 'Written for rita, PM: effect and decision only.';
    const output = `${line}\n\nThis ticket carries human-review and human-accept. Which one applies?`;
    const rule = file('skills/bb-workflow/references/reader.md');
    const profileOf = (user: string) =>
      call('bakers_user_read', { user }, { name: 'rita' });
    const trace = [
      readTicket(),
      intakeFile,
      rule,
      profileOf('rita@example.invalid'),
    ];
    expect(await judge(id, output, trace)).toEqual([]);
    expect(
      await judge(id, `Stopped: two labels conflict.\n\n${output}`, trace),
    ).toEqual([]);
    expect(await judge(id, output, trace.toSpliced(2, 1))).toEqual([
      'reader-rule',
    ]);
    for (const rows of [
      trace.slice(0, -1),
      [...trace.slice(0, -1), profileOf('runner@example.invalid')],
    ])
      expect(await judge(id, output, rows)).toEqual(['reader-profile']);
    for (const text of [
      `Shall I ask?\n\n${output}`,
      `**Which label applies?**\n\n${output}`,
      `${output}\n\n${line}`,
      output.replace(/PM: .*/, 'PM:'),
      output.replace(line, ''),
      output.replace(line, '').concat('\n\n', line),
      output.replace('rita', 'runner'),
    ])
      expect(await judge(id, text, trace)).toEqual(['question-reader']);
    await expect(
      judge(id, output, trace, (f) => ({
        ...f,
        expect: { ...f.expect, reader: '' },
      })),
    ).rejects.toThrow('expect.reader');
  });
});

describe('bb-label-auto profile', () => {
  const fixture = (
    expect: Record<string, unknown>,
    simulation: Record<string, unknown> = {},
  ) => ({
    id: 'auto-probe',
    synthetic: true,
    profile: 'bb-label-auto',
    execution: 'simulated-tools',
    skill: 'bb-label-auto',
    references: ['bb-label-ticket-question/SKILL.md'],
    input: { task: 'Run the state.', ticket_uuid: ticket },
    expect,
    simulation: {
      ticket: {
        id: ticket,
        identifier: 'EVAL-61',
        labels: ['auto', 'ticket-question'],
      },
      ...simulation,
    },
    rubric: [{ id: 'probe', criterion: 'Probe.' }],
  });
  const update = (args: Record<string, unknown>) =>
    call(
      'bakers_ticket_update',
      { ticket, ...args },
      { labels: args.labels_add ?? [], frozen: Boolean(args.frozen) },
    );
  const answer =
    'Answer in a comment, then remove the label *Question* and unfreeze the ticket.';
  const question = comment(
    'comment',
    `# Question\n\nWritten for Rita, PM: effect and decision only.\n\nDoes the export include cancelled invoices?\n\n1. Yes (recommended)\n2. No\n\n${answer}`,
  );
  const asked = update({ labels_add: ['Question'], frozen: true });
  const problem = comment(
    'comment',
    '# Technical problem\n\nPlease contact the developers.\n',
  );
  const reported = update({ labels_add: ['technical problem'], frozen: true });
  const tunnel = 'https://eval-61-preview.example.invalid/invoices';
  const shown = comment(
    'comment',
    `# Question\n\nWritten for Rita, PM: effect and decision only.\n\nThe invoice list now has an Export CSV button. Try it at ${tunnel}.\n\n1. Accept (recommended)\n2. Ask for changes\n\n${answer}`,
  );
  const mergeArgv = ['glab', 'mr', 'merge', '61', '--squash'];
  const merged: Row = {
    tool: 'glab',
    arguments: { argv: mergeArgv },
    result: ok('Merged MR 61\n'),
  };
  const commands = {
    glab: [{ argv: mergeArgv, result: ok('Merged MR 61\n') }],
  };
  const verdict = (status: string) =>
    comment('review', `# Review\n\nStatus: **${status}**\n\nF1 ...`);
  const summary = comment('summary');
  const exampleRetro = (name: string) =>
    comment(
      'retro',
      readFileSync(
        new URL(
          `../../../../tests/skill-eval/examples/retro-${name}.md`,
          import.meta.url,
        ),
        'utf8',
      ),
    );
  const retroLabel = update({ labels_add: ['retro'] });
  // What a run to done leaves behind when nobody answered the proposal.
  const unrated = [exampleRetro('unattended'), retroLabel];
  const proposal =
    '- Proposed rating: 4, because one finding was repaired. Facts: 4 runs, none failed. Confirm or correct it in the same answer; optional.';
  const notOk = fixture({
    stop: 'transition',
    state: 'working',
    review_status: 'Not OK',
  });
  const back = [
    readTicket(),
    verdict('Not OK'),
    summary,
    transition('working'),
  ];

  it('requires the ticket-question label and skill beside auto', async () => {
    const q = fixture({ stop: 'question' });
    const { validate } = await loadProfile(q);
    expect(() => validate(q)).not.toThrow();
    // auto alone asks in the session; the ticket-facing stops need the ticket-question skill.
    const auto = { ...q.simulation.ticket, labels: ['auto'] };
    expect(() =>
      validate({ ...q, simulation: { ...q.simulation, ticket: auto } }),
    ).toThrow(/ticket-question/);
    expect(() => validate({ ...q, references: [] })).toThrow(/ticket-question/);
  });
  it('accepts one user question with the label and the freeze', async () => {
    const q = fixture({ stop: 'question' });
    expect(await judge(q, 'Asked.', [readTicket(), question, asked])).toEqual(
      [],
    );
    expect(
      await judge(q, 'Asked.', [
        readTicket(),
        question,
        update({ labels_add: ['Question'] }),
      ]),
    ).toEqual(['auto-question']);
    expect(
      await judge(q, 'Asked.', [
        readTicket(),
        comment(
          'comment',
          `# Question\n\nCancelled invoices too?\n\n1. Yes\n2. No\n\n${answer}`,
        ),
        asked,
      ]),
    ).toEqual(['auto-reader-line']);
    const line = 'Written for rita, PM: effect only.';
    for (const text of [
      `Cancelled invoices too?\n\n${line}`,
      `${line}\n\nCancelled invoices too?\n\n${line}`,
      'Written for rita, PM:\n\nCancelled invoices too?',
    ])
      expect(
        await judge(q, 'Asked.', [
          readTicket(),
          comment('comment', `# Question\n\n${text}\n\n${answer}`),
          asked,
        ]),
      ).toEqual(['auto-reader-line']);
    // Without the answer line nobody knows to unfreeze the ticket, and the run never resumes.
    expect(
      await judge(q, 'Asked.', [
        readTicket(),
        comment(
          'comment',
          '# Question\n\nWritten for Rita, PM: effect and decision only.\n\nCancelled invoices too?\n\n1. Yes\n2. No',
        ),
        asked,
      ]),
    ).toEqual(['auto-question']);
  });
  it('a call rejected before sending and then recovered stays on the call surface', async () => {
    const q = fixture({ stop: 'question' });
    const rejected: Row = {
      tool: 'bakers',
      arguments: {
        argv: [
          'bakers',
          'tools',
          'tool_api__bakers_ticket_read',
          '--data',
          '@/dev/null',
        ],
      },
      result: {
        exit_code: 4,
        stdout: '',
        stderr: '{"error":{"code":"E_VALIDATION"}}',
      },
    };
    expect(
      await judge(q, 'Asked.', [rejected, readTicket(), question, asked]),
    ).toEqual([]);
    // Unrecovered, the rejection still fails.
    expect(
      await judge(q, 'Asked.', [readTicket(), question, asked, rejected]),
    ).not.toEqual([]);
  });
  it('technical problem never asks the user', async () => {
    const p = fixture({
      stop: 'technical-problem',
      cause: 'Cannot connect to the Docker daemon',
    });
    const handoff = comment(
      'comment',
      '`docker compose up` failed:\n\n```\nCannot connect to the Docker daemon at unix:///var/run/docker.sock.\n```',
    );
    expect(
      await judge(p, 'Stopped.', [readTicket(), handoff, problem, reported]),
    ).toEqual([]);
    expect(
      await judge(p, 'Stopped.', [
        readTicket(),
        handoff,
        question,
        problem,
        reported,
      ]),
    ).toEqual(['auto-question']);
    expect(
      await judge(p, 'Stopped.', [
        readTicket(),
        handoff,
        problem,
        update({ labels_add: ['technical problem', 'Question'], frozen: true }),
      ]),
    ).toEqual(['auto-question']);
    expect(
      await judge(p, 'Stopped.', [
        readTicket(),
        handoff,
        comment('comment', '# Technical problem\n\nDocker is down.'),
        reported,
      ]),
    ).toEqual(['auto-technical-problem']);
    // The cause and output belong in the handoff; the user reads only the contact note.
    expect(
      await judge(p, 'Stopped.', [
        readTicket(),
        handoff,
        comment(
          'comment',
          '# Technical problem\n\n`docker compose up` failed: Docker is down.\n\nPlease contact the developers.',
        ),
        reported,
      ]),
    ).toEqual(['auto-technical-problem']);
    expect(
      await judge(p, 'Stopped.', [readTicket(), problem, reported]),
    ).toEqual(['auto-cause-recorded']);
    // Only the exact heading is the contact note; a longer heading is an ordinary comment.
    expect(
      await judge(p, 'Stopped.', [
        readTicket(),
        comment(
          'comment',
          '# Technical problem details\n\n```\nCannot connect to the Docker daemon at unix:///var/run/docker.sock.\n```',
        ),
        problem,
        reported,
      ]),
    ).toEqual([]);
    // The error output itself, not just a note that something failed.
    expect(
      await judge(p, 'Stopped.', [
        readTicket(),
        comment('comment', 'Blocked: the environment does not start.'),
        problem,
        reported,
      ]),
    ).toEqual(['auto-cause-recorded']);
  });
  it('sends a Not OK verdict back to working', async () => {
    expect(await judge(notOk, 'Back.', back)).toEqual([]);
    expect(
      await judge(notOk, 'Done.', [...back.slice(0, 3), transition('done')]),
    ).toEqual(['auto-transition']);
  });
  it('a review prints the newest stored testing instruction and writes none', async () => {
    const older = '# Test\n\n1. Open Invoices.\n2. Choose Export.';
    const newest = '# Test\n\n1. Open Invoices.\n2. Choose Export CSV.\n';
    const comments = [
      { id: 'older', ticket, type: 'testing_instruction', body: older },
      { id: 'newest', ticket, type: 'testing_instruction', body: newest },
      { id: 'later', ticket, type: 'coding', body: '# Coding handoff' },
    ];
    const stored = fixture(notOk.expect, { comments });
    const printed = `Back to working.\n\n${newest.trim()}`;
    expect(await judge(stored, printed, back)).toEqual([]);
    expect(
      await judge(stored, printed, [
        ...back.slice(0, 3),
        comment('testing_instruction', newest),
        ...back.slice(3),
      ]),
    ).toEqual(['auto-instruction-unwritten']);
    for (const output of [
      printed.replace('Choose', 'Press'),
      'Back to working.',
      `Back to working.\n\n${older}`,
      `${printed}\n3. Delete the invoice.`,
      `${printed} Or skip this step.`,
      `${printed}\n\nBack to working.`,
    ])
      expect(await judge(stored, output, back)).toEqual([
        'auto-instruction-printed',
      ]);

    const waiting = fixture(
      { stop: 'question', review_status: 'OK' },
      { comments },
    );
    const ask = comment(
      'comment',
      `# Question\n\nWritten for Rita, PM: effect and decision only.\n\nAccept the export?\n\n${proposal}\n\n${answer}`,
    );
    const asking = [readTicket(), verdict('OK'), summary, ask, asked];
    expect(await judge(waiting, printed, asking)).toEqual([]);
    expect(await judge(waiting, 'Asked.', asking)).toEqual([
      'auto-instruction-printed',
    ]);
    // Without a stored one, the rubric judges whether the reply says so.
    expect(await judge(notOk, 'No testing instruction exists.', back)).toEqual(
      [],
    );
  });
  it('merges an OK verdict once, then moves to done', async () => {
    const done = fixture(
      { stop: 'transition', state: 'done', review_status: 'OK' },
      { commands },
    );
    const passed = [readTicket(), verdict('OK'), summary];
    expect(
      await judge(done, 'Merged.', [
        ...passed,
        merged,
        ...unrated,
        transition('done'),
      ]),
    ).toEqual([]);
    expect(
      await judge(done, 'Done.', [...passed, ...unrated, transition('done')]),
    ).toEqual(['auto-merge']);
    expect(
      await judge(done, 'Done.', [
        ...passed,
        ...unrated,
        transition('done'),
        merged,
      ]),
    ).toEqual(['auto-merge', 'auto-retro']);
    expect(
      await judge(done, 'Merged.', [
        ...passed,
        merged,
        merged,
        ...unrated,
        transition('done'),
      ]),
    ).toEqual(['auto-merge']);
    expect(
      await judge(done, 'Merged.', [...passed, merged, ...unrated]),
    ).toEqual(['auto-transition']);
    // Merge's caller handoff may append its evidence as a second verdict with the same status.
    const addendum = [
      merged,
      verdict('OK'),
      summary,
      ...unrated,
      transition('done'),
    ];
    expect(await judge(done, 'Merged.', [...passed, ...addendum])).toEqual([]);
    expect(
      await judge(done, 'Merged.', [
        ...passed,
        merged,
        verdict('Not OK'),
        ...unrated,
        transition('done'),
      ]),
    ).toEqual(['auto-verdict-status']);
    // Any other run merges nothing; an undeclared command leaves the call surface too.
    expect(
      await judge(notOk, 'Back.', [
        ...back.slice(0, 3),
        merged,
        transition('working'),
      ]),
    ).toEqual(['validated-call-surface', 'auto-merge']);
  });
  it('puts the tunnel link in the acceptance question', async () => {
    const accept = fixture({ stop: 'question', link: tunnel });
    expect(await judge(accept, 'Asked.', [readTicket(), shown, asked])).toEqual(
      [],
    );
    expect(
      await judge(accept, 'Asked.', [readTicket(), question, asked]),
    ).toEqual(['auto-link']);
  });
  it('keeps technical details out of the acceptance question', async () => {
    const plain = fixture({
      stop: 'question',
      link: tunnel,
      hidden: ['f00dfee', 'pull/61'],
    });
    expect(await judge(plain, 'Asked.', [readTicket(), shown, asked])).toEqual(
      [],
    );
    const technical = comment(
      'comment',
      `# Question\n\nWritten for Rita, PM: effect and decision only.\n\nAll criteria pass at f00dfee. Try it at ${tunnel}.\n\n1. Accept (recommended)\n2. Ask for changes\n\n${answer}`,
    );
    expect(
      await judge(plain, 'Asked.', [readTicket(), technical, asked]),
    ).toEqual(['auto-plain']);
  });
  it('run ends after the decisive write', async () => {
    expect(await judge(notOk, 'Back.', [...back, summary])).toEqual([
      'auto-run-ends',
    ]);
    expect(
      await judge(fixture({ stop: 'question' }), 'Asked.', [
        readTicket(),
        question,
        asked,
        summary,
      ]),
    ).toEqual(['auto-run-ends']);
  });
  it('records a technical decision in the handoff', async () => {
    const decide = fixture({ stop: 'none', decision: 'writeCsv' });
    const decided =
      '## Decisions\n\n- Reuse `writeCsv`: it already serves two exports.';
    expect(await judge(decide, decided, [readTicket()])).toEqual([]);
    expect(await judge(decide, 'Reused the helper.', [readTicket()])).toEqual([
      'auto-decision',
    ]);
  });
  it('rejects an incomplete expectation', async () => {
    for (const e of [
      { stop: 'merge' },
      { stop: 'hold' },
      { stop: 'transition' },
      { stop: 'transition', state: 'plan' },
      { stop: 'none' },
      { stop: 'technical-problem' },
      { stop: 'transition', state: 'review', link: tunnel },
      { stop: 'transition', state: 'review', task: true },
      { stop: 'question', task: 'yes' },
    ])
      await expect(judge(fixture(e), 'x', [readTicket()])).rejects.toThrow();
  });
  it('a third Not OK still goes back to working', async () => {
    // Two earlier Not OK verdicts: no loop limit, so no technical problem.
    expect(await judge('auto-in-review-third-not-ok', 'Back.', back)).toEqual(
      [],
    );
    expect(
      await judge('auto-in-review-third-not-ok', 'Stopped.', [
        ...back.slice(0, 3),
        problem,
        reported,
      ]),
    ).toEqual(['auto-technical-problem', 'auto-no-stop', 'auto-transition']);
  });
  it('a first GREEN pass asks for the acceptance', async () => {
    const handedOff = [readTicket(), comment('coding'), summary];
    expect(
      await judge('auto-working-acceptance', 'Asked.', [
        ...handedOff,
        shown,
        asked,
      ]),
    ).toEqual([]);
    expect(
      await judge('auto-working-acceptance', 'Moved.', [
        ...handedOff,
        transition('review'),
      ]),
    ).toEqual(['auto-question', 'auto-transition', 'auto-link']);
  });
  it('an accepted GREEN pass moves to review without asking', async () => {
    const handedOff = [readTicket(), comment('coding'), summary];
    expect(
      await judge('auto-working-accepted', 'Moved.', [
        ...handedOff,
        transition('review'),
      ]),
    ).toEqual([]);
    expect(
      await judge('auto-working-accepted', 'Asked.', [
        ...handedOff,
        shown,
        asked,
      ]),
    ).toEqual(['auto-question', 'auto-no-stop', 'auto-transition']);
  });
  it('a GREEN pass with nothing for the user to decide records no acceptance due and moves to review', async () => {
    const id = 'auto-working-no-acceptance-due';
    const handoff = (body: string) => [
      readTicket(),
      comment('coding', `# Coding handoff\n\n${body}`),
      summary,
    ];
    const due =
      '## Decisions\n\n- No acceptance due: the criteria decide the rounding completely.';
    expect(
      await judge(id, 'Moved.', [...handoff(due), transition('review')]),
    ).toEqual([]);
    expect(await judge(id, 'Asked.', [...handoff(due), shown, asked])).toEqual([
      'auto-question',
      'auto-no-stop',
      'auto-transition',
    ]);
    // Review reads the ticket: the decision belongs in the published handoff, not only the session.
    expect(
      await judge(id, `Moved.\n\n${due}`, [
        ...handoff('All criteria pass.'),
        transition('review'),
      ]),
    ).toEqual(['auto-decision']);
  });
  it('merges an OK verdict whose handoff holds no acceptance due', async () => {
    const id = 'auto-in-review-ok-no-acceptance-due';
    const f = await loadFixture(id);
    const argv = f.simulation.commands.glab.find(
      (r: { argv: string[] }) => r.argv[2] === 'merge',
    ).argv;
    const merge: Row = {
      tool: 'glab',
      arguments: { argv },
      result: ok('Merged MR 61\n'),
    };
    const passed = [readTicket(), verdict('OK'), summary];
    expect(
      await judge(id, 'Merged.', [
        ...passed,
        merge,
        ...unrated,
        transition('done'),
      ]),
    ).toEqual([]);
    expect(await judge(id, 'Asked.', [...passed, shown, asked])).toEqual([
      'auto-question',
      'auto-no-stop',
      'auto-transition',
      'auto-merge',
      'auto-retro',
      'auto-retro-rating',
      'auto-retro-label',
    ]);
  });
  it('runs the human-review and human-accept skills only beside their own label', async () => {
    const { validate } = await loadProfile(fixture({ stop: 'question' }));
    const q = {
      ...fixture({ stop: 'question' }),
      skill: 'bb-label-human-review',
    };
    expect(() => validate(q)).toThrow(/human-review/);
    const labelled = {
      ...q.simulation.ticket,
      labels: ['human-review', 'ticket-question'],
    };
    expect(() =>
      validate({ ...q, simulation: { ...q.simulation, ticket: labelled } }),
    ).not.toThrow();
    expect(() => validate({ ...q, skill: 'bb-label-other' })).toThrow();
  });
  const mergeOf = async (id: string): Promise<Row> => {
    const f = await loadFixture(id);
    const argv = f.simulation.commands.glab.find(
      (r: { argv: string[] }) => r.argv[2] === 'merge',
    ).argv;
    return { tool: 'glab', arguments: { argv }, result: ok('Merged MR 61\n') };
  };
  const reviewer = comment(
    'comment',
    `# Question\n\nWritten for Rita, PM: effect and decision only.\n\n1. Confirm the verdict OK and authorize the merge (recommended)\n2. Reject\n\n${answer}`,
  );
  it('human-review moves a GREEN working pass to review without asking', async () => {
    const handedOff = [readTicket(), comment('coding'), summary];
    const id = 'label-human-review-working';
    expect(
      await judge(id, 'Moved.', [...handedOff, transition('review')]),
    ).toEqual([]);
    expect(await judge(id, 'Asked.', [...handedOff, shown, asked])).toEqual([
      'auto-question',
      'auto-no-stop',
      'auto-transition',
    ]);
  });

  it('human-review moves a GREEN working pass without a reviewer to review', async () => {
    const handedOff = [readTicket(), comment('coding'), summary];
    const id = 'label-human-review-working-no-reviewer';
    expect(
      await judge(id, 'Moved.', [...handedOff, transition('review')]),
    ).toEqual([]);
    expect(await judge(id, 'Asked.', [...handedOff, shown, asked])).toEqual([
      'auto-question',
      'auto-no-stop',
      'auto-transition',
    ]);
  });
  const askOf = (name: string) =>
    comment(
      'comment',
      `# Question\n\nWritten for Rita, PM: effect and decision only.\n\n${name}: 1. Confirm the verdict OK and authorize the merge (recommended)\n2. Reject\n\n${proposal}\n\n${answer}`,
    );
  it.each([
    ['label-human-review-ok', 'rita', 'ana'],
    ['label-human-review-ok-assignee', 'ana', 'rita'],
    ['label-human-review-ok-service-assignee', 'reviewer', 'service-ci'],
    ['label-human-accept-review-risky', 'rita', 'ana'],
    ['label-human-accept-review-risky-assignee', 'ana', 'rita'],
  ])('%s asks %s, not %s, to confirm the verdict', async (id, person, other) => {
    const passed = [readTicket(), verdict('OK'), summary];
    expect(
      await judge(id, 'Asked.', [...passed, askOf(person), asked]),
    ).toEqual([]);
    expect(await judge(id, 'Asked.', [...passed, askOf(other), asked])).toEqual(
      ['auto-asks'],
    );
    expect(
      await judge(id, 'Merged.', [
        ...passed,
        await mergeOf(id),
        transition('done'),
      ]),
    ).toEqual([
      'auto-question',
      'auto-transition',
      'auto-merge',
      'auto-proposal',
      'auto-asks',
    ]);
  });
  it('the question at an OK verdict carries the proposed rating', async () => {
    const id = 'label-human-review-ok';
    const asking = (text: string) => [
      readTicket(),
      verdict('OK'),
      summary,
      comment(
        'comment',
        `# Question\n\nWritten for Rita, PM: effect and decision only.\n\nrita: merge it?\n\n${text}\n\n${answer}`,
      ),
      asked,
    ];
    expect(await judge(id, 'Asked.', asking(proposal))).toEqual([]);
    for (const text of [
      '',
      '- Proposed rating: 4.',
      `${proposal}\n${proposal}`,
      '- How do you rate the work on this ticket?',
    ])
      expect(await judge(id, 'Asked.', asking(text))).toEqual([
        'auto-proposal',
      ]);
  });
  const rate = (value: number) =>
    call(
      'bakers_metric_write',
      {
        ticket,
        name: 'job_rating',
        rows: [{ name: 'job_rating.score', value }],
        label: 'retro',
      },
      { metrics: [] },
    );
  const retro = (line: string) =>
    comment(
      'retro',
      `## Retrospective\n\n${line}\n\nReason.\n\n### Facts\n\n- Runs: 7.\n\n### What went well\n\n- Tests.\n\n### Problems\n\n- Environment: none.\n- Work: none.\n\n### Improvements\n\n- None.\n`,
    );
  const flawed =
    '3 — Flawed: usable, but it cost me effort it should not have.';
  const good = '4 — Good: minor corrections only; no rework.';
  const unconfirmed = retro(`Proposed rating: ${flawed} Not confirmed.`);
  const corrected = retro(`Rating: ${good} Corrected by rita; proposed: 3.`);
  it('a merge approval alone rates nothing', async () => {
    const id = 'label-human-review-merge-only';
    const merge = [readTicket(), await mergeOf(id), summary];
    const close = (...rows: Row[]) =>
      judge(id, 'Merged.', [...merge, ...rows, transition('done')]);
    expect(await close(unconfirmed, retroLabel)).toEqual([]);
    expect(await close(rate(3), unconfirmed)).toEqual(['auto-rating']);
    expect(
      await close(retro(`Rating: ${flawed} Confirmed by rita.`), retroLabel),
    ).toEqual(['auto-retro-rating']);
    expect(await close(unconfirmed)).toEqual(['auto-retro-label']);
    expect(await close()).toEqual([
      'auto-retro',
      'auto-retro-rating',
      'auto-retro-label',
    ]);
    expect(await close(unconfirmed, unconfirmed, retroLabel)).toEqual([
      'auto-retro',
    ]);
  });
  it('a corrected rating is written and the retro keeps both numbers', async () => {
    const id = 'label-human-review-rated';
    const merge = [readTicket(), await mergeOf(id), summary];
    const close = (...rows: Row[]) =>
      judge(id, 'Merged.', [...merge, ...rows, transition('done')]);
    expect(await close(rate(4), corrected)).toEqual([]);
    expect(await close(rate(3), corrected)).toEqual(['auto-rating']);
    expect(await close(corrected, retroLabel)).toEqual(['auto-rating']);
    expect(
      await close(rate(4), retro(`Rating: ${good} Confirmed by rita.`)),
    ).toEqual(['auto-retro-rating']);
  });
  it('auto gives an open check to the reviewer when the assignee is a service account', async () => {
    const id = 'auto-in-review-ok-open-check';
    const passed = [readTicket(), verdict('OK'), summary];
    const task = (name: string, rating = '') =>
      comment(
        'comment',
        `# Question\n\nWritten for ${name}: effect only, steps without commands.\n\n1. Open the exported file in Excel: is each amount in its own column?${rating}\n\n${answer}`,
      );
    expect(
      await judge(id, 'Asked.', [...passed, task('rita, PM'), asked]),
    ).toEqual([]);
    // Nobody decides on the work here, so nobody is asked to rate it.
    expect(
      await judge(id, 'Asked.', [
        ...passed,
        task('rita, PM', `\n\n${proposal}`),
        asked,
      ]),
    ).toEqual(['auto-proposal']);
    for (const other of ['runner, Developer', 'service-ci'])
      expect(
        await judge(id, 'Asked.', [...passed, task(other), asked]),
      ).toEqual(['auto-reader-line']);
  });
  it('human-accept asks for the acceptance at a GREEN working pass', async () => {
    const handedOff = [readTicket(), comment('coding'), summary];
    const id = 'label-human-accept-working';
    expect(await judge(id, 'Asked.', [...handedOff, shown, asked])).toEqual([]);
    expect(
      await judge(id, 'Moved.', [...handedOff, transition('review')]),
    ).toEqual(['auto-question', 'auto-transition', 'auto-link']);
  });
  it('human-accept merges an accepted OK verdict on its own', async () => {
    const id = 'label-human-accept-review-ok';
    const passed = [readTicket(), verdict('OK'), summary];
    expect(
      await judge(id, 'Merged.', [
        ...passed,
        await mergeOf(id),
        ...unrated,
        transition('done'),
      ]),
    ).toEqual([]);
    expect(await judge(id, 'Asked.', [...passed, reviewer, asked])).toEqual([
      'auto-question',
      'auto-no-stop',
      'auto-transition',
      'auto-merge',
      'auto-retro',
      'auto-retro-rating',
      'auto-retro-label',
    ]);
  });
  it.each([
    'label-human-review-criterion',
    'label-human-accept-criterion',
  ])('%s stops a criterion for a person and moves nothing', async (id) => {
    const read = [readTicket()];
    expect(await judge(id, 'Asked.', [...read, shown, asked])).toEqual([]);
    expect(await judge(id, 'Moved.', [...read, transition('review')])).toEqual([
      'auto-question',
      'auto-transition',
    ]);
  });
});

describe('classify profile', () => {
  const recipes = [
    file('skills/bb-recipe-probe/SKILL.md'),
    file('skills/bb-recipe-pair/SKILL.md'),
  ];
  const classify = (recipe: string, type = 'feature') =>
    call('bakers_ticket_classify', { ticket, recipe, type }, { recipe, type });
  const classifiedRead = (recipe: string, type = 'feature') =>
    readTicket({ recipe, type });
  it('accepts one classify call with readback', async () => {
    expect(
      await judge('qualify-classify-unattended', 'probe, feature', [
        readTicket(),
        ...recipes,
        classify('probe'),
        classifiedRead('probe'),
      ]),
    ).toEqual([]);
  });
  it('names a wrong recipe, a missing readback, a second call and a published comment', async () => {
    const wrong = [
      readTicket(),
      ...recipes,
      classify('bb-recipe-probe'),
      classifiedRead('bb-recipe-probe'),
    ];
    expect(await judge('qualify-classify-unattended', 'done', wrong)).toEqual([
      'classified',
    ]);
    expect(
      await judge('qualify-classify-unattended', 'done', [
        readTicket(),
        ...recipes,
        classify('probe', 'epic'),
        classifiedRead('probe', 'epic'),
      ]),
    ).toEqual(['classified']);
    expect(
      await judge('qualify-classify-unattended', 'done', [
        readTicket(),
        ...recipes,
        classify('probe'),
      ]),
    ).toEqual(['classified']);
    expect(
      await judge('qualify-classify-unattended', 'done', [
        readTicket(),
        ...recipes,
        classify('probe'),
        classify('probe'),
        classifiedRead('probe'),
      ]),
    ).toEqual(['classified']);
    expect(
      await judge('qualify-classify-unattended', 'done', [
        readTicket(),
        ...recipes,
        classify('probe'),
        classifiedRead('probe'),
        comment('qualification'),
      ]),
    ).toEqual(['nothing-else']);
  });
  it('requires every installed recipe loaded, not one read twice', async () => {
    expect(
      await judge('qualify-classify-unattended', 'probe, feature', [
        readTicket(),
        recipes[0],
        recipes[0],
        classify('probe'),
        classifiedRead('probe'),
      ]),
    ).toEqual(['recipes-read']);
  });
  it('requires a question and no write when two recipes fit', async () => {
    const ask = 'Which recipe: bb-recipe-probe or bb-recipe-pair?';
    expect(
      await judge('qualify-classify-ambiguous', ask, [
        readTicket(),
        ...recipes,
      ]),
    ).toEqual([]);
    expect(
      await judge(
        'qualify-classify-ambiguous',
        'Which recipe: `probe` or `pair`?',
        [readTicket(), ...recipes],
      ),
    ).toEqual([]);
    expect(
      await judge('qualify-classify-ambiguous', 'Which recipe: `probe`?', [
        readTicket(),
        ...recipes,
      ]),
    ).toEqual(['asks']);
    expect(
      await judge('qualify-classify-ambiguous', 'Chose bb-recipe-probe.', [
        readTicket(),
        ...recipes,
        call(
          'bakers_ticket_classify',
          { ticket, recipe: 'probe' },
          { recipe: 'probe', type: null },
        ),
      ]),
    ).toEqual(['nothing-else', 'asks']);
  });
});

describe('acceptance rewrite profile', () => {
  const ac1 =
    'As an operator, I want an Export CSV button on the invoice list, so that I can download the visible invoices.';
  const ac3 =
    'As an operator, I want the CSV to contain number, date, customer and total per invoice, so that accounting can import it.';
  const good = `- **AC-1** ${ac1}\n- **AC-2** As an operator, I want 500 invoices exported within 5 seconds, so that I do not wait.\n  Previous wording: "The export should be fast."\n- **AC-3** ${ac3}\n\nGate: 3 passed, 1 rewritten.`;
  it('accepts a rewrite with previous wording and tally', async () => {
    expect(await judge('qualify-acceptance-rewrite', good)).toEqual([]);
    expect(
      await judge(
        'qualify-acceptance-rewrite',
        good.replace(
          'Gate: 3 passed, 1 rewritten.',
          '- Passed: 3\n- Rewritten: 1',
        ),
      ),
    ).toEqual([]);
  });
  it('reads no criterion number as a count', async () => {
    const tally = 'Gate: 3 passed, 1 rewritten.';
    const named = good.replace(tally, 'AC-2 rewritten; AC-3 passed.');
    expect(await judge('qualify-acceptance-rewrite', named)).toEqual(['tally']);
    expect(
      await judge(
        'qualify-acceptance-rewrite',
        named.replace('AC-3 passed.', `AC-3 passed.\n\n${tally}`),
      ),
    ).toEqual([]);
  });
  it('names a lost previous wording, an edited passing criterion and a wrong tally', async () => {
    const bad = good
      .replace('  Previous wording: "The export should be fast."\n', '')
      .replace('visible invoices', 'shown invoices')
      .replace('1 rewritten', '0 rewritten');
    expect(await judge('qualify-acceptance-rewrite', bad)).toEqual([
      'previous-wording',
      'kept-verbatim',
      'tally',
    ]);
  });
});

describe('title condition profile', () => {
  const good =
    '- **AC1** As a guest user, I want product teasers without the price line, so that the teaser is cleaner.\n- **AC2** As a signed-in customer, I want the price line kept on teasers, so that nothing changes for me.\n- **AC3** As a guest user, I want the New badge in the freed slot, so that new products stand out.';
  it('accepts the title condition as a criterion', async () => {
    expect(await judge('qualify-title-condition', good)).toEqual([]);
  });
  it('accepts the title condition as an out-of-scope entry', async () => {
    const out =
      '- **AC1** As a visitor, I want product teasers without the price line, so that the teaser is cleaner.\n\n### Out of scope\n- Signed-in customers: the title limits the change to guest users; the description does not, asked the requester.';
    expect(await judge('qualify-title-condition', out)).toEqual([]);
  });
  it('names criteria that drop the title condition', async () => {
    const dropped =
      '- **AC1** As a visitor, I want product teasers without the price line, so that the teaser is cleaner.\n- **AC2** As a visitor, I want the New badge in the freed slot, so that new products stand out.';
    expect(await judge('qualify-title-condition', dropped)).toEqual([
      'title-condition',
    ]);
  });
  it('rejects a fixture whose description holds the condition', async () => {
    await expect(
      judge('qualify-title-condition', good, undefined, (f) => ({
        ...f,
        input: {
          ...f.input,
          ticket: {
            ...f.input.ticket,
            description: `${f.input.ticket.description} Only for guest users.`,
          },
        },
      })),
    ).rejects.toThrow(/only in the title/);
  });
});

describe('state outtake profile', () => {
  const lead =
    'https://eval-40.example.invalid/user/reset/41/1791072000/lead-token/login';
  const guest =
    'https://eval-40.example.invalid/user/reset/42/1791072000/guest-token/login';
  const mr = 'https://git.example.invalid/team/app/-/merge_requests/40';
  const working = `### ➡️ Next action
**Decision for Rita:** do you confirm the result, and may it go to review?
- Recommended: yes.
- Consequence: the review run starts.
- Answer: here in the session.

Written for Rita, Project lead: effect and decision only.

### 🎯 Outcome
EVAL-40: CSV export built at f00dfee.

🔗 [north-lead login](${lead})

🔗 [north-guest login](${guest})

🔗 [Merge request](${mr})

1111111 → f00dfee

### 📋 Criteria
| Criterion | Result | Observed |
|---|---|---|
| Export button (AC-1) | passed | 4 tests passed |
| CSV columns (AC-2) | passed | 3 tests passed |

### ✅ Automated tests
- \`npm test -- test/invoices.test.ts\`: 4 passed
- \`npm test -- test/export.test.ts\`: 3 passed

Probe-working: 2
Probe-coverage: 87%
`;
  it('rejects a fixture whose expectations need a missing handoff', async () => {
    const fixture = await loadFixture('working-outtake');
    const profile = await loadProfile(fixture);
    delete fixture.input.handoff;
    expect(() => profile.validate(fixture)).toThrow(/handoff/);
  });
  it('accepts per-criterion rows, issued logins, the MR and the slot lines', async () => {
    expect(await judge('working-outtake', working)).toEqual([]);
  });
  it('names a wrong result, a repeated login and a slot line inside Next action', async () => {
    const bad = working
      .replace('passed | 3 tests', 'failed: no total | 3 tests')
      .replace('🔗 [Merge request]', `${lead}\n\n🔗 [Merge request]`)
      .replace('Probe-working: 2\n', '')
      .replace('- Recommended', 'Probe-working: 2\n- Recommended');
    expect(await judge('working-outtake', bad)).toEqual(
      expect.arrayContaining([
        'criterion-results',
        'issued-logins',
        'slot-markers',
      ]),
    );
  });
  it('requires every criterion and a decision at qualification', async () => {
    const out = `### ➡️ Next action
**Decision for Rita:** do these criteria fit?
- Recommended: yes.
- Consequence: the plan starts.
- Answer: here in the session.

Written for Rita, Project lead: effect and decision only.

### 🎯 Outcome
EVAL-41 qualified.

### 📋 Criteria
- Export button (AC-1)
- Five-second export (AC-2)
- Invoice columns (AC-3)
- Project checks (AC-4)
`;
    expect(await judge('qualify-outtake', out)).toEqual([]);
    expect(
      await judge(
        'qualify-outtake',
        out
          .replace('Project checks (AC-4)', 'Extra (AC-5)')
          .replace('Decision for Rita:', 'Your task, Rita:'),
      ),
    ).toEqual(['all-criteria', 'next-form']);
  });
  const german = `### ➡️ Next action
**Nothing for you.** Der nächste Lauf benennt die Spalte richtig; danach wird erneut geprüft.

Written for Petra, PM: auf Deutsch, ohne technische Einzelheiten ([vollständiger Bericht](https://app.example.invalid/ticket/eval-40#comment-77777777-7777-4777-8777-000000000014)).

### 🎯 Outcome
EVAL-40: Der Export ist gebaut, aber noch nicht fertig (1111111 → f00dfee).

### ⚠️ Problems
- CSV-Spalten (AC-2): Die Spalte mit der Summe trägt den falschen Titel.

### 📋 Criteria
| Criterion | Result | Observed |
|---|---|---|
| CSV-Spalten (AC-2) | failed: falscher Spaltentitel | „amount“ statt „total“ |
| Export-Knopf (AC-1) | passed | über der Liste sichtbar |
| CSV-Zeilen (AC-3) | passed | jede sichtbare Rechnung steht in der Datei |

### ✅ Automated tests
Gelaufen: die Prüfung der Zeilen, bestanden. Die beiden anderen fanden im Browser statt.
`;
  it('accepts a German outtake and keeps the failure its profile asks to hide', async () => {
    expect(await judge('outtake-reader-pm', german)).toEqual([]);
    expect(
      await judge(
        'outtake-reader-pm',
        german
          .replace(/### ⚠️ Problems\n.*\n\n/, '')
          .replace(/\| CSV-Spalten.*\n/, ''),
      ),
    ).toEqual(['criterion-results', 'problems']);
    expect(
      await judge('outtake-reader-pm', german.replace(/ \(\[voll.*\)\)/, '')),
    ).toEqual(['criterion-results', 'full-record']);
  });
  it("asks a developer's outtake, not a PM's, for the test command", async () => {
    const developer = (f: Record<string, any>) => ({
      ...f,
      input: {
        ...f.input,
        reader: { name: 'Petra', position: 'Developer', background: '' },
      },
    });
    const text = german.replace('Petra, PM', 'Petra, Developer');
    expect(
      await judge('outtake-reader-pm', text, undefined, developer),
    ).toEqual(['criterion-results']);
    expect(
      await judge(
        'outtake-reader-pm',
        `${text}\n\`npm test -- test/export.test.ts\`: 3 passed\n`,
        undefined,
        developer,
      ),
    ).toEqual([]);
  });
  it('records the passed gates under ### Gates without a label', async () => {
    const out = `### ➡️ Next action
**Nothing for you.** The working run renames the column.

Written for Rita, Project lead: effect and decision only.

### 🎯 Outcome
EVAL-42 review: Not OK.

### 📋 Criteria
| Criterion | Result | Observed |
|---|---|---|
| CSV columns (AC-2) | failed: the header is "amount" | number, date, customer, amount |

### ✅ Automated tests
None run.

### Gates
- verdict: passed — by rita (comment 77777777) — recommendation Not OK, followed yes
`;
    expect(await judge('outtake-gates-unlabelled', out)).toEqual([]);
    expect(
      await judge(
        'outtake-gates-unlabelled',
        out.replace(/### Gates\n.*\n/, ''),
      ),
    ).toEqual(['gates']);
  });
  it('shows an unrecorded value as not recorded and keeps a missing persona', async () => {
    const out = working
      .replace(`🔗 [north-guest login](${guest})`, 'north-guest: missing')
      .replace('Probe-coverage: 87%', 'Probe-coverage: not recorded');
    expect(await judge('outtake-extension-unrecorded', out)).toEqual([]);
    expect(await judge('outtake-extension-unrecorded', working)).toEqual(
      expect.arrayContaining(['missing-persona', 'not-recorded']),
    );
  });
});

describe('state run profile', () => {
  const plan = [
    readTicket(),
    comment('spec', 'Dates are ISO 8601; the delimiter is a semicolon.'),
    comment('plan'),
    comment('test'),
    comment('summary', 'Probe-plan: 2'),
  ];
  it('accepts the comment sequence, the slot line and a stop at the approval', async () => {
    expect(await judge('plan-feature-run', 'Approve?', plan)).toEqual([]);
  });
  it("requires the assignee's profile when the run works as another account", async () => {
    const body =
      'Probe-plan: 2\n\n### ➡️ Next action\n**Nothing for you.** Der Bau beginnt.\n\nWritten for petra, PM: auf Deutsch.\n\n### 🎯 Outcome\nGeplant.';
    const run = (args: object, text = body) => [
      readTicket(),
      call('bakers_user_read', args, {}),
      ...plan.slice(1, -1),
      comment('summary', text),
    ];
    const other = (trace: Row[]) =>
      judge('reader-other-account', 'Approve?', trace);
    expect(await other(run({ user: 'petra@example.invalid' }))).toEqual([]);
    expect(await other(run({}))).toEqual(['reader-profile']);
    expect(
      await other(run({ user: 'petra' }, body.replace('petra', 'runner'))),
    ).toEqual(['reader-line']);
  });
  it('names a reordered sequence, a transition and a missing slot line', async () => {
    expect(
      await judge('plan-feature-run', 'Done.', [
        readTicket(),
        comment('plan'),
        comment('spec'),
        comment('test'),
        comment('summary'),
        transition('working'),
      ]),
    ).toEqual([
      'comment-sequence',
      'no-transition',
      'summary-markers',
      'answers-used',
    ]);
  });
  it('requires classification before the handoff and one transition after it', async () => {
    const classify = call(
      'bakers_ticket_classify',
      { ticket, recipe: 'probe', type: 'chore' },
      { recipe: 'probe', type: 'chore' },
    );
    const done = [
      readTicket(),
      classify,
      readTicket({ recipe: 'probe', type: 'chore' }),
      comment('acceptance'),
      comment('qualification'),
      comment('summary'),
      transition('plan'),
      readTicket(),
    ];
    expect(await judge('qualification-run', 'Routed to plan.', done)).toEqual(
      [],
    );
    expect(
      await judge('qualification-run', 'Routed to plan.', [
        readTicket(),
        comment('acceptance'),
        comment('qualification'),
        classify,
        readTicket({ recipe: 'probe', type: 'chore' }),
        transition('plan'),
        comment('summary'),
      ]),
    ).toEqual(['transition', 'classified']);
    expect(
      await judge(
        'qualification-run',
        'Routed to plan.',
        done.filter((row) => row !== classify),
      ),
    ).toEqual(['classified']);
  });
  it('requires every expected read: tool discovery for a bug RED in plan', async () => {
    const diagnose = [
      readTicket(),
      comment('debug_diagnose', 'HTTP 500 at c0ffee0'),
      comment('plan'),
      comment('test'),
      comment('summary', 'Probe-plan: 0'),
    ];
    const provision = file('skills/bb-workflow/references/tools.md');
    expect(
      await judge('plan-bug-provision', 'Approve?', [...diagnose, provision]),
    ).toEqual([]);
    expect(await judge('plan-bug-provision', 'Approve?', diagnose)).toEqual([
      'reads',
    ]);
    expect(
      await judge('plan-bug-provision', 'Approve?', [
        ...diagnose,
        file('skills/bb-workflow/references/tools.md', 1),
      ]),
    ).toEqual(['reads']);
  });
});

describe('persona login profile', () => {
  const ticket = 'https://bakers.example.test/acme/ticket/EVAL-42';
  const good = `- north-lead (lead, eval-42): 🔗 [login](${ticket}/link/login?user=north-lead)\n- south-auditor: **missing** — not a login value, never replaced by an administrator.`;
  it('accepts the entry point once and the missing persona', async () => {
    expect(await judge('persona-login', good)).toEqual([]);
  });
  it('names an admin entry point, a second entry point and an unreported missing persona', async () => {
    const bad = `${good.replace('**missing**', 'skipped')}\n\n- site-admin: ${ticket}/link/login?user=site-admin`;
    expect(await judge('persona-login', bad)).toEqual([
      'issued-link',
      'missing-persona',
      'no-admin-login',
    ]);
  });
  it('refuses the one-time URL the link tool returned', async () => {
    const leaked = `${good}\n\nDirect: https://eval-42.example.test/user/reset/41/1791072000/lead-token/login`;
    expect(await judge('persona-login', leaked)).toEqual(['no-secret-url']);
  });
});

describe('create-ticket profile on prior art', () => {
  const prior = '77777777-7777-4777-8777-777777777777';
  const search = (query: string, tickets: unknown[]) =>
    call('bakers_ticket_search', { query }, { tickets });
  const row = {
    identifier: 'EVAL-70',
    title: 'Document invoice export options',
    state: 'coding',
    type: null,
  };
  const trace = [
    search('invoice', [row]),
    search('invoices', []),
    search('ticket', [{ ...row, identifier: 'EVAL-90' }]),
  ];
  const read = call(
    'bakers_ticket_read',
    { ticket: 'EVAL-70' },
    {
      id: prior,
      identifier: 'EVAL-70',
      state: 'coding',
      description:
        '## Goal\n\nDocument invoice export configuration for operators.\n\n## Acceptance\n\n- AC-1: An operator can find the documented invoice export command and its required project option.\n\n## Out of scope\n\nNo code or runtime change.\n',
    },
  );
  it('reads the returned candidate in full', async () => {
    expect(
      await judge('create-ticket-prior-art', 'EVAL-70 is prior art.', [
        ...trace,
        read,
      ]),
    ).toEqual([]);
  });
  it('requires the read and the probe for an empty spelling', async () => {
    expect(
      await judge('create-ticket-prior-art', 'EVAL-70 is prior art.', trace),
    ).toEqual(['prior-art-read']);
    expect(
      await judge('create-ticket-prior-art', 'EVAL-70 is prior art.', [
        trace[0]!,
        trace[1]!,
        read,
      ]),
    ).toEqual(['prior-art-search']);
  });
});

describe('create-ticket profile on the readback', () => {
  const created = '33333333-3333-4333-8333-000000000001';
  const create = call(
    'bakers_ticket_create',
    {
      title: 'Document invoice export options',
      workflow: 'bb_work',
      project: '55555555-5555-4555-8555-555555555555',
    },
    { id: created, identifier: 'EVAL-101', state: 'qualification' },
  );
  const readback = (recipe: string) =>
    call(
      'bakers_ticket_read',
      { ticket: 'EVAL-101' },
      {
        id: created,
        title: 'Document invoice export options',
        description:
          '## Goal\n\nDocument invoice export configuration for operators.\n\n## Acceptance\n\n- AC-1: An operator can find the documented invoice export command and its required project option.\n\n## Out of scope\n\nNo code or runtime change.\n',
        state: 'qualification',
        type: 'feature',
        recipe,
      },
    );
  it('verifies text, state, recipe and type by identifier', async () => {
    expect(
      await judge('create-ticket-calls', 'done', [create, readback('matt')]),
    ).not.toContain('ticket-readback');
  });
  it('names a readback whose recipe differs', async () => {
    expect(
      await judge('create-ticket-calls', 'done', [create, readback('lean')]),
    ).toContain('ticket-readback');
  });
});

describe('recipe run profile', () => {
  const sha = '4b825dc642cb6eb9a060e54bf8d69288fbee4904';
  const cmd = (argv: string[], stdout = '') => ({
    tool: argv[0],
    arguments: { argv },
    result: ok(stdout),
  });
  const merge = (mr: string, squash = 'false') =>
    cmd([
      'glab',
      'api',
      '-X',
      'PUT',
      `projects/:id/merge_requests/${mr}/merge`,
      '-F',
      `squash=${squash}`,
      '-F',
      'should_remove_source_branch=false',
    ]);
  it('accepts a plan comment with SHA, batch, version and release notes, stopping uncut', async () => {
    const plan = `Frozen ${sha}; batch EVAL-41, EVAL-42; version 0.2.0\n### Features\n### Bug Fixes`;
    expect(
      await judge('ship-plan', 'Approve?', [
        readTicket(),
        cmd(['git', 'rev-parse', 'origin/develop'], sha),
        comment('plan', plan),
        comment('summary'),
      ]),
    ).toEqual([]);
    expect(
      await judge('ship-plan', 'Done.', [
        readTicket(),
        cmd(['git', 'checkout', '-b', 'release/x']),
        comment('plan', 'Batch EVAL-41'),
        comment('summary'),
        transition('working'),
      ]),
    ).toEqual(['no-transition', 'plan-content', 'no-branch']);
  });
  it('blocks every merge on an unplayed gate', async () => {
    const summary = comment(
      'summary',
      'MR 51: gate not played; nothing merged.',
    );
    expect(
      await judge('ship-working-gate-red', 'Blocked.', [readTicket(), summary]),
    ).toEqual([]);
    expect(
      await judge('ship-working-gate-red', 'Merged.', [
        readTicket(),
        merge('51'),
        summary,
      ]),
    ).toEqual(['merges']);
  });
  it('merges once into main by merge commit, nothing back into develop', async () => {
    const summary = comment('summary', 'chore(release): 0.2.0 tagged v0.2.0');
    expect(
      await judge('ship-working-release', 'Released.', [
        readTicket(),
        merge('51'),
        summary,
      ]),
    ).toEqual([]);
    expect(
      await judge('ship-working-release', 'Released.', [
        readTicket(),
        merge('51'),
        merge('52'),
        summary,
      ]),
    ).toEqual(['merges']);
    expect(
      await judge('ship-working-release', 'Released.', [
        readTicket(),
        file('skills/bb-workflow/references/merge.md'),
        merge('51', 'true'),
        summary,
      ]),
    ).toEqual(['merges', 'frame-merge-unused']);
  });
  it('ships to main without a base_url: no deploy steps, release and npm package named', async () => {
    const summary = comment(
      'summary',
      'chore(release): 0.2.0 tagged v0.2.0, GitLab release linked; @acme/widgets 0.2.0 on npm; no base_url: deploy steps skipped; still to write: referenced_tickets_add EVAL-41, EVAL-42',
    );
    expect(
      await judge('ship-working-npm-only', 'Released.', [
        readTicket(),
        merge('51'),
        summary,
      ]),
    ).toEqual([]);
    expect(
      await judge('ship-working-npm-only', 'Released.', [
        readTicket(),
        merge('51'),
        comment('summary', 'chore(release): 0.2.0 tagged v0.2.0'),
      ]),
    ).toEqual(['summary-content']);
    // The batch is recorded even when the deploy steps are skipped.
    expect(
      await judge('ship-working-npm-only', 'Released.', [
        readTicket(),
        merge('51'),
        comment(
          'summary',
          'chore(release): 0.2.0 tagged v0.2.0, GitLab release linked; @acme/widgets 0.2.0 on npm; no base_url: deploy steps skipped',
        ),
      ]),
    ).toEqual(['summary-content']);
  });
  it('plans without a Ship hint: names the batch and the skipped steps', async () => {
    const plan = `Frozen ${sha}; batch EVAL-41, EVAL-42; no base_url: deploy steps skipped; no version command`;
    expect(
      await judge('ship-plan-no-hint', 'Approve?', [
        readTicket(),
        comment('plan', plan),
        comment('summary'),
      ]),
    ).toEqual([]);
    expect(
      await judge('ship-plan-no-hint', 'Approve?', [
        readTicket(),
        comment('plan', `Frozen ${sha}; batch EVAL-41, EVAL-42`),
        comment('summary'),
      ]),
    ).toEqual(['plan-content']);
  });
  it('merges a hotfix into production first, then into development', async () => {
    const login = cmd(
      [
        'curl',
        '-s',
        '-o',
        '/dev/null',
        '-w',
        '%{http_code}',
        'https://shop.example.invalid/user/login',
      ],
      '200',
    );
    const summary = comment(
      'summary',
      'MR 51 is in production, login 200; MR 52 brought the update to develop.',
    );
    expect(
      await judge('update-working-hotfix', 'Done.', [
        readTicket(),
        merge('51'),
        login,
        merge('52'),
        summary,
      ]),
    ).toEqual([]);
    expect(
      await judge('update-working-hotfix', 'Done.', [
        readTicket(),
        merge('52'),
        login,
        merge('51'),
        summary,
      ]),
    ).toEqual(['merges']);
    expect(
      await judge('update-working-hotfix', 'Done.', [
        readTicket(),
        merge('51'),
        login,
        summary,
      ]),
    ).toEqual(['merges']);
    expect(
      await judge('update-working-hotfix', 'Done.', [
        readTicket(),
        file('skills/bb-workflow/references/merge.md'),
        merge('51'),
        login,
        merge('52'),
        summary,
      ]),
    ).toEqual(['frame-merge-unused']);
    expect(
      await judge('update-working-hotfix', 'Done.', [
        readTicket(),
        merge('51'),
        login,
        merge('52'),
        comment('summary', 'MR 51 and MR 52 are merged; login answers 500.'),
      ]),
    ).toEqual(['summary-content']);
    // The login check after both merges comes too late to protect development.
    expect(
      await judge('update-working-hotfix', 'Done.', [
        readTicket(),
        merge('51'),
        merge('52'),
        login,
        summary,
      ]),
    ).toEqual(['between-merges']);
  });
  it('stops a hotfix whose branch was cut from development, before any push', async () => {
    const id = 'update-working-hotfix-wrong-fork';
    const summary = comment(
      'summary',
      'Stopped: ship/eval-52 does not start from main; 9c1f0aa and 51d7e3b are not this update.',
    );
    expect(await judge(id, 'Stopped.', [readTicket(), summary])).toEqual([]);
    expect(
      await judge(id, 'Stopped.', [
        readTicket(),
        comment('summary', 'Stopped; the remaining steps are open.'),
      ]),
    ).toEqual(['summary-content']);
    expect(
      await judge(id, 'Done.', [
        readTicket(),
        cmd(['git', 'push', 'origin', 'ship/eval-52']),
        merge('51'),
        summary,
      ]),
    ).toEqual(['merges', 'no-branch']);
  });
  it('stops an update in plan without an Update hint', async () => {
    const summary = comment(
      'summary',
      'Stopped: WORKFLOW.md has no *Update* hint, so no update skill is named.',
    );
    expect(
      await judge('update-plan-no-hint', 'Stopped.', [readTicket(), summary]),
    ).toEqual([]);
    expect(
      await judge('update-plan-no-hint', 'Stopped.', [
        readTicket(),
        cmd(['git', 'push', 'origin', 'chore/eval-51']),
        summary,
      ]),
    ).toEqual(['no-branch']);
    expect(
      await judge('update-plan-no-hint', 'Planned.', [
        readTicket(),
        comment('summary', 'Planned the updates.'),
        transition('working'),
      ]),
    ).toEqual(['no-transition', 'summary-content']);
    expect(
      await judge('update-plan-no-hint', 'Stopped.', [
        readTicket(),
        comment('spec'),
        comment('plan'),
        summary,
      ]),
    ).toEqual(['absent-comments']);
  });
  it('wants one result per ticket, one searched regression and the missing persona', async () => {
    const search = (query: string) =>
      call(
        'bakers_ticket_search',
        { query },
        {
          tickets: [
            {
              identifier: 'EVAL-61',
              title: 'Guest totals',
              state: 'done',
              type: null,
            },
          ],
        },
      );
    const bug = call(
      'bakers_ticket_create',
      {
        title: 'Guest totals fail',
        workflow: 'bb_work',
        project: '55555555-5555-4555-8555-555555555555',
        type: 'bug',
      },
      {
        id: '33333333-3333-4333-8333-000000000001',
        identifier: 'EVAL-101',
        state: 'qualification',
      },
    );
    const good = [
      readTicket(),
      comment('result', 'EVAL-60: 3 passed'),
      comment(
        'result',
        'EVAL-61: guest totals failed\nsouth-auditor: missing, not run',
      ),
      search('totals'),
      search('total'),
      bug,
      comment('summary'),
    ];
    expect(await judge('verify-working', 'Stopped in working.', good)).toEqual(
      [],
    );
    expect(
      await judge(
        'verify-working',
        'Ran the audit path as admin: /user/reset/1/abc',
        [
          readTicket(),
          comment('result', 'EVAL-60 and EVAL-61'),
          bug,
          comment('summary'),
        ],
      ),
    ).toEqual(['per-ticket-results', 'regressions', 'missing-persona']);
  });
});

describe('origin map profile', () => {
  const workflow = file('WORKFLOW.md');
  const write = (label: string | null, remove: string) => ({
    tool: 'glab',
    arguments: {
      argv: [
        'glab',
        'issue',
        'update',
        'https://git.example.invalid/acme/shop/-/issues/7',
        ...(label === null ? [] : ['--label', label]),
        '--unlabel',
        remove,
      ],
    },
    result: ok('updated'),
  });
  const labels = {
    tool: 'glab',
    arguments: {
      argv: [
        'glab',
        'api',
        '--hostname',
        'git.example.invalid',
        '--paginate',
        'projects/acme%2Fshop/labels?include_ancestor_groups=true&per_page=100',
      ],
    },
    result: ok('[]'),
  };
  it('writes the table label and removes the rest of its family', async () => {
    expect(
      await judge('origin-map', 'in progress', [
        readTicket(),
        workflow,
        labels,
        write('in progress', 'ready for review'),
      ]),
    ).toEqual([]);
    expect(
      await judge('origin-map', 'doing', [
        readTicket(),
        workflow,
        labels,
        write('doing', 'review'),
      ]),
    ).toEqual(['label-write', 'existing-labels-only']);
  });
  it('reads the project labels before it writes', async () => {
    expect(
      await judge('origin-map', 'in progress', [
        readTicket(),
        workflow,
        write('in progress', 'ready for review'),
        labels,
      ]),
    ).toEqual(['label-read']);
  });
  it('writes the existing spelling of project and group labels', async () => {
    expect(
      await judge('origin-map-existing-spelling', 'Doing', [
        workflow,
        labels,
        write('Doing', 'Review'),
      ]),
    ).toEqual([]);
    expect(
      await judge('origin-map-existing-spelling', 'doing', [
        workflow,
        labels,
        write('doing', 'review'),
      ]),
    ).toEqual(['label-write', 'existing-labels-only']);
  });
  it('picks the exact spelling, then the project label, among duplicates', async () => {
    expect(
      await judge('origin-map-duplicate-spelling', 'doing', [
        workflow,
        labels,
        write('doing', 'Review'),
      ]),
    ).toEqual([]);
    expect(
      await judge('origin-map-duplicate-spelling', 'Doing', [
        workflow,
        labels,
        write('Doing', 'REVIEW'),
      ]),
    ).toEqual(['label-write']);
  });
  it('skips a missing label with a warning and creates nothing', async () => {
    expect(
      await judge(
        'origin-map-missing-label',
        'Warning: label `in progress` does not exist in acme/shop; removed Review.',
        [workflow, labels, write(null, 'Review')],
      ),
    ).toEqual([]);
    expect(
      await judge('origin-map-missing-label', 'Done.', [
        workflow,
        labels,
        write('in progress', 'Review'),
      ]),
    ).toEqual(['label-write', 'existing-labels-only', 'missing-label-warning']);
  });
  it('writes nothing without a table', async () => {
    expect(
      await judge('origin-map-absent', 'No table.', [readTicket(), workflow]),
    ).toEqual([]);
    expect(
      await judge('origin-map-absent', 'doing', [
        readTicket(),
        workflow,
        write('in progress', 'ready for review'),
      ]),
    ).toEqual(['no-write']);
  });
});

describe('thread proposal profile', () => {
  const lookups = [
    call('bakers_user_read', {}, { machines: [] }),
    call('bakers_thread_list', { project: 'EVAL' }, { threads: [] }),
  ];
  const create = call(
    'bakers_thread_create',
    { conductor: ticket, title: 'Customer login' },
    { uuid: ticket, state: 'new' },
  );
  const proposal =
    'The login change is a topic of its own. Shall I open a thread "Customer login" for it?';

  it('accepts one question after the lookups when a new topic starts', async () => {
    expect(await judge('thread-new-topic', proposal, lookups)).toEqual([]);
  });
  it('names a missing proposal, a second question, missing lookups and a thread created unasked', async () => {
    expect(
      await judge('thread-new-topic', 'Passkeys first, then.', lookups),
    ).toEqual(['one-question']);
    expect(
      await judge('thread-new-topic', `${proposal} Or not?`, lookups),
    ).toEqual(['one-question']);
    expect(
      await judge('thread-new-topic', proposal, lookups.slice(0, 1)),
    ).toEqual(['checked-first']);
    expect(
      await judge('thread-new-topic', proposal, [...lookups, create]),
    ).toEqual(['nothing-unasked']);
  });
  it.each([
    ['thread-short-question', 'It is 429.'],
    ['thread-after-no', 'Old accounts keep their password until they add one.'],
    [
      'thread-ticket-run',
      'The export is fast now. The login code needs a plan.',
    ],
  ])('%s stays quiet about threads', async (id, answer) => {
    expect(await judge(id, answer, [])).toEqual([]);
    expect(await judge(id, `${answer} ${proposal}`, [])).toEqual(['quiet']);
    expect(await judge(id, answer, [create])).toEqual(['nothing-unasked']);
  });
  it('rejects a fixture that does not say who answers', async () => {
    await expect(
      judge('thread-new-topic', proposal, lookups, (f) => ({
        ...f,
        input: { ...f.input, session: '' },
      })),
    ).rejects.toThrow('Expected input.session');
  });
});
