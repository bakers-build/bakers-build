<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Entity\BbCommentInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Plugin\UiPatterns\Source\BbCommentContextSource;
use Drupal\ui_patterns\SourcePluginBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The comment inspector's ticket zone and its previous/next link rows.
 *
 * Which comments are the neighbours is TicketRelatedViewsTest's.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class CommentNavigationTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og', 'link', 'text', 'filter', 'file', 'image',
    'markdown_easy', 'bb_core', 'bb_property_access_test',
    'display_builder', 'display_builder_entity_view',
    'ui_patterns', 'ui_patterns_field', 'ui_patterns_field_formatters',
  ];

  /**
   * Home ticket for the chain under test.
   */
  private BbTicketInterface $ticket;

  /**
   * Comment author.
   */
  private UserInterface $author;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_group', 'bb_workspace', 'bb_team',
      'bb_project', 'bb_ticket', 'bb_comment', 'bb_run',
      'bb_conductor', 'bb_term', 'file',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['system', 'user']);
    $this->setUpCurrentUser(['uid' => 1], ['administer bakers']);

    $etm = $this->container->get('entity_type.manager');
    $workspace = $etm->getStorage('bb_workspace')->create([
      'name' => 'bakers.build',
      'slug' => 'bakers',
    ]);
    $workspace->save();
    $group = $etm->getStorage('bb_group')->create([
      'name' => 'bakers.build group',
      'workspace_id' => $workspace->id(),
    ]);
    $group->save();
    $project = $etm->getStorage('bb_project')->create([
      'name' => 'bakers.build',
      'key' => 'BB',
      'group_id' => $group->id(),
    ]);
    $project->save();
    $this->ticket = $this->ticket('Home', $project->id(), 'BB-1');
    $author = $this->createUser([], 'Nav Author');
    self::assertInstanceOf(UserInterface::class, $author);
    $this->author = $author;
    $this->container->get('theme_installer')->install(['bb_theme']);
  }

  /**
   * A denied ticket discloses no metadata.
   */
  public function testDeniedTicketHidesMetadata(): void {
    $target = $this->comment($this->ticket, 'summary', 200);
    $build = $this->contextSource($target)->getPropValue();
    self::assertIsArray($build);
    self::assertArrayHasKey('ticket', $build);

    $this->container->get('state')->set('bb_property_access_test.denied_tickets', [(int) $this->ticket->id()]);
    $this->container->get('entity_type.manager')->getAccessControlHandler('bb_ticket')->resetCache();
    $build = $this->contextSource($target)->getPropValue();
    self::assertIsArray($build);
    self::assertArrayNotHasKey('ticket', $build);
  }

  /**
   * A neighbour row links its comment as "Previous: <type>" or "Next: <type>".
   */
  public function testContextLinkNamesDirectionAndType(): void {
    $plan = $this->comment($this->ticket, 'plan', 100);
    foreach (['previous' => 'Previous: plan', 'next' => 'Next: plan'] as $direction => $title) {
      $definition = $this->container->get('plugin.manager.ui_patterns_prop_type')
        ->getDefinition('slot')['schema'];
      $source = $this->container->get('plugin.manager.ui_patterns_source')
        ->createInstance(
          'bb_comment_context_link',
          SourcePluginBase::buildConfiguration('content', $definition, ['source' => ['direction' => $direction]], []),
        );
      self::assertInstanceOf(SourcePluginBase::class, $source);
      $source->setContextValue('entity', $plan);
      $build = $source->getPropValue();
      self::assertIsArray($build);
      $link = $build['#props']['links'][0];
      self::assertSame($title, $link['title']);
      self::assertStringContainsString((string) $plan->uuid(), $link['url']);
      self::assertSame('_self', $link['target']);
    }
  }

  /**
   * Creates a ticket in the fixture project.
   */
  private function ticket(string $title, int|string $project_id, string $identifier): BbTicketInterface {
    $ticket = $this->container->get('entity_type.manager')
      ->getStorage('bb_ticket')
      ->create([
        'title' => $title,
        'project_id' => $project_id,
        'identifier' => $identifier,
        'workflow' => 'bb_work',
        'state' => 'working',
      ]);
    $ticket->save();
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    return $ticket;
  }

  /**
   * Creates a comment on a ticket at a created timestamp.
   */
  private function comment(BbTicketInterface $ticket, string $type, int $created): BbCommentInterface {
    $comment = $this->container->get('entity_type.manager')
      ->getStorage('bb_comment')
      ->create([
        'ticket_id' => $ticket->id(),
        'author' => $this->author->id(),
        'body' => ['value' => $type . ' body', 'format' => 'bb_rich'],
        'type' => $type,
      ]);
    self::assertInstanceOf(BbCommentInterface::class, $comment);
    $comment->setCreatedTime($created);
    $comment->save();
    return $comment;
  }

  /**
   * Instantiates the comment context source bound to one comment.
   */
  private function contextSource(BbCommentInterface $comment): BbCommentContextSource {
    $definition = $this->container->get('plugin.manager.ui_patterns_prop_type')
      ->getDefinition('slot')['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')
      ->createInstance(
        'bb_comment_context',
        SourcePluginBase::buildConfiguration('content', $definition, ['source' => []], []),
      );
    self::assertInstanceOf(BbCommentContextSource::class, $source);
    $source->setContextValue('entity', $comment);
    return $source;
  }

}
