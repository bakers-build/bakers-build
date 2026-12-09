<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbMachineInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * The owner's Delete machine and Disable machine confirmations.
 */
#[Group('bb_core')]
final class MachineRemovalFormTest extends ClaimKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'file', 'image',
    'link', 'text', 'island', 'bb_core',
  ];

  /**
   * The machine carrying the shared conductor.
   */
  private BbMachineInterface $machine;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('bb_machine');
    $machine = $this->container->get('entity_type.manager')->getStorage('bb_machine')->create([
      'name' => 'retired box',
      'host_key' => 'retired-box',
      'max_parallel' => 5,
      'owner_user_id' => $this->conductor->get('owner_user_id')->target_id,
    ]);
    self::assertInstanceOf(BbMachineInterface::class, $machine);
    $machine->save();
    $this->machine = $machine;
    $this->conductor->set('machine', $machine->id())->set('status', 'offline')->save();
    $this->container->get('router.builder')->rebuild();
    $owner = $this->conductor->get('owner_user_id')->entity;
    self::assertInstanceOf(UserInterface::class, $owner);
    $this->container->get('current_user')->setAccount($owner);
  }

  /**
   * A history-free machine names its conductors and deletes them with it.
   */
  public function testIdleMachineIsDeletedWithItsConductors(): void {
    $form = $this->build('delete');
    self::assertStringContainsString('This also deletes 1 bakers.build runner', $this->text($form['consequences']));
    self::assertStringContainsString('node-base', $this->text($form['consequences']));
    self::assertNotFalse($form['actions']['submit']['#access'] ?? TRUE);

    $this->submit('delete');
    self::assertNull($this->reload('bb_machine', $this->machine->id()));
    self::assertNull($this->reload('bb_conductor', $this->conductor->id()));
  }

  /**
   * An online conductor refuses the delete and is named.
   */
  public function testOnlineConductorRefusesDelete(): void {
    $this->conductor->set('status', 'online')->save();
    $form = $this->build('delete');
    self::assertStringContainsString('node-base', $this->text($form['consequences']['blocked']));
    self::assertFalse($form['actions']['submit']['#access']);

    $this->submit('delete');
    self::assertNotNull($this->reload('bb_machine', $this->machine->id()));
  }

  /**
   * A machine with history refuses the delete and points to Disable.
   */
  public function testHistoryRefusesDeleteAndOffersDisable(): void {
    $this->seedAssignedTicket('plan');
    $form = $this->build('delete');
    $history = $form['consequences']['history'];
    self::assertStringContainsString('Disable machine', $this->text($history));
    self::assertSame(
      $this->machine->toUrl('disable-form')->toString(),
      $history['#slots']['body']['disable']['#url']->toString(),
    );
    self::assertFalse($form['actions']['submit']['#access']);

    $this->submit('delete');
    self::assertNotNull($this->reload('bb_machine', $this->machine->id()));
    self::assertNotNull($this->reload('bb_conductor', $this->conductor->id()));
  }

  /**
   * An online conductor refuses the disable and is named.
   */
  public function testOnlineConductorRefusesDisable(): void {
    $this->conductor->set('status', 'online')->save();
    $form = $this->build('disable');
    self::assertStringContainsString('node-base', $this->text($form['consequences']['blocked']));
    self::assertFalse($form['actions']['submit']['#access']);

    $this->submit('disable');
    $conductor = $this->reload('bb_conductor', $this->conductor->id());
    self::assertInstanceOf(BbConductorInterface::class, $conductor);
    self::assertTrue((bool) $conductor->get('active')->value);
  }

  /**
   * Disable deactivates every conductor; open tickets move to a live sibling.
   */
  public function testDisableDeactivatesConductorsAndReassignsTickets(): void {
    $ticket = $this->seedAssignedTicket('plan');
    $owner = $this->conductor->get('owner_user_id')->entity;
    self::assertInstanceOf(UserInterface::class, $owner);
    $spare = $this->createConductor($owner, 'spare-node');

    $form = $this->build('disable');
    self::assertStringContainsString('node-base', $this->text($form['consequences']));
    self::assertNull($this->machine->get('availability')->value);
    $this->submit('disable');

    $machine = $this->reload('bb_machine', $this->machine->id());
    self::assertInstanceOf(BbMachineInterface::class, $machine);
    self::assertSame('disabled', $machine->get('availability')->value, 'the Machines list marks it disabled');

    $conductor = $this->reload('bb_conductor', $this->conductor->id());
    self::assertInstanceOf(BbConductorInterface::class, $conductor);
    self::assertFalse((bool) $conductor->get('active')->value);
    $ticket = $this->reload('bb_ticket', $ticket->id());
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    self::assertSame((int) $spare->id(), (int) $ticket->get('conductor_id')->target_id);
  }

  /**
   * The disable route is the owner's update, pinned to the owner, cookie-only.
   */
  public function testDisableRouteIsOwnerPinnedAndCookieOnly(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('entity.bb_machine.disable_form');
    self::assertSame('/user/{user}/machine/{bb_machine}/disable', $route->getPath());
    self::assertSame('bb_machine.update', $route->getRequirement('_entity_access'));
    self::assertSame('TRUE', $route->getRequirement('_bb_machine_owner_match'));
    self::assertSame([], array_intersect((array) ($route->getOption('_auth') ?? []), ['basic_auth', 'oauth2']));
    self::assertSame(
      Url::fromRoute('entity.bb_machine.disable_form', [
        'user' => $this->machine->get('owner_user_id')->target_id,
        'bb_machine' => $this->machine->id(),
      ])->toString(),
      $this->machine->toUrl('disable-form')->toString(),
    );
  }

  /**
   * Settings offers Disable machine next to Delete machine.
   */
  public function testSettingsDangerZoneOffersDisable(): void {
    $owner = $this->conductor->get('owner_user_id')->entity;
    self::assertInstanceOf(UserInterface::class, $owner);
    self::assertTrue($this->machine->access('update', $owner));
    $form = $this->build('settings');
    $disable = $form['danger_zone']['#slots']['actions']['disable'] ?? NULL;
    self::assertIsArray($disable);
    self::assertSame('bb_theme:danger_action', $disable['#component']);
    self::assertSame('Disable machine', (string) $disable['#props']['title']);
    self::assertSame($this->machine->toUrl('disable-form')->toString(), $disable['#slots']['action']['#props']['href']);
  }

  /**
   * Builds the machine's form of an operation.
   *
   * @return array<string, mixed>
   *   The built form.
   */
  private function build(string $operation): array {
    return $this->container->get('entity.form_builder')->getForm($this->machine, $operation);
  }

  /**
   * Confirms the machine's form of an operation.
   */
  private function submit(string $operation): void {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('bb_machine', $operation);
    $form_object->setEntity($this->machine);
    $form_state = new FormState();
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
  }

  /**
   * The plain text of a render array's sentences and list items.
   *
   * @param array<mixed> $build
   *   A render array.
   */
  private function text(array $build): string {
    $text = '';
    array_walk_recursive($build, static function ($value) use (&$text): void {
      if (is_string($value) || $value instanceof \Stringable) {
        $text .= ' ' . strip_tags((string) $value);
      }
    });
    return $text;
  }

  /**
   * Loads an entity fresh from storage.
   */
  private function reload(string $type, int|string|null $id): ?object {
    $storage = $this->container->get('entity_type.manager')->getStorage($type);
    $storage->resetCache();
    return $storage->load($id);
  }

}
