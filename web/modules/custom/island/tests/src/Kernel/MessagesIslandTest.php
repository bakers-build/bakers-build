<?php

declare(strict_types=1);

namespace Drupal\Tests\island\Kernel;

use Drupal\island\IslandInterface;
use Drupal\island\Plugin\Island\Messages;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Where a save's messages render: page, form errors and htmx answers.
 */
#[Group('island')]
final class MessagesIslandTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'island'];

  /**
   * Messages added after a profile build are included and consumed once.
   */
  public function testDeferredMessages(): void {
    $this->container->get('theme_installer')->install(['stark']);
    $this->container->get('config.factory')->getEditable('system.theme')->set('default', 'stark')->save();
    $manager = $this->container->get('plugin.manager.island');
    $this->assertTrue($manager->hasDefinition('messages'), 'A profile can place the reusable messages island.');
    $island = $manager->createInstance('messages');
    $this->assertInstanceOf(IslandInterface::class, $island);
    $messenger = $this->container->get('messenger');
    $messenger->addError('Invalid credentials.');
    $build = $island->build();
    $this->assertCount(1, $messenger->all()['error']);
    $messenger->addStatus('Saved after the profile was built.');
    $html = (string) $this->container->get('renderer')->renderRoot($build);
    $this->assertStringContainsString('Invalid credentials.', $html);
    $this->assertStringContainsString('Saved after the profile was built.', $html);
    $this->assertSame([], $messenger->all());
    $next = $island->build();
    $next_html = (string) $this->container->get('renderer')->renderRoot($next);
    $this->assertStringNotContainsString('Invalid credentials.', $next_html);
    $this->assertStringNotContainsString('Saved after the profile was built.', $next_html);
  }

  /**
   * A form's own place keeps its errors even when the page place renders first.
   */
  public function testFormErrorsStayAtTheForm(): void {
    $this->container->get('theme_installer')->install(['stark']);
    $this->container->get('config.factory')->getEditable('system.theme')->set('default', 'stark')->save();
    $messenger = $this->container->get('messenger');
    $messenger->addError('Name is required.');
    $messenger->addStatus('Saved.');
    $island = $this->container->get('plugin.manager.island')->createInstance('messages');
    $this->assertInstanceOf(IslandInterface::class, $island);
    $build = [
      'page' => $island->build(),
      'form' => ['#type' => 'container', '#attributes' => ['id' => 'form'], 'errors' => Messages::errors()],
    ];
    $html = (string) $this->container->get('renderer')->renderRoot($build);
    [$page, $form] = explode('id="form"', $html, 2);
    self::assertStringContainsString('Name is required.', $form);
    self::assertStringNotContainsString('Name is required.', $page);
    self::assertStringContainsString('Saved.', $page);
    self::assertStringNotContainsString('Saved.', $form);

    $none = ['errors' => Messages::errors()];
    self::assertSame('', trim((string) $this->container->get('renderer')->renderRoot($none)), 'no errors, no bar');
  }

  /**
   * An htmx answer brings the messages nothing rendered to the page's place.
   */
  public function testFragmentAnswerCarriesMessages(): void {
    $this->container->get('theme_installer')->install(['stark']);
    $this->container->get('config.factory')->getEditable('system.theme')->set('default', 'stark')->save();
    $messenger = $this->container->get('messenger');
    $messenger->addStatus('Removed Ada.');
    $html = $this->answer(new Response('<div id="island-x">row</div>'));
    self::assertMatchesRegularExpression('/^<div id="island-x">row<\/div>.*id="' . Messages::REGION_ID . '"[^>]*hx-swap-oob="innerHTML"/s', $html);
    self::assertStringContainsString('Removed Ada.', $html);
    self::assertSame([], $messenger->all(), 'shown once');

    self::assertSame('<p>quiet</p>', $this->answer(new Response('<p>quiet</p>')), 'nothing queued, nothing added');

    $messenger->addStatus('You left Crew.');
    $this->answer(new Response('', 200, ['HX-Location' => '/home']));
    $this->answer(new Response('<p>page</p>'), FALSE);
    $this->answer(new RedirectResponse('/home'));
    self::assertCount(1, $messenger->all()['status'] ?? [], 'a navigating or non-htmx answer leaves it for the next page');
  }

  /**
   * Runs one answer through the messages subscriber.
   */
  private function answer(Response $response, bool $htmx = TRUE): string {
    $request = Request::create('/');
    if ($htmx) {
      $request->headers->set('HX-Request', 'true');
    }
    $event = new ResponseEvent($this->container->get('http_kernel'), $request, HttpKernelInterface::MAIN_REQUEST, $response);
    $this->container->get('island.messages_subscriber')->onResponse($event);
    return (string) $event->getResponse()->getContent();
  }

}
