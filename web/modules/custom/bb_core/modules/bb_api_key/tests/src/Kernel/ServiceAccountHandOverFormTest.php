<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\bb_api_key\Form\ServiceAccountDisableForm;
use Drupal\bb_api_key\Form\ServiceAccountHandOverForm;
use Drupal\Tests\bb_api_key\Kernel\Tool\ProvisionerToolTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The lead's hand-over form, and the disable form pointing to it.
 */
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class ServiceAccountHandOverFormTest extends ProvisionerToolTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('router.builder')->rebuild();
    $request = Request::create('/');
    $request->attributes->set('bb_workspace', $this->workspace);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $this->setCurrentUser($this->lead);
  }

  /**
   * The disable confirmation names what the account owns and links on.
   */
  public function testDisableFormNamesOwnedItems(): void {
    $form = $this->container->get('form_builder')->getForm(ServiceAccountDisableForm::class, $this->provisioner);
    $rendered = $this->markup($form['owned'] ?? []) . $this->markup($form['hand_over'] ?? []);
    self::assertStringContainsString('Own crew', $rendered);
    self::assertStringContainsString('/service-accounts/' . $this->provisioner->id() . '/hand-over', $rendered);

    $plain = $this->serviceAccount('plain', $this->foreignTeam);
    $form = $this->container->get('form_builder')->getForm(ServiceAccountDisableForm::class, $plain);
    self::assertArrayNotHasKey('hand_over', $form, 'nothing owned, nothing to hand over');
  }

  /**
   * Submitting moves the checked items to the chosen provisioner.
   */
  public function testHandOverFormMovesCheckedItems(): void {
    $successor = $this->serviceAccount('krew-next', $this->foreignTeam, TRUE);
    $second = $this->team('Second crew', $this->provisioner);
    $this->setCurrentUser($this->lead);
    $form_state = (new FormState())->setValues([
      'items' => [$second->uuid() => $second->uuid()],
      'to' => $successor->id(),
    ]);
    $this->container->get('form_builder')->submitForm(ServiceAccountHandOverForm::class, $form_state, $this->provisioner);

    self::assertSame([], $form_state->getErrors());
    $owned = fn ($user): array => array_map(static fn ($item) => $item->uuid(), $this->provisioner()->ownedBy($user));
    self::assertSame([$this->ownTeam->uuid()], $owned($this->provisioner));
    self::assertSame([$second->uuid()], $owned($successor));
  }

  /**
   * The new owner list holds only other active provisioners of the workspace.
   */
  public function testTargetsAreOtherActiveProvisioners(): void {
    $successor = $this->serviceAccount('krew-next', $this->foreignTeam, TRUE);
    $this->serviceAccount('plain', $this->foreignTeam);
    $form = $this->container->get('form_builder')->getForm(ServiceAccountHandOverForm::class, $this->provisioner);
    self::assertSame([(int) $successor->id()], array_map('intval', array_keys(array_diff_key($form['to']['#options'], ['' => '']))));
  }

  /**
   * One form element as markup.
   *
   * @param array<string, mixed> $element
   *   The element.
   */
  private function markup(array $element): string {
    return (string) $this->container->get('renderer')->renderInIsolation($element);
  }

}
