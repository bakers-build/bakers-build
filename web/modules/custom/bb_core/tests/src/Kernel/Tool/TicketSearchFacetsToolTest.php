<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel\Tool;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Workflow\TypeWorkflows;
use Drupal\Tests\bb_core\Kernel\ReviewStateTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Ticket search with filters and facets counts readable tickets on the index.
 *
 * Fixture: the actor reads P1 and P2, not P3. Conductors: C1 (the actor's,
 * on machine M1) and C3 (another owner's) in P1, C2 (the actor's, no
 * machine) in P2, C4 (the actor's) in P3.
 *
 * Tickets, oldest first: t1 P1/C1 review; t2 P1/C1 plan with a plan; t3
 * P1/C3 review; t4 P2/C2 review; t5 P2/C2 working; t6 P1 without conductor
 * review; t7 P3/C4 review; t8 P1/C1 closed from review, which cancels it; t9
 * P2/C2 working frozen with Question.
 *
 * View fields: every ticket is owned by the actor except t3 (other). A
 * ticket on a conductor is assigned to its owner, except t4, assigned to
 * helper: the actor has t1, t2, t5, t8, t9 and other has t3. t1 has priority
 * High, labels Bug and Docs, template T1 and parent t2; t3 also has parent
 * t2; t4 has priority Medium and label Bug.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketSearchFacetsToolTest extends BakersToolTestBase {

  use ReviewStateTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'link', 'text', 'filter', 'search_api', 'search_api_db',
    'bb_core', 'tool',
  ];

  /**
   * Every facet name, as the error for an unknown facet lists them.
   */
  private const NAMES = [
    'assignee', 'owner', 'group', 'label', 'priority', 'project', 'template',
    'team', 'state', 'parent', 'workflow', 'conductor', 'conductor_owner',
    'attention', 'reviewer',
  ];

  /**
   * Projects by key: p1, p2, p3.
   *
   * @var array<string, \Drupal\Core\Entity\ContentEntityInterface>
   */
  private array $projects = [];

  /**
   * Conductors by key: c1 to c4.
   *
   * @var array<string, \Drupal\Core\Entity\ContentEntityInterface>
   */
  private array $conductors = [];

  /**
   * Tickets by key: t1 to t9.
   *
   * @var array<string, \Drupal\bb_core\Entity\BbTicketInterface>
   */
  private array $tickets = [];

  /**
   * The machine of C1.
   */
  private ContentEntityInterface $machine;

  /**
   * The owner of C3.
   */
  private ContentEntityInterface $other;

  /**
   * The assignee of t4.
   */
  private ContentEntityInterface $helper;

  /**
   * The template of t1.
   */
  private ContentEntityInterface $template;

  /**
   * Label terms by name: Bug, Docs, Question.
   *
   * @var array<string, \Drupal\Core\Entity\ContentEntityInterface>
   */
  private array $labels = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('search_api_task');
    $this->installEntitySchema('bb_machine');
    $this->installEntitySchema('bb_ticket_template');
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['search_api']);
    $this->container->get('config.installer')
      ->installOptionalConfig(NULL, ['module' => 'bb_core']);

    $etm = $this->container->get('entity_type.manager');
    $this->projects['p1'] = $this->project;
    $this->projects['p2'] = $this->createProject('second-project', $this->workspace, TRUE);
    $this->other = $this->account('other', ['skill_user']);
    // Created by someone else: a group's creator becomes its member.
    $this->container->get('current_user')->setAccount($this->other);
    $outside = $etm->getStorage('bb_workspace')->create(['name' => 'outside', 'slug' => 'outside']);
    assert($outside instanceof ContentEntityInterface);
    $outside->save();
    $this->projects['p3'] = $this->createProject('outside-project', $outside, FALSE);
    $this->container->get('current_user')->setAccount($this->actor);

    $machine = $etm->getStorage('bb_machine')->create(['name' => 'm1', 'owner_user_id' => $this->actor->id()]);
    assert($machine instanceof ContentEntityInterface);
    $machine->save();
    $this->machine = $machine;
    $this->conductors['c1'] = $this->createConductor('c1', $this->actor->id(), 'p1', (int) $machine->id());
    $this->conductors['c2'] = $this->createConductor('c2', $this->actor->id(), 'p2');
    $this->conductors['c3'] = $this->createConductor('c3', $this->other->id(), 'p1');
    $this->conductors['c4'] = $this->createConductor('c4', $this->actor->id(), 'p3');

    $this->tickets['t1'] = $this->placed('t1', 'p1', 'c1', 'review');
    $this->tickets['t2'] = $this->placed('t2', 'p1', 'c1', 'plan');
    $etm->getStorage('bb_comment')->create([
      'ticket_id' => $this->tickets['t2']->id(),
      'author' => $this->actor->id(),
      'body' => ['value' => 'The plan', 'format' => 'bb_rich'],
      'type' => 'plan',
    ])->save();
    $this->tickets['t3'] = $this->placed('t3', 'p1', 'c3', 'review');
    $this->tickets['t4'] = $this->placed('t4', 'p2', 'c2', 'review');
    $this->tickets['t5'] = $this->placed('t5', 'p2', 'c2', 'working');
    $this->tickets['t6'] = $this->placed('t6', 'p1', NULL, 'review');
    $this->tickets['t7'] = $this->placed('t7', 'p3', 'c4', 'review');
    $this->tickets['t8'] = $this->placed('t8', 'p1', 'c1', 'review');
    $this->tickets['t8']->set('closed', TRUE)->save();
    $this->tickets['t9'] = $this->placed('t9', 'p2', 'c2', 'working');
    foreach (['Bug', 'Docs', 'Question'] as $name) {
      $this->labels[$name] = $this->term('label', $name);
    }
    $this->tickets['t9']->set('labels', [$this->labels['Question']->id()])->setFrozen(TRUE)->save();

    $this->helper = $this->account('helper', ['skill_user']);
    $template = $etm->getStorage('bb_ticket_template')->create([
      'name' => 'T1',
      'enabled' => TRUE,
      'title_pattern' => 'Ticket',
      'description' => ['value' => 'Body', 'format' => 'bb_rich'],
      'workflow' => 'bb_work',
      'target_state' => 'qualification',
      'project_id' => $this->projects['p1']->id(),
      'owner_user_id' => $this->actor->id(),
    ]);
    assert($template instanceof ContentEntityInterface);
    $template->save();
    $this->template = $template;
    $this->tickets['t1']->set('assignee_user_id', $this->actor->id())
      ->set('priority', 1)
      ->set('labels', [$this->labels['Bug']->id(), $this->labels['Docs']->id()])
      ->set('template_id', $template->id())
      ->set('parent_id', $this->tickets['t2']->id())
      ->save();
    $this->tickets['t3']->set('owner_user_id', $this->other->id())->set('parent_id', $this->tickets['t2']->id())->save();
    $this->tickets['t4']->set('assignee_user_id', $this->helper->id())
      ->set('priority', 2)
      ->set('labels', [$this->labels['Bug']->id()])
      ->save();

    $this->container->get('search_api.post_request_indexing')->destruct();
    $this->container->get('bb_core.workspace_read_scope')->reset();
  }

  /**
   * One call answers "Needs me" across projects.
   */
  public function testNeedsMeAcrossProjects(): void {
    $out = $this->search([
      'filters' => [
        'attention' => ['review_submitted', 'review', 'plan_ready', 'question'],
        'conductor_owner' => [$this->actor->uuid()],
        'closed' => FALSE,
      ],
      'facets' => ['project', 'attention'],
    ]);
    self::assertSame(['t9', 't4', 't2', 't1'], array_column($out['tickets'], 'title'));
    self::assertSame(4, $out['total']);
    self::assertSame([
      ['value' => $this->projects['p2']->uuid(), 'label' => 'second-project', 'count' => 2],
      ['value' => $this->projects['p1']->uuid(), 'label' => 'tool-project', 'count' => 2],
    ], $out['facets']['project']);
    self::assertSame([
      ['value' => 'review', 'label' => 'Review', 'count' => 2],
      ['value' => 'plan_ready', 'label' => 'Plan ready', 'count' => 1],
      ['value' => 'question', 'label' => 'Question', 'count' => 1],
    ], $out['facets']['attention']);
  }

  /**
   * A submitted review is its own attention value, filtered and counted.
   */
  public function testSubmittedReviewIsFilteredAndCounted(): void {
    $this->tickets['t5']->set('reviewers', [$this->actor->id()])->save();
    $review = $this->container->get('entity_type.manager')->getStorage('bb_comment')->create([
      'bundle' => 'review',
      'ticket_id' => $this->tickets['t5']->id(),
      'author' => $this->actor->id(),
      'body' => ['value' => 'looks good', 'format' => 'plain_text'],
      'type' => 'comment',
    ]);
    assert($review instanceof BbCommentInterface);
    $review->save();
    $this->applyReviewTransition($review, 'submit');
    $review->save();
    $this->container->get('search_api.post_request_indexing')->destruct();

    $out = $this->search([
      'filters' => ['attention' => ['review_submitted']],
      'facets' => ['attention'],
    ]);
    self::assertSame(['t5'], array_column($out['tickets'], 'title'));
    self::assertSame([
      ['value' => 'review_submitted', 'label' => 'Review submitted', 'count' => 1],
    ], $out['facets']['attention']);
  }

  /**
   * A conductor bucket names the conductor, its owner and its machine.
   */
  public function testConductorFacetCarriesOwnerAndMachine(): void {
    $out = $this->search(['facets' => ['conductor']]);
    self::assertSame(8, $out['total']);
    self::assertSame([
      $this->conductorBucket('c1', 3, $this->actor, $this->machine),
      $this->conductorBucket('c2', 3, $this->actor, NULL),
      $this->conductorBucket('c3', 1, $this->other, NULL),
    ], $out['facets']['conductor']);
  }

  /**
   * Conductor, state, frozen and closed filters narrow the rows.
   */
  public function testConductorAndStateAndFrozenFilters(): void {
    $titles = fn (array $filters): array => array_column($this->search(['filters' => $filters])['tickets'], 'title');
    self::assertSame(['t9', 't5', 't4'], $titles(['conductor' => [$this->conductors['c2']->uuid()]]));
    self::assertSame(['t3', 't1'], $titles([
      'conductor' => [$this->conductors['c1']->uuid(), $this->conductors['c3']->uuid()],
      'state' => ['review'],
      'closed' => FALSE,
    ]));
    self::assertSame(['t2', 't1'], $titles(['conductor' => [$this->conductors['c1']->uuid()], 'closed' => FALSE]));
    self::assertSame(['t9'], $titles(['frozen' => TRUE]));
    self::assertSame(['t8'], $titles(['closed' => TRUE]));
  }

  /**
   * State buckets carry the workflow's state labels.
   */
  public function testStateFacetUsesWorkflowLabels(): void {
    $labels = TypeWorkflows::ticketStateOptions();
    $out = $this->search(['filters' => ['conductor_owner' => [$this->actor->uuid()]], 'facets' => ['state']]);
    self::assertSame(6, $out['total']);
    self::assertSame([
      ['value' => 'review', 'label' => $labels['review'], 'count' => 2],
      ['value' => 'working', 'label' => $labels['working'], 'count' => 2],
      ['value' => 'cancelled', 'label' => $labels['cancelled'], 'count' => 1],
      ['value' => 'plan', 'label' => $labels['plan'], 'count' => 1],
    ], $out['facets']['state']);
  }

  /**
   * The project input narrows the rows and the counts.
   */
  public function testProjectInputNarrows(): void {
    $out = $this->search(['project' => $this->projects['p2']->uuid(), 'facets' => ['attention']]);
    self::assertSame(['t9', 't5', 't4'], array_column($out['tickets'], 'title'));
    self::assertSame(3, $out['total']);
    self::assertSame([
      ['value' => 'question', 'label' => 'Question', 'count' => 1],
      ['value' => 'review', 'label' => 'Review', 'count' => 1],
    ], $out['facets']['attention']);
  }

  /**
   * An unreadable ticket is in no row, count or total.
   */
  public function testCountsStayInsideTheReadScope(): void {
    $out = $this->search(['filters' => ['state' => ['review']], 'facets' => ['project', 'conductor']]);
    self::assertSame(['t6', 't4', 't3', 't1'], array_column($out['tickets'], 'title'));
    self::assertSame(4, $out['total']);
    self::assertNotContains($this->projects['p3']->uuid(), array_column($out['facets']['project'], 'value'));
    self::assertNotContains($this->conductors['c4']->uuid(), array_column($out['facets']['conductor'], 'value'));
    $p3 = $this->projects['p3'];
    $p3Team = $p3->get('teams')->entity->uuid();
    $out = $this->search(['facets' => self::NAMES]);
    self::assertSame(8, $out['total']);
    foreach ([$p3->uuid(), $p3->get('group_id')->entity->uuid(), $p3Team] as $hidden) {
      self::assertStringNotContainsString($hidden, (string) json_encode($out['facets']));
    }
    self::assertSame(0, $this->search(['filters' => ['team' => [$p3Team]]])['total']);

    $this->container->get('current_user')->setAccount($this->account('nobody', ['skill_user']));
    $out = $this->search(['filters' => ['state' => ['review']], 'facets' => ['project', 'conductor']]);
    self::assertSame([], $out['tickets']);
    self::assertSame(0, $out['total']);
    self::assertSame(['project' => [], 'conductor' => []], $out['facets']);
  }

  /**
   * Bad filters or facets are input errors, never an unfiltered answer.
   */
  public function testRejectsBadFiltersAndFacets(): void {
    $unknown = '00000000-0000-4000-8000-000000000000';
    $type = $this->term('type', 'Feature');
    $cases = [
      [['query' => 'x', 'filters' => ['closed' => FALSE]], ['query', 'filters']],
      [['branch_name' => 'feat/x', 'facets' => ['state']], ['branch_name', 'facets']],
      [['query' => 'x', 'facets' => []], ['query', 'facets']],
      [['branch_name' => 'feat/x', 'filters' => []], ['branch_name', 'filters']],
      [['filters' => ['conductor_owner' => 'me']], ['conductor_owner']],
      [['facets' => ['bogus']], ['bogus', ...self::NAMES]],
      [['filters' => ['bogus' => ['x']]], ['bogus', ...self::NAMES]],
      [['filters' => ['priority' => ['4']]], ['priority', '4']],
      [['filters' => ['workflow' => ['nope']]], ['workflow', 'nope']],
      [['filters' => ['assignee' => [$unknown]]], ['assignee', $unknown]],
      [['filters' => ['conductor_owner' => [$unknown]]], ['conductor_owner', $unknown]],
      [['filters' => ['team' => [$unknown]]], ['team', $unknown]],
      [['filters' => ['template' => [$unknown]]], ['template', $unknown]],
      [['filters' => ['label' => [$type->uuid()]]], ['label', $type->uuid()]],
      [['filters' => ['label' => []]], ['label']],
      [['filters' => ['conductor' => [$unknown]]], [$unknown]],
      [['filters' => ['conductor' => [$this->conductors['c4']->uuid()]]], [$this->conductors['c4']->uuid()]],
      [['filters' => ['state' => []]], ['state']],
      [['filters' => ['state' => ['nope']]], ['nope']],
      [['filters' => ['attention' => ['bogus']]], ['bogus']],
    ];
    foreach ($cases as [$values, $texts]) {
      $result = $this->runTool('bakers_ticket_search', $values);
      $case = (string) json_encode($values);
      self::assertFalse($result->isSuccess(), $case);
      foreach ($texts as $text) {
        self::assertStringContainsString($text, (string) $result->getMessage(), $case);
      }
    }
  }

  /**
   * The view facets count readable tickets with the view's labels.
   */
  public function testViewFacetsCountAndLabel(): void {
    $p1 = $this->projects['p1'];
    $p2 = $this->projects['p2'];
    $viewOnly = array_diff(self::NAMES, ['state', 'conductor', 'conductor_owner', 'attention']);
    $out = $this->search(['facets' => array_values($viewOnly)]);
    self::assertSame(8, $out['total']);
    self::assertSame([
      $this->bucket($this->actor->uuid(), 'actor', 5),
      $this->bucket('none', 'Unassigned', 1),
      $this->bucket($this->helper->uuid(), 'helper', 1),
      $this->bucket($this->other->uuid(), 'other', 1),
    ], $out['facets']['assignee']);
    self::assertSame([
      $this->bucket($this->actor->uuid(), 'actor', 7),
      $this->bucket($this->other->uuid(), 'other', 1),
    ], $out['facets']['owner']);
    self::assertSame([
      $this->bucket($p1->get('group_id')->entity->uuid(), 'tool-group', 5),
      $this->bucket($p2->get('group_id')->entity->uuid(), 'second-project-group', 3),
    ], $out['facets']['group']);
    self::assertSame([
      $this->bucket($this->labels['Bug']->uuid(), 'Bug', 2),
      $this->bucket($this->labels['Docs']->uuid(), 'Docs', 1),
      $this->bucket($this->labels['Question']->uuid(), 'Question', 1),
    ], $out['facets']['label']);
    self::assertSame([
      $this->bucket('1', 'High', 1),
      $this->bucket('2', 'Medium', 1),
    ], $out['facets']['priority']);
    self::assertSame([
      $this->bucket($p1->uuid(), 'tool-project', 5),
      $this->bucket($p2->uuid(), 'second-project', 3),
    ], $out['facets']['project']);
    self::assertSame([$this->bucket($this->template->uuid(), 'T1', 1)], $out['facets']['template']);
    self::assertSame([
      $this->bucket($p1->get('teams')->entity->uuid(), 'tool-team', 5),
      $this->bucket($p2->get('teams')->entity->uuid(), 'second-project-team', 3),
    ], $out['facets']['team']);
    self::assertSame([$this->bucket('bb_work', TypeWorkflows::ticketWorkflowOptions()['bb_work'], 8)], $out['facets']['workflow']);
    $parent = $this->tickets['t2']->getIdentifier();
    self::assertSame([$this->bucket($parent, $parent . ' · t2', 2)], $out['facets']['parent']);

    // A user deleted after indexing drops its bucket, never fails.
    $this->helper->setSyncing(TRUE)->delete();
    $out = $this->search(['facets' => ['assignee']]);
    self::assertSame([
      $this->bucket($this->actor->uuid(), 'actor', 5),
      $this->bucket('none', 'Unassigned', 1),
      $this->bucket($this->other->uuid(), 'other', 1),
    ], $out['facets']['assignee']);
  }

  /**
   * Each view filter narrows the total; values within one key match either.
   */
  public function testViewFiltersNarrow(): void {
    $p2 = $this->projects['p2'];
    $bug = $this->labels['Bug']->uuid();
    $cases = [
      [['assignee' => [$this->helper->uuid()]], 1],
      [['assignee' => [$this->actor->uuid(), $this->helper->uuid()]], 6],
      [['owner' => [$this->other->uuid()]], 1],
      [['group' => [$p2->get('group_id')->entity->uuid()]], 3],
      [['label' => [$bug]], 2],
      // t1 has both labels and counts once.
      [['label' => [$bug, $this->labels['Docs']->uuid()]], 2],
      [['label' => [$bug, $this->labels['Question']->uuid()]], 3],
      [['priority' => [1]], 1],
      [['priority' => ['1', '2']], 2],
      [['project' => [$p2->uuid()]], 3],
      [['template' => [$this->template->uuid()]], 1],
      [['team' => [$p2->get('teams')->entity->uuid()]], 3],
      [['state' => ['working']], 2],
      [['parent' => [$this->tickets['t2']->getIdentifier()]], 2],
      [['parent' => ['NOPE-1']], 0],
      [['workflow' => ['bb_work']], 8],
      [['conductor' => [$this->conductors['c2']->uuid()]], 3],
      [['conductor_owner' => [$this->other->uuid()]], 1],
      [['attention' => ['question']], 1],
    ];
    foreach ($cases as [$filters, $total]) {
      self::assertSame($total, $this->search(['filters' => $filters])['total'], (string) json_encode($filters));
    }
  }

  /**
   * Conductor owner buckets name the owner; the filter takes user UUIDs.
   */
  public function testConductorOwnerFacet(): void {
    $out = $this->search(['facets' => ['conductor_owner']]);
    self::assertSame([
      $this->bucket($this->actor->uuid(), 'actor', 6),
      $this->bucket($this->other->uuid(), 'other', 1),
    ], $out['facets']['conductor_owner']);
    $out = $this->search(['filters' => ['conductor_owner' => [$this->other->uuid()]]]);
    self::assertSame(['t3'], array_column($out['tickets'], 'title'));
    self::assertSame(1, $out['total']);
  }

  /**
   * The reviewer filter lists a user's reviews; the facet counts readable ones.
   */
  public function testReviewerFilterAndFacet(): void {
    $this->tickets['t1']->set('reviewers', [$this->actor->id()])->save();
    $this->tickets['t4']->set('reviewers', [$this->actor->id(), $this->helper->id()])->save();
    $this->tickets['t5']->set('reviewers', [$this->actor->id()])->save();
    // Unreadable to the actor: in no row and no count.
    $this->tickets['t7']->set('reviewers', [$this->other->id()])->save();
    $this->container->get('search_api.post_request_indexing')->destruct();

    $out = $this->search([
      'filters' => ['reviewer' => [$this->actor->uuid()], 'state' => ['review'], 'closed' => FALSE],
      'facets' => ['reviewer'],
    ]);
    self::assertSame(['t4', 't1'], array_column($out['tickets'], 'title'));
    self::assertSame([
      $this->bucket($this->actor->uuid(), 'actor', 2),
      $this->bucket($this->helper->uuid(), 'helper', 1),
    ], $out['facets']['reviewer']);
    self::assertSame(0, $this->search(['filters' => ['reviewer' => [$this->other->uuid()]]])['total']);

    $this->container->get('current_user')->setAccount($this->account('outsider', ['skill_user']));
    $out = $this->search(['filters' => ['reviewer' => [$this->actor->uuid()]], 'facets' => ['reviewer']]);
    self::assertSame(0, $out['total']);
    self::assertSame(['reviewer' => []], $out['facets']);
  }

  /**
   * A null filter value counts as absent.
   */
  public function testNullFilterMeansAbsent(): void {
    // Equal, not same: the empty facets map is an object per call.
    self::assertEquals(
      $this->search(['filters' => ['state' => ['review']]]),
      $this->search(['filters' => ['closed' => NULL, 'state' => ['review']]]),
    );
  }

  /**
   * Without filters or facets the output is today's.
   */
  public function testWithoutFiltersOutputIsUnchanged(): void {
    $out = $this->search(['query' => 't4']);
    self::assertSame(['t4'], array_column($out['tickets'], 'title'));
    self::assertNull($out['total'] ?? NULL);
    self::assertNull($out['facets'] ?? NULL);
  }

  /**
   * Assignee none selects the tickets without one, alone or ORed with UUIDs.
   */
  public function testAssigneeNoneSelectsUnassigned(): void {
    $this->tickets['t6']->set('assignee_user_id', NULL)->save();
    // A ticket on a runner takes the runner's owner, so t8 leaves c1.
    $this->tickets['t8']->set('conductor_id', NULL)->set('assignee_user_id', NULL)->save();
    $this->container->get('search_api.post_request_indexing')->destruct();
    $unassigned = [];
    foreach ($this->tickets as $title => $ticket) {
      // t7 is in a project the actor cannot read.
      if ($title !== 't7' && $ticket->get('assignee_user_id')->isEmpty()) {
        $unassigned[] = $title;
      }
    }
    self::assertContains('t6', $unassigned);

    $out = $this->search(['filters' => ['assignee' => ['none']], 'facets' => ['assignee']]);
    self::assertEqualsCanonicalizing($unassigned, array_column($out['tickets'], 'title'));
    self::assertSame(count($unassigned), $out['total']);
    self::assertContains($this->bucket('none', 'Unassigned', count($unassigned)), $out['facets']['assignee']);

    $open = $this->search(['filters' => ['assignee' => ['none'], 'closed' => FALSE]]);
    self::assertNotContains('t8', array_column($open['tickets'], 'title'), 'A closed ticket stays hidden.');
    self::assertSame(count($unassigned) - 1, $open['total']);

    $either = $this->search(['filters' => ['assignee' => ['none', $this->helper->uuid()]]]);
    self::assertEqualsCanonicalizing([...$unassigned, 't4'], array_column($either['tickets'], 'title'));

    $unknown = '00000000-0000-4000-8000-000000000000';
    $result = $this->runTool('bakers_ticket_search', ['filters' => ['assignee' => ['none', $unknown]]]);
    self::assertFalse($result->isSuccess());
    self::assertStringContainsString('No assignee ' . $unknown, (string) $result->getMessage());
  }

  /**
   * The unassigned bucket goes back in as a filter and counts what it finds.
   */
  public function testAssigneeFacetCountsUnassigned(): void {
    $buckets = $this->search(['facets' => ['assignee']])['facets']['assignee'];
    $none = array_values(array_filter($buckets, static fn (array $bucket): bool => $bucket['value'] === 'none'));
    self::assertCount(1, $none);
    self::assertSame('Unassigned', $none[0]['label']);
    self::assertSame($none[0]['count'], $this->search(['filters' => ['assignee' => [$none[0]['value']]]])['total']);
    foreach (['owner', 'conductor_owner'] as $facet) {
      self::assertNotContains('none', array_column($this->search(['facets' => [$facet]])['facets'][$facet], 'value'), $facet);
    }
  }

  /**
   * The tool description names the reserved value.
   */
  public function testDescriptionNamesNone(): void {
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('bakers_ticket_search');
    $filters = $definition->getInputDefinition('filters');
    self::assertStringContainsString('none', (string) $filters->getDescription());
    self::assertStringContainsString('none', (string) $filters->getPropertyDefinition('assignee')->getDescription());
  }

  /**
   * Runs the search tool and returns its outputs.
   *
   * @param array<string, mixed> $values
   *   Tool input.
   *
   * @return array<string, mixed>
   *   Tool output.
   */
  private function search(array $values): array {
    return $this->outputs($this->runTool('bakers_ticket_search', $values));
  }

  /**
   * A plain bucket.
   *
   * @return array{value: string, label: string, count: int}
   *   The bucket.
   */
  private function bucket(string $value, string $label, int $count): array {
    return ['value' => $value, 'label' => $label, 'count' => $count];
  }

  /**
   * The expected bucket of a conductor.
   *
   * @return array<string, mixed>
   *   The bucket.
   */
  private function conductorBucket(string $key, int $count, ContentEntityInterface $owner, ?ContentEntityInterface $machine): array {
    return [
      'value' => $this->conductors[$key]->uuid(),
      'label' => $key,
      'count' => $count,
      'owner' => ['uuid' => $owner->uuid(), 'name' => $owner->label()],
      'machine' => $machine ? ['uuid' => $machine->uuid(), 'name' => $machine->label()] : NULL,
    ];
  }

  /**
   * Creates a project with its own group and team in the workspace.
   */
  private function createProject(string $name, ContentEntityInterface $workspace, bool $actorReads): ContentEntityInterface {
    $etm = $this->container->get('entity_type.manager');
    $group = $etm->getStorage('bb_group')->create(['name' => $name . '-group', 'workspace_id' => $workspace->id()]);
    $group->save();
    $team = $etm->getStorage('bb_team')->create(['name' => $name . '-team']);
    assert($team instanceof ContentEntityInterface);
    $team->save();
    $project = $etm->getStorage('bb_project')->create([
      'name' => $name,
      'group_id' => $group->id(),
      'teams' => [$team->id()],
    ]);
    assert($project instanceof ContentEntityInterface);
    $project->save();
    if ($actorReads) {
      $this->addMembership($team, $this->actor);
    }
    return $project;
  }

  /**
   * Creates a conductor of the owner in the project.
   */
  private function createConductor(string $label, int|string $owner, string $project, ?int $machine = NULL): ContentEntityInterface {
    $conductor = $this->container->get('entity_type.manager')->getStorage('bb_conductor')->create([
      'conductor_id' => $label,
      'label' => $label,
      'owner_user_id' => $owner,
      'status' => 'online',
      'project_id' => $this->projects[$project]->id(),
      'states' => ['plan', 'working', 'review'],
      'machine' => $machine,
    ]);
    assert($conductor instanceof ContentEntityInterface);
    $conductor->save();
    return $conductor;
  }

  /**
   * Creates a ticket in the project on the conductor, moved to the state.
   */
  private function placed(string $title, string $project, ?string $conductor, string $state): BbTicketInterface {
    $ticket = $this->ticket($title, [
      'project_id' => $this->projects[$project]->id(),
      'conductor_id' => $conductor ? $this->conductors[$conductor]->id() : NULL,
    ]);
    $path = [
      'plan' => ['qualify'],
      'working' => ['qualify', 'to_working'],
      'review' => ['qualify', 'to_working', 'to_review'],
    ];
    foreach ($path[$state] as $transition) {
      $ticket->getState()->applyTransitionById($transition);
    }
    $ticket->save();
    return $ticket;
  }

}
