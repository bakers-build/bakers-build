<?php

declare(strict_types=1);

namespace Drupal\bb_core\EventSubscriber;

use Drupal\bb_core\Hook\ThemeHooks;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Mcp\Event\ResponseEvent;
use Mcp\Schema\Icon;
use Mcp\Schema\Implementation;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Result\InitializeResult;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Announces the bakers logo in the MCP server info icons.
 *
 * The final mcp_server factory sets the server info without icons, so the
 * initialize result is rebuilt here with every other field kept.
 */
final class McpServerIconsSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {}

  /**
   * Adds the PNG and SVG logo to the initialize result's server info.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    $result = $response->result;
    if ($event->getMethod() !== 'initialize' || !$result instanceof InitializeResult) {
      return;
    }
    $info = $result->serverInfo;
    $icons = [
      new Icon($this->fileUrlGenerator->generateAbsoluteString(ThemeHooks::ICON_PNG), 'image/png', ['192x192']),
      new Icon($this->fileUrlGenerator->generateAbsoluteString('themes/custom/bb_theme/logo.svg'), 'image/svg+xml', ['any']),
    ];
    $event->setResponse(new Response($response->id, new InitializeResult(
      $result->capabilities,
      new Implementation($info->name, $info->version, $info->description, $icons, $info->websiteUrl, $info->title),
      $result->instructions,
      $result->meta,
      $result->protocolVersion,
    )));
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ResponseEvent::class => 'onResponse'];
  }

}
