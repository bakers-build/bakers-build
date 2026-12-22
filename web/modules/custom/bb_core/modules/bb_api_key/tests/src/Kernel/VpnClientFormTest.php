<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_api_key\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\bb_core\Kernel\WorkspaceReadScopeTestTrait;
use Drupal\bb_api_key\Form\VpnClientForm;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Install\VpnConsumer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A workspace admin manages the sign-in client of its own login server.
 */
#[Group('bb_core')]
#[Group('bb_api_key')]
#[RunTestsInSeparateProcesses]
final class VpnClientFormTest extends KernelTestBase {

  use WorkspaceReadScopeTestTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'serialization', 'options', 'image', 'file',
    'text', 'link', 'filter', 'field', 'state_machine', 'entity', 'og',
    'consumers', 'simple_oauth', 'views', 'path_alias', 'island', 'bb_core', 'bb_api_key',
  ];

  /**
   * The workspace with its own login server.
   */
  private BbWorkspaceInterface $workspace;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installReadScopeEnvironment();
    $this->buildTwoWorkspaceWorld();
    $workspace = $this->fixture('a', 'bb_workspace');
    self::assertInstanceOf(BbWorkspaceInterface::class, $workspace);
    $workspace->set('slug', 'side-a')->set('vpn_login_server', 'https://vpn.example.test')->save();
    $this->workspace = $workspace;
  }

  /**
   * Only an admin of this workspace reaches the form.
   */
  public function testOnlyWorkspaceAdminsReachTheForm(): void {
    $lead = $this->createAccount('lead');
    $this->addMembership($this->workspace, $lead, ['lead']);
    $contributor = $this->createAccount('contributor');
    $this->addMembership($this->workspace, $contributor, ['contributor']);
    $foreign = $this->createAccount('foreign');
    $this->addMembership($this->fixture('b', 'bb_workspace'), $foreign, ['lead']);

    self::assertTrue($this->reaches($lead));
    self::assertFalse($this->reaches($contributor));
    self::assertFalse($this->reaches($foreign));
  }

  /**
   * Creating shows the secret; posting the same form again changes nothing.
   */
  public function testCreateShowsTheSecretAndReplayIsRefused(): void {
    $created = $this->submit('Create sign-in client', 'none');
    self::assertSame([], $created->getErrors());
    $secret = $created->get('secret');
    self::assertIsString($secret);
    self::assertTrue($this->accepts($secret));
    self::assertFalse($created->isCached());

    $replayed = $this->submit('Create sign-in client', 'none');
    self::assertNotSame([], $replayed->getErrors());
    self::assertNull($replayed->get('secret'));
    self::assertTrue($this->accepts($secret));
  }

  /**
   * An existing client can be replaced and revoked.
   */
  public function testReplaceAndRevoke(): void {
    $old = VpnConsumer::issue($this->workspace);
    $new = $this->submit('Replace secret')->get('secret');
    self::assertIsString($new);
    self::assertTrue($this->accepts($new));
    self::assertFalse($this->accepts($old));

    $this->submit('Revoke');
    self::assertNull(VpnConsumer::ofWorkspace($this->workspace));
  }

  /**
   * Whether an account reaches the form's route.
   */
  private function reaches(AccountInterface $account): bool {
    return Url::fromRoute('bb_api_key.vpn_client', ['bb_workspace' => $this->workspace->getSlug()])->access($account);
  }

  /**
   * Whether the workspace's client accepts a secret.
   */
  private function accepts(string $secret): bool {
    return $this->container->get('password')->check($secret, (string) VpnConsumer::ofWorkspace($this->workspace)?->get('secret')->value);
  }

  /**
   * Presses a button of the form, as posted from a state of the client.
   */
  private function submit(string $button, ?string $seen = NULL): FormStateInterface {
    $builder = $this->container->get('form_builder');
    $state = (new FormState())->addBuildInfo('args', [$this->workspace]);
    $seen ??= $builder->buildForm(VpnClientForm::class, $state)['seen']['#value'];
    $state = (new FormState())->addBuildInfo('args', [$this->workspace])->setValues(['op' => $button, 'seen' => $seen]);
    $builder->submitForm(VpnClientForm::class, $state);
    return $state;
  }

}
