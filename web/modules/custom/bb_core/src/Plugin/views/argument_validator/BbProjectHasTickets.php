<?php

declare(strict_types=1);

namespace Drupal\bb_core\Plugin\views\argument_validator;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\bb_core\Entity\BbProjectInterface;
use Drupal\bb_core\Ticket\ProjectOverviewTickets;
use Drupal\views\Attribute\ViewsArgumentValidator;
use Drupal\views\Plugin\views\argument_validator\Entity;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Accepts a viewable project only while the viewer may view one of its tickets.
 *
 * A failed argument renders nothing, so an Overview list stays away from a
 * project the viewer sees no ticket of, where the page shows its empty state.
 */
#[ViewsArgumentValidator(
  id: 'bb_project_has_tickets',
  title: new TranslatableMarkup('bakers.build project with viewable tickets'),
)]
final class BbProjectHasTickets extends Entity {

  /**
   * Answers whether the viewer may view any ticket of the project.
   */
  protected ProjectOverviewTickets $overview;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $plugin_definition['entity_type'] = 'bb_project';
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->overview = $container->get(ProjectOverviewTickets::class);
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function validateArgument(mixed $argument): bool {
    if (!parent::validateArgument($argument)) {
      return FALSE;
    }
    $project = $this->entityTypeManager->getStorage('bb_project')->load($argument);
    return $project instanceof BbProjectInterface && $this->overview->hasTickets($project);
  }

}
