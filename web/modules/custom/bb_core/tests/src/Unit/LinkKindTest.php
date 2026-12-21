<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Unit;

use Drupal\bb_core\Link\LinkKind;
use Drupal\Tests\UnitTestCase;

/**
 * @coversDefaultClass \Drupal\bb_core\Link\LinkKind
 *
 * @group bb_core
 */
final class LinkKindTest extends UnitTestCase {

  /**
   * @covers ::fromUri
   *
   * @dataProvider provideUris
   */
  public function testFromUri(string $uri, string $expected): void {
    $this->assertSame($expected, LinkKind::fromUri($uri));
  }

  /**
   * Data provider for testFromUri().
   *
   * @return array<string, array{string, string}>
   *   URI and its expected kind.
   */
  public static function provideUris(): array {
    return [
      'merge request' => ['https://git.key-tec.de/g/p/-/merge_requests/42', LinkKind::MR],
      'pipeline' => ['https://git.key-tec.de/g/p/-/pipelines/99', LinkKind::CI],
      'job' => ['https://git.key-tec.de/g/p/-/jobs/7', LinkKind::CI],
      'tree/branch' => ['https://git.key-tec.de/g/p/-/tree/main', LinkKind::BRANCH],
      'commits' => ['https://git.key-tec.de/g/p/-/commits/main', LinkKind::BRANCH],
      'branches' => ['https://git.key-tec.de/g/p/-/branches', LinkKind::BRANCH],
      'arbitrary doc' => ['https://example.com/spec.pdf', LinkKind::DOC],
      'gitlab project root' => ['https://git.key-tec.de/g/p', LinkKind::DOC],
      'empty' => ['', LinkKind::DOC],
      // Report artifact URLs also contain '/-/jobs/'; report must win over ci.
      'bdd report artifact' => [
        'https://git.key-tec.de/g/p/-/jobs/7/artifacts/file/playwright-report/index.html',
        LinkKind::REPORT,
      ],
      'pages report' => ['https://g.pages.key-tec.de/p/playwright-report/index.html', LinkKind::REPORT],
      'designbook' => ['https://example.com/designbook/board-card', LinkKind::DESIGN],
      // A worktree ddev baseURL page (a testable surface) classifies as ddev.
      'ddev board' => ['https://bb-131.ddev.site/board', LinkKind::DDEV],
      'ddev ticket surface' => ['https://bb-131.ddev.site/admin/bakers/ticket/abc', LinkKind::DDEV],
      // The ddev arm must not steal a GitLab MR URL — the specific MR arm wins,
      // even for a (hypothetical) ddev-hosted merge request.
      'ddev-hosted merge request stays mr' => ['https://bb-131.ddev.site/g/p/-/merge_requests/42', LinkKind::MR],
      // A Slack thread permalink is a chat; other Slack pages stay doc.
      'slack thread permalink' => ['https://acme.slack.com/archives/C0123ABCD/p1700000000000100', LinkKind::CHAT],
      'slack permalink with thread query' => [
        'https://acme.slack.com/archives/C0123ABCD/p1700000000000200?thread_ts=1700000000.000100&cid=C0123ABCD',
        LinkKind::CHAT,
      ],
      'slack non-archive page stays doc' => ['https://acme.slack.com/team/U0123ABCD', LinkKind::DOC],
      // GitHub shapes, so a GitHub project's links sort into Code.
      'github pull' => ['https://github.com/o/r/pull/485', LinkKind::MR],
      'github actions run' => ['https://github.com/o/r/actions/runs/123', LinkKind::CI],
      'github checks' => ['https://github.com/o/r/commit/abc/checks', LinkKind::CI],
      'github tree' => ['https://github.com/o/r/tree/feat/x', LinkKind::BRANCH],
      'github commit' => ['https://github.com/o/r/commit/abc123', LinkKind::BRANCH],
      'github repo root stays doc' => ['https://github.com/o/r', LinkKind::DOC],
      // A ticket's login entry point, also on a ddev site.
      'ticket entry point' => [
        'https://app.example.com/bakers/ticket/bakers-1/link/login?user=north-lead&path=/',
        LinkKind::ENTRY,
      ],
      'ddev ticket entry point' => [
        'https://bb-131.ddev.site/bakers/ticket/bakers-1/link/login?user=north-lead',
        LinkKind::ENTRY,
      ],
      'entry point path stays entry' => [
        'https://app.example.com/bakers/ticket/bakers-1/link/login?path=/checks',
        LinkKind::ENTRY,
      ],
    ];
  }

  /**
   * The exposed constant lists every kind fromUri() can return.
   */
  public function testKindsConstantIsComplete(): void {
    $this->assertSame(['mr', 'ci', 'branch', 'doc', 'report', 'design', 'ddev', 'chat', 'entry'], LinkKind::KINDS);
  }

}
