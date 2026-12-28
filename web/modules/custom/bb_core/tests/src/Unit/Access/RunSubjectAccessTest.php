<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\bb_core\Access\BbRunAccessControlHandler;
use Drupal\bb_core\Entity\BbRunInterface;
use Drupal\bb_core\Entity\RunSubjectInterface;
use Drupal\entity\EntityPermissionProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Managing a run follows its subject, also when that is not a ticket.
 */
#[Group('bb_core')]
final class RunSubjectAccessTest extends UnitTestCase {

  /**
   * Run update access is the subject's update access.
   */
  #[TestWith([TRUE])]
  #[TestWith([FALSE])]
  public function testRunFollowsItsSubject(bool $allowed): void {
    $contexts = $this->createMock(CacheContextsManager::class);
    $contexts->method('assertValidTokens')->willReturn(TRUE);
    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $contexts);
    \Drupal::setContainer($container);

    $account = $this->createMock(AccountInterface::class);
    $account->method('id')->willReturn(7);
    $account->method('hasPermission')->willReturn(FALSE);

    $subject = $this->createMock(RunSubjectInterface::class);
    $subject->method('access')->with('update', $account, TRUE)->willReturn(AccessResult::allowedIf($allowed));

    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('en');
    $run = $this->createMock(BbRunInterface::class);
    $run->method('getEntityTypeId')->willReturn('bb_run');
    $run->method('language')->willReturn($language);
    $run->method('getCacheTags')->willReturn([]);
    $run->method('getCacheContexts')->willReturn([]);
    $run->method('getCacheMaxAge')->willReturn(-1);
    $run->method('getSubject')->willReturn($subject);

    $entity_type = $this->createMock(EntityTypeInterface::class);
    $entity_type->method('id')->willReturn('bb_run');
    $entity_type->method('getAdminPermission')->willReturn('administer bakers');
    $entity_type->method('hasHandlerClass')->willReturn(TRUE);
    $entity_type->method('getHandlerClass')->willReturn(EntityPermissionProvider::class);
    $handler = new BbRunAccessControlHandler($entity_type);
    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('invokeAll')->willReturn([]);
    $handler->setModuleHandler($module_handler);

    self::assertSame($allowed, $handler->access($run, 'update', $account));
  }

}
