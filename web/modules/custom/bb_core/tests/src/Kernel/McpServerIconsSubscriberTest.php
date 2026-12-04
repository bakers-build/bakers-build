<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Mcp\Event\ResponseEvent;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Implementation;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\InitializeRequest;
use Mcp\Schema\Request\ListToolsRequest;
use Mcp\Schema\Result\InitializeResult;
use Mcp\Schema\ServerCapabilities;
use Mcp\Server\Session\SessionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The MCP initialize response announces the bakers logo as server icons.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class McpServerIconsSubscriberTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'link', 'text', 'field', 'filter', 'og',
    'island', 'bb_core',
  ];

  /**
   * Icons are added and every other initialize field is kept.
   */
  public function testInitializeAddsIcons(): void {
    $capabilities = new ServerCapabilities();
    $result = new InitializeResult(
      $capabilities,
      new Implementation('n', '1', 'd', NULL, 'https://w', 't'),
      'instr',
      ['m' => 1],
      ProtocolVersion::V2025_06_18,
    );
    $request = new InitializeRequest('2025-06-18', new ClientCapabilities(), new Implementation('c', '1'));

    $response = $this->dispatch(new Response(7, $result), $request);

    self::assertSame(7, $response->id);
    $out = $response->result;
    self::assertInstanceOf(InitializeResult::class, $out);
    self::assertSame($capabilities, $out->capabilities);
    self::assertSame('instr', $out->instructions);
    self::assertSame(['m' => 1], $out->meta);
    self::assertSame(ProtocolVersion::V2025_06_18, $out->protocolVersion);
    $info = $out->serverInfo;
    self::assertSame(['n', '1', 'd'], [$info->name, $info->version, $info->description]);
    self::assertSame(['https://w', 't'], [$info->websiteUrl, $info->title]);
    self::assertCount(2, $info->icons ?? []);
    [$png, $svg] = $info->icons;
    self::assertSame(['image/png', ['192x192']], [$png->mimeType, $png->sizes]);
    self::assertSame(['image/svg+xml', ['any']], [$svg->mimeType, $svg->sizes]);
    self::assertMatchesRegularExpression('#^https?://.+/themes/custom/bb_theme/icon-192\.png$#', $png->src);
    self::assertMatchesRegularExpression('#^https?://.+/themes/custom/bb_theme/logo\.svg$#', $svg->src);
  }

  /**
   * Responses to other methods pass through unchanged.
   */
  public function testOtherMethodsUntouched(): void {
    $response = new Response(3, ['tools' => []]);
    self::assertSame($response, $this->dispatch($response, new ListToolsRequest()));
  }

  /**
   * Dispatches an SDK response event through Drupal's event dispatcher.
   *
   * @param \Mcp\Schema\JsonRpc\Response<mixed> $response
   *   The response.
   * @param \Mcp\Schema\JsonRpc\Request $request
   *   The request it answers.
   *
   * @return \Mcp\Schema\JsonRpc\Response<mixed>
   *   The response after the listeners ran.
   */
  private function dispatch(Response $response, Request $request): Response {
    $event = new ResponseEvent($response, $request, $this->createMock(SessionInterface::class));
    return $this->container->get('event_dispatcher')->dispatch($event)->getResponse();
  }

}
