<?php

declare(strict_types=1);

namespace Drupal\Tests\bb_core\Kernel;

use Drupal\bb_core\Entity\BbTicketInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetInterface;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Covers the duration widget: seconds stored, whole hours or H:MM typed.
 */
#[Group('bb_core')]
#[RunTestsInSeparateProcesses]
final class DurationWidgetTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var array<string>
   */
  protected static $modules = [
    'file', 'image',
    'system', 'user', 'options', 'entity', 'state_machine',
    'field', 'og',
    'link', 'text', 'filter', 'bb_core',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'og_membership', 'bb_group', 'bb_project', 'bb_ticket'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installConfig(['user']);
  }

  /**
   * A stored estimate is offered as H:MM in a bb_time duration input.
   */
  public function testRendersSecondsAsHoursAndMinutes(): void {
    $element = $this->element(23400);
    self::assertSame('bb_time', $element['value']['#type']);
    self::assertSame('duration', $element['value']['#mode']);
    self::assertSame('6:30', $element['value']['#default_value']);
    self::assertSame(2147483647, $element['value']['#maximum'], 'The integer column bounds the input.');
    self::assertSame('', $this->element(NULL)['value']['#default_value']);
  }

  /**
   * Typed hours are stored as seconds; empty and zero store nothing.
   */
  public function testStoresTypedHoursAsSeconds(): void {
    $massage = fn (string $typed): mixed => $this->widget()->massageFormValues([['value' => $typed]], [], new FormState())[0]['value'];
    self::assertSame(21600, $massage('6'));
    self::assertSame(21600, $massage('6:00'));
    self::assertSame(23400, $massage('6:30'));
    self::assertNull($massage(''));
    self::assertNull($massage('0:00'));
  }

  /**
   * The ticket's time estimate items, holding these seconds.
   */
  private function items(?int $seconds): FieldItemListInterface {
    $ticket = $this->container->get('entity_type.manager')->getStorage('bb_ticket')->create(['time_estimate' => $seconds]);
    self::assertInstanceOf(BbTicketInterface::class, $ticket);
    return $ticket->get('time_estimate');
  }

  /**
   * The bb_duration widget on the ticket's time estimate.
   */
  private function widget(): WidgetInterface {
    $widget = $this->container->get('plugin.manager.field.widget')->getInstance([
      'field_definition' => $this->items(NULL)->getFieldDefinition(),
      'form_mode' => 'property',
      'configuration' => ['type' => 'bb_duration', 'settings' => [], 'third_party_settings' => []],
    ]);
    assert($widget instanceof WidgetInterface);
    return $widget;
  }

  /**
   * The widget's form element for an estimate of these seconds.
   *
   * @return array<string, mixed>
   *   The element.
   */
  private function element(?int $seconds): array {
    $form = [];
    return $this->widget()->formElement($this->items($seconds), 0, [], $form, new FormState());
  }

}
