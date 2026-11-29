<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\Core\Plugin\Context\EntityContext;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Plugin\UiPatterns\Source\BbFieldSource;
use Drupal\ui_patterns\SourcePluginBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A field reaches a row only as far as the reader may view it.
 *
 * Whether the reader may view the field varies by reader, so the source
 * carries the access result's cacheability, allowed or not.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class BbFieldSourceTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'ui_patterns',
    'link', 'text', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['user']);
    // UID 1 bypasses field access; the tested accounts must not be it.
    $this->createUser([], 'uid1-dummy');
  }

  /**
   * The owner sees their own mail; another reader gets nothing.
   */
  public function testFieldValueFollowsTheReadersAccessAndVariesByIt(): void {
    $owner = $this->createUser([], 'owner');
    $other = $this->createUser([], 'other');
    self::assertInstanceOf(UserInterface::class, $owner);
    self::assertInstanceOf(UserInterface::class, $other);

    $this->setCurrentUser($owner);
    $source = $this->mailSource($owner);
    self::assertSame($owner->getEmail(), $source->getPropValue());
    self::assertContains('user', $source->getCacheContexts());

    $this->setCurrentUser($other);
    $source = $this->mailSource($owner);
    self::assertNull($source->getPropValue());
    self::assertContains('user', $source->getCacheContexts(), 'A denied field still varies by reader.');
  }

  /**
   * A string prop source reading an account's mail.
   */
  private function mailSource(UserInterface $account): BbFieldSource {
    $definition = $this->container->get('plugin.manager.ui_patterns_prop_type')->getDefinition('string')['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance(
      'bb_field',
      SourcePluginBase::buildConfiguration('mail', $definition, ['source' => ['field' => 'mail']], ['entity' => EntityContext::fromEntity($account)]),
    );
    self::assertInstanceOf(BbFieldSource::class, $source);
    return $source;
  }

}
