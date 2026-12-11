<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\bb_core\Link\LinkKind;
use Drupal\bb_core\Ticket\TicketLinkGroups;
use PHPUnit\Framework\Attributes\Group;

/**
 * A ticket's links sorted into the header strip and the Testing tab.
 *
 * A pure mapper over the raw `links` field value
 * (`$ticket->get('links')->getValue()`): nothing loads or requests.
 */
#[Group('bb_core')]
final class TicketLinkGroupsTest extends UnitTestCase {

  /**
   * Code comes before Context; test links and their kinds stay out.
   */
  public function testStripGroupsCodeThenContext(): void {
    $groups = TicketLinkGroups::strip($this->oneLinkPerKind(), 'https://jira.example.com/browse/X-1');

    self::assertSame(['Code', 'Context'], array_column($groups, 'label'));
    self::assertSame(
      [LinkKind::MR, LinkKind::CI, LinkKind::BRANCH],
      array_column($groups[0]['links'], 'kind'),
    );
    self::assertSame(
      ['Docs', 'Designbook', 'Slack thread', 'Origin'],
      array_column($groups[1]['links'], 'title'),
    );
    $urls = array_merge(...array_map(static fn(array $g): array => array_column($g['links'], 'url'), $groups));
    self::assertNotContains('https://bb-142.ddev.site/admin/bakers/tickets', $urls);
    self::assertNotContains('https://gitlab.example.com/g/g/-/jobs/1/artifacts/file/r/index.html', $urls);
  }

  /**
   * The origin is the last Context link, kind doc.
   */
  public function testOriginIsTheLastContextLink(): void {
    $groups = TicketLinkGroups::strip([], 'https://jira.example.com/browse/X-1');

    self::assertSame(
      [
        [
          'label' => 'Context',
          'links' => [['url' => 'https://jira.example.com/browse/X-1', 'title' => 'Origin', 'kind' => LinkKind::DOC]],
        ],
      ],
      $groups,
    );
  }

  /**
   * A group without links is left out; nothing at all is no groups.
   */
  public function testStripLeavesEmptyGroupsOut(): void {
    self::assertSame([], TicketLinkGroups::strip([], ''));

    $groups = TicketLinkGroups::strip([$this->link('https://github.com/o/r/pull/1', 'PR #1')], '');
    self::assertSame(['Code'], array_column($groups, 'label'));
  }

  /**
   * A stored `doc` kind from before the GitHub shapes is derived again.
   */
  public function testStoredDocKindIsDerivedAgain(): void {
    $groups = TicketLinkGroups::strip([
      $this->link('https://github.com/o/r/pull/485', 'PR #485', ['bakers' => ['kind' => LinkKind::DOC]]),
    ], '');

    self::assertSame(['Code'], array_column($groups, 'label'));
    self::assertSame(LinkKind::MR, $groups[0]['links'][0]['kind']);
  }

  /**
   * A valid non-doc stored kind wins over the URI.
   */
  public function testValidStoredKindWinsOverTheUri(): void {
    $groups = TicketLinkGroups::strip([
      $this->link('https://example.com/anything', 'A design', ['bakers' => ['kind' => LinkKind::DESIGN]]),
    ], '');

    self::assertSame(LinkKind::DESIGN, $groups[0]['links'][0]['kind']);
  }

  /**
   * An unknown or missing stored kind falls back to the URI.
   */
  public function testUnknownOrMissingStoredKindFallsBackToTheUri(): void {
    $groups = TicketLinkGroups::strip([
      $this->link('https://gitlab.example.com/g/g/-/merge_requests/88', 'MR', ['bakers' => ['kind' => 'nonsense']]),
      ['uri' => 'https://gitlab.example.com/g/g/-/pipelines/1', 'title' => 'Pipeline'],
    ], '');

    self::assertSame([LinkKind::MR, LinkKind::CI], array_column($groups[0]['links'], 'kind'));
  }

  /**
   * Only http(s) URLs become links: a stored script or data URL is left out.
   */
  public function testOnlyWebUrlsBecomeLinks(): void {
    $values = [
      ['uri' => 'javascript:alert(1)', 'title' => 'Script', 'options' => ['bakers' => ['kind' => LinkKind::MR]]],
      ['uri' => 'data:text/html,x', 'title' => 'Data', 'options' => ['bakers' => ['kind' => LinkKind::REPORT]]],
      $this->link('https://example.com/spec', 'Spec'),
    ];

    $groups = TicketLinkGroups::strip($values, 'javascript:alert(1)');
    self::assertSame(['https://example.com/spec'], array_column($groups[0]['links'] ?? [], 'url'));
    self::assertCount(1, $groups);
    self::assertSame([], TicketLinkGroups::testLinks($values));
  }

  /**
   * A link without a title is named by its host, never left empty.
   */
  public function testUntitledLinkIsNamedByItsHost(): void {
    $groups = TicketLinkGroups::strip([$this->link('https://docs.example.com/a/b', '')], '');

    self::assertSame('docs.example.com', $groups[0]['links'][0]['title']);
  }

  /**
   * The test links are the report and ddev rows only, in field order.
   */
  public function testTestLinksKeepReportAndDdevOnly(): void {
    $rows = TicketLinkGroups::testLinks($this->oneLinkPerKind());

    self::assertSame([LinkKind::DDEV, LinkKind::REPORT], array_column($rows, 'kind'));
    self::assertSame([], TicketLinkGroups::testLinks([$this->link('https://github.com/o/r/pull/1', 'PR')]));
  }

  /**
   * A report row passes through the counts it carries and nothing else.
   */
  public function testReportRowCarriesOnlyItsStoredCounts(): void {
    $uri = 'https://gitlab.example.com/g/g/-/jobs/1/artifacts/file/playwright-report/index.html';
    $plain = TicketLinkGroups::testLinks([$this->link($uri, 'Report')]);
    self::assertSame(['url', 'title', 'kind'], array_keys($plain[0]));

    $counted = TicketLinkGroups::testLinks([
      $this->link($uri, 'Report', [
        'bakers' => ['kind' => LinkKind::REPORT, 'passed' => 46, 'failed' => 2, 'duration' => '3m 41s'],
      ]),
    ]);
    self::assertSame(46, $counted[0]['passed']);
    self::assertSame(2, $counted[0]['failed']);
    self::assertSame('3m 41s', $counted[0]['duration']);
  }

  /**
   * One link of every kind, in an order no kind sort would produce.
   *
   * @return array<array<string, mixed>>
   *   A raw `links` field value.
   */
  private function oneLinkPerKind(): array {
    return [
      $this->link('https://example.com/readme', 'Docs', ['bakers' => ['kind' => LinkKind::DOC]]),
      $this->link('https://gitlab.example.com/g/g/-/merge_requests/88', 'MR !88'),
      $this->link('https://bb-142.ddev.site/admin/bakers/tickets', 'Worktree'),
      $this->link('https://gitlab.example.com/g/g/-/pipelines/48213', 'Pipeline'),
      $this->link('https://example.com/designbook/index.html', 'Designbook'),
      $this->link('https://gitlab.example.com/g/g/-/tree/feat/x', 'Branch'),
      $this->link('https://gitlab.example.com/g/g/-/jobs/1/artifacts/file/r/index.html', 'Report'),
      $this->link('https://acme.slack.com/archives/C0123ABCD/p1700000000000100', 'Slack thread'),
    ];
  }

  /**
   * One raw link-field item, classified the way `preSave()` would classify it.
   *
   * @param string $uri
   *   The link URI.
   * @param string $title
   *   The link title.
   * @param array<string, mixed>|null $options
   *   The stored options, or NULL to derive them as `LinkNormalizer` does.
   *
   * @return array<string, mixed>
   *   The raw field item.
   */
  private function link(string $uri, string $title, ?array $options = NULL): array {
    return [
      'uri' => $uri,
      'title' => $title,
      'options' => $options ?? ['bakers' => ['kind' => LinkKind::fromUri($uri)]],
    ];
  }

}
