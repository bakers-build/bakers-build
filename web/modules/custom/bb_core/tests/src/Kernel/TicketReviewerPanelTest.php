<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\bb_core\Plugin\UiPatterns\Source\BbTicketReviewerPanelSource;
use Drupal\ui_patterns\SourcePluginBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A listed reviewer sees what is due, where to test and how to answer.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class TicketReviewerPanelTest extends KernelTestBase {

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
   * The listed reviewer.
   */
  private UserInterface $reviewer;

  /**
   * The assignee, who is not a reviewer.
   */
  private UserInterface $assignee;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach ([
      'user', 'og_membership', 'bb_group', 'bb_project', 'bb_conductor',
      'bb_ticket', 'bb_comment', 'bb_run', 'bb_term',
    ] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['user']);
    $this->createUser([], 'uid1-dummy');
    $reviewer = $this->createUser(['administer bakers'], 'reviewer');
    $assignee = $this->createUser(['administer bakers'], 'assignee');
    self::assertInstanceOf(UserInterface::class, $reviewer);
    self::assertInstanceOf(UserInterface::class, $assignee);
    $this->reviewer = $reviewer;
    $this->assignee = $assignee;
    $this->container->get('theme_installer')->install(['bb_theme']);
  }

  /**
   * The reviewer sees the due test, the merge request, Testing and the rule.
   */
  public function testTheReviewerSeesWhatIsDueAndHowToAnswer(): void {
    $ticket = $this->ticket([
      'labels' => [$this->label('ready-to-test')],
      'links' => [
        ['uri' => 'https://github.com/acme/shop/pull/7', 'title' => 'PR 7'],
        ['uri' => 'https://github.com/acme/shop/pull/9', 'title' => 'PR 9'],
      ],
    ]);
    $html = $this->panel($ticket, $this->reviewer);

    self::assertStringContainsString('Test the result.', $html);
    self::assertStringNotContainsString('Confirm the verdict', $html, 'Without human-review only the test is due.');
    self::assertStringContainsString('href="https://github.com/acme/shop/pull/9"', $html, 'The newest merge request.');
    self::assertStringNotContainsString('pull/7', $html);
    self::assertStringContainsString('href="' . $ticket->toUrl()->toString() . '/testing"', $html);
    self::assertStringContainsString('A submitted review publishes your findings once the assignee chooses Accept; it confirms no verdict and authorizes no merge. Those are a ticket comment newer than the verdict.', $html);
  }

  /**
   * Under human-review the verdict and the merge are due too.
   */
  public function testHumanReviewAddsVerdictAndMerge(): void {
    $html = $this->panel($this->ticket(['labels' => [$this->label('human-review')]]), $this->reviewer);

    self::assertStringContainsString('Confirm the verdict and authorize the merge in a ticket comment.', $html);
    self::assertStringContainsString('not available', $html, 'No merge request yet.');
  }

  /**
   * Before ready-to-test the panel does not point to the Testing tab.
   */
  public function testWhereNoteNeedsReadyToTest(): void {
    $html = $this->panel($this->ticket(), $this->reviewer);

    self::assertStringContainsString('Test the result.', $html);
    self::assertStringNotContainsString('Testing tab', $html);
    self::assertStringNotContainsString('/testing"', $html);
  }

  /**
   * Someone who is not a listed reviewer sees no panel.
   */
  public function testNonReviewerSeesNothing(): void {
    self::assertStringNotContainsString('Your review', $this->panel($this->ticket(), $this->assignee));
  }

  /**
   * A ticket assigned to the assignee and reviewed by the reviewer.
   *
   * @param array<string, mixed> $values
   *   Extra field values.
   */
  private function ticket(array $values = []): BbTicketInterface {
    $project = $this->container->get('entity_type.manager')->getStorage('bb_project')->create(['name' => 'p']);
    $project->save();
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create($values + [
      'title' => 'Reviewed ticket',
      'workflow' => 'bb_work',
      'state' => 'review',
      'project_id' => $project->id(),
      'assignee_user_id' => $this->assignee->id(),
      'reviewers' => [$this->reviewer->id()],
    ]);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    $ticket->save();
    return $ticket;
  }

  /**
   * A saved label term's id.
   */
  private function label(string $name): int|string|null {
    $label = $this->container->get('entity_type.manager')->getStorage('bb_term')
      ->create(['vid' => 'label', 'name' => $name]);
    $label->save();
    return $label->id();
  }

  /**
   * The panel's markup as one account reads it.
   */
  private function panel(BbTicketInterface $ticket, UserInterface $reader): string {
    $this->setCurrentUser($reader);
    $definition = $this->container->get('plugin.manager.ui_patterns_prop_type')->getDefinition('slot')['schema'];
    $source = $this->container->get('plugin.manager.ui_patterns_source')->createInstance(
      'bb_ticket_reviewer_panel',
      SourcePluginBase::buildConfiguration('content', $definition, [], []),
    );
    self::assertInstanceOf(BbTicketReviewerPanelSource::class, $source);
    $source->setContextValue('entity', $ticket);
    $build = $source->getPropValue();
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

}
