<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Template\Attribute;
use Drupal\Core\Url;
use Drupal\bb_core\Entity\BbWorkspaceInterface;
use Drupal\bb_core\Plugin\UiPatterns\Source\CreateActionSource;
use Drupal\island\Form\WrappedDialogFormBase;

/**
 * What the dialogs about a workspace's private network share.
 *
 * Opened over the workspace settings, and full pages without JavaScript.
 */
abstract class VpnFormBase extends WrappedDialogFormBase {

  /**
   * {@inheritdoc}
   */
  protected function returnUrl(): Url {
    $url = parent::returnUrl();
    $workspace = $this->getRequest()->attributes->get('bb_workspace');
    if ($url->isRouted() && $url->getRouteName() === '<front>' && $workspace instanceof BbWorkspaceInterface) {
      return Url::fromRoute('bb_core.bb_workspace.settings', ['bb_workspace' => $workspace->getSlug()]);
    }
    return $url;
  }

  /**
   * Swaps the whole dialog, so new buttons replace the submitted ones.
   *
   * @param array<string, mixed> $form
   *   The form.
   */
  protected function replaceHull(array &$form): void {
    if ($this->isDialogRequest()) {
      $form['#attached']['http_header'][] = ['HX-Retarget', '#' . CreateActionSource::TARGET_ID, TRUE];
      $form['#attached']['http_header'][] = ['HX-Reselect', 'dialog:not(dialog dialog)', TRUE];
      $form['#attached']['http_header'][] = ['HX-Reswap', 'innerHTML', TRUE];
    }
  }

  /**
   * A note above the actions.
   *
   * @return array<string, mixed>
   *   The component.
   */
  protected function note(string $tone, string $text): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:note',
      '#props' => ['tone' => $tone],
      '#slots' => ['body' => $text],
      '#picker_region' => 'lines',
    ];
  }

  /**
   * A captioned value with a copy button.
   *
   * @return array<string, array<string, mixed>>
   *   The caption and the copy item.
   */
  protected function copyItem(string $key, string $caption, string $label, string $value): array {
    return [
      $key . '_label' => [
        '#type' => 'component',
        '#component' => 'bb_theme:text',
        '#props' => ['text' => $caption, 'size' => 'meta', 'tone' => 'light'],
        '#picker_region' => 'lines',
      ],
      $key => [
        '#type' => 'component',
        '#component' => 'bb_theme:setup_command',
        '#props' => ['command' => $value, 'label' => $label],
        '#picker_region' => 'lines',
      ],
    ];
  }

  /**
   * A button that closes the dialog, or leaves the page without JavaScript.
   *
   * @return array<string, mixed>
   *   The component.
   */
  protected function closeButton(string $variant, string $label): array {
    return [
      '#type' => 'component',
      '#component' => 'bb_theme:button',
      '#props' => [
        'variant' => $variant,
        'label' => $label,
        'href' => $this->returnUrl()->toString(),
        'attributes' => new Attribute(['data-dialog-cancel' => 'data-dialog-cancel']),
      ],
    ];
  }

  /**
   * The workspace the form was opened for.
   */
  protected function workspace(FormStateInterface $form_state): BbWorkspaceInterface {
    $workspace = $form_state->get('workspace');
    assert($workspace instanceof BbWorkspaceInterface);
    return $workspace;
  }

}
