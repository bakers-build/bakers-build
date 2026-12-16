<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Entity\BbTicketInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * The `ready-to-test` status label follows the testing instruction and state.
 */
#[Group('bb_core')]
final class ReadyToTestLabelTest extends KernelTestBase {

  use UserCreationTrait;
  use WorkspaceReadScopeTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'filter', 'field', 'og', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installReadScopeEnvironment();
    $this->buildTwoWorkspaceWorld();
  }

  /**
   * A published testing instruction labels the ticket, reusing one term.
   */
  public function testPublishedInstructionAddsTheLabel(): void {
    $ticket = $this->ticket('working');
    $this->instruct($ticket);
    self::assertSame(['ready-to-test'], $this->labelNames($ticket));

    $this->instruct($ticket);
    self::assertSame(['ready-to-test'], $this->labelNames($ticket));
    self::assertCount(1, $this->container->get('entity_type.manager')->getStorage('bb_term')
      ->loadByProperties(['vid' => 'label', 'name' => 'ready-to-test']));
  }

  /**
   * Another comment type adds nothing.
   */
  public function testOtherCommentAddsNothing(): void {
    $ticket = $this->ticket('working');
    $this->createEntity('bb_comment', [
      'ticket_id' => $ticket->id(),
      'type' => 'summary',
      'body' => ['value' => 'Done.', 'format' => 'plain_text'],
    ]);
    self::assertSame([], $this->labelNames($ticket));
  }

  /**
   * Moving into review keeps the label; every other state change drops it.
   */
  public function testStateChangesDropTheLabelExceptIntoReview(): void {
    $ticket = $this->ticket('working');
    $this->instruct($ticket);

    $this->reload($ticket)->set('state', 'review')->save();
    self::assertSame(['ready-to-test'], $this->labelNames($ticket));

    $this->reload($ticket)->set('title', 'Renamed')->save();
    self::assertSame(['ready-to-test'], $this->labelNames($ticket));

    $this->reload($ticket)->set('state', 'working')->save();
    self::assertSame([], $this->labelNames($ticket));
  }

  /**
   * Other labels survive the removal.
   */
  public function testRemovalKeepsOtherLabels(): void {
    $ticket = $this->ticket('working');
    $ticket->set('labels', [$this->fixture('a', 'bb_term')->id()])->save();
    $this->instruct($ticket);

    $this->reload($ticket)->set('state', 'plan')->save();
    self::assertSame(['label-a'], $this->labelNames($ticket));
  }

  /**
   * The fixture ticket of side a, moved to the given state.
   */
  private function ticket(string $state): BbTicketInterface {
    $ticket = $this->fixture('a', 'bb_ticket');
    assert($ticket instanceof BbTicketInterface);
    $ticket->set('state', $state)->save();
    return $ticket;
  }

  /**
   * Posts a testing instruction on the ticket.
   */
  private function instruct(ContentEntityInterface $ticket): void {
    $this->createEntity('bb_comment', [
      'ticket_id' => $ticket->id(),
      'type' => 'testing_instruction',
      'body' => ['value' => 'Open the ticket.', 'format' => 'plain_text'],
    ]);
  }

  /**
   * A fresh copy of the ticket.
   */
  private function reload(ContentEntityInterface $ticket): ContentEntityInterface {
    $fresh = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->loadUnchanged($ticket->id());
    assert($fresh instanceof ContentEntityInterface);
    return $fresh;
  }

  /**
   * The stored ticket's label names, sorted.
   *
   * @return array<string>
   *   The names.
   */
  private function labelNames(ContentEntityInterface $ticket): array {
    $names = array_map(static fn ($term): string => (string) $term->label(), $this->reload($ticket)->get('labels')->referencedEntities());
    sort($names);
    return $names;
  }

}
