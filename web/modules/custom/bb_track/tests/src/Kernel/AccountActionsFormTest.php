<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_track\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\bb_track\Entity\Account;
use Drupal\bb_track\Form\AccountActionsForm;
use Drupal\bb_track\WorkAssignments;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Make default and Archive on the page of a billing account.
 */
#[Group('bb_track')]
#[RunTestsInSeparateProcesses]
final class AccountActionsFormTest extends WorkTimeTestBase {

  /**
   * Each account offers exactly the actions the default/link rules allow.
   */
  public function testOffersOnlyAllowedActions(): void {
    $unlinked = $this->add('Unlinked');
    $linked = $this->linked();
    self::assertSame([], $this->offered($this->stored($this->accountId)));
    self::assertSame(['Make default', 'Archive'], $this->offered($unlinked));
    self::assertSame(['Archive'], $this->offered($this->stored((int) $linked->id())));
    $unlinked->set('active', FALSE)->save();
    self::assertSame([], $this->offered($unlinked));
  }

  /**
   * Make default moves the flag to the page's account.
   */
  public function testMakeDefault(): void {
    $next = $this->add('Next');
    self::assertSame(
      ['status' => ['Default billing account changed. Existing bookings keep their account.']],
      $this->press('make_default', $next),
    );
    self::assertSame((int) $next->id(), $this->defaultId());
  }

  /**
   * Archive keeps the account with its External ID.
   */
  public function testArchive(): void {
    $pilot = $this->add('Pilot', 'HARV-P');
    self::assertArrayHasKey('status', $this->press('archive', $pilot));
    $saved = $this->stored((int) $pilot->id());
    self::assertFalse((bool) $saved->get('active')->value);
    self::assertSame('HARV-P', $saved->get('external_id')->value);
  }

  /**
   * A page loaded before a change gets the reason and changes nothing.
   */
  public function testStalePageIsRefused(): void {
    $kept = $this->add('Kept');
    self::assertSame(
      ['error' => ['Make another billing account the default before archiving this one.']],
      $this->press('archive', $this->stored($this->accountId)),
    );
    self::assertSame(
      ['error' => ['The project default cannot be linked to tickets.']],
      $this->press('make_default', $this->linked()),
    );
    $gone = $this->add('Gone');
    $gone->set('active', FALSE)->save();
    self::assertSame(
      ['error' => ['This billing account changed elsewhere. Reload the page and try again.']],
      $this->press('archive', $gone),
    );
    self::assertArrayHasKey('error', $this->press('make_default', $gone));
    self::assertSame($this->accountId, $this->defaultId());
    self::assertTrue((bool) $this->stored($this->accountId)->get('active')->value);
    self::assertTrue((bool) $this->stored((int) $kept->id())->get('active')->value);
  }

  /**
   * Whoever may not edit the project changes nothing.
   */
  public function testWritesAreRechecked(): void {
    $other = $this->add('Other');
    $this->container->get('current_user')->setAccount($this->peer);
    foreach (['make_default', 'archive'] as $action) {
      self::assertSame(['error'], array_keys($this->press($action, $other)), $action);
    }
    self::assertSame($this->accountId, $this->defaultId());
    self::assertTrue((bool) $this->stored((int) $other->id())->get('active')->value);
  }

  /**
   * The assignments service.
   */
  private function assignments(): WorkAssignments {
    return $this->container->get('bb_track.assignments');
  }

  /**
   * Adds an account to the project.
   */
  private function add(string $name, string $external_id = ''): Account {
    return $this->assignments()->saveAccount((int) $this->project->id(), [
      'name' => $name,
      'external_id' => $external_id,
    ]);
  }

  /**
   * An account linked to a ticket.
   */
  private function linked(): Account {
    $account = $this->add('Linked');
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create([
      'title' => 'Linked ticket',
      'project_id' => $this->project->id(),
      'workflow' => 'bb_work',
    ]);
    $ticket->save();
    $this->assignments()->linkTicket((int) $ticket->id(), (int) $account->id(), 0);
    return $this->stored((int) $account->id());
  }

  /**
   * The account as stored.
   */
  private function stored(int $id): Account {
    $account = $this->container->get('entity_type.manager')->getStorage('bb_track_account')->loadUnchanged($id);
    assert($account instanceof Account);
    return $account;
  }

  /**
   * The id of the project's default account.
   */
  private function defaultId(): int {
    return (int) $this->assignments()->defaultAccount((int) $this->project->id())?->id();
  }

  /**
   * The labels of the buttons the form shows.
   *
   * @return list<string>
   *   The labels.
   */
  private function offered(Account $account): array {
    $form = $this->container->get('form_builder')->getForm(AccountActionsForm::class, $account);
    return array_values(array_map(
      static fn (string $action): string => (string) $form[$action]['#value'],
      array_filter(['make_default', 'archive'], static fn (string $action): bool => !$form[$action]['#printed']),
    ));
  }

  /**
   * Presses a button and returns the messages by type.
   *
   * @return array<string, list<string>>
   *   The messages.
   */
  private function press(string $action, Account $account): array {
    $form_state = new FormState();
    $form_state->addBuildInfo('args', [$account]);
    $form_state->setValues([$action => $action === 'archive' ? 'Archive' : 'Make default']);
    $this->container->get('form_builder')->submitForm(AccountActionsForm::class, $form_state);
    return array_map(static fn (array $list): array => array_map('strval', array_values($list)), $this->container->get('messenger')->deleteAll());
  }

}
