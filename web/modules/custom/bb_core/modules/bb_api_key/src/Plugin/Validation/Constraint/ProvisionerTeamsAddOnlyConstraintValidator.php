<?php

declare(strict_types=1);

namespace Drupal\bb_api_key\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\bb_api_key\ServiceAccountProvisioner;
use Drupal\bb_core\Entity\BbProjectInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates ProvisionerTeamsAddOnlyConstraint.
 */
final class ProvisionerTeamsAddOnlyConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    private readonly AccountInterface $currentUser,
    private readonly ServiceAccountProvisioner $provisioner,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('current_user'),
      $container->get(ServiceAccountProvisioner::class),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $items, Constraint $constraint): void {
    assert($constraint instanceof ProvisionerTeamsAddOnlyConstraint && $items instanceof FieldItemListInterface);
    $project = $items->getEntity();
    if ($project->isNew()
      || $this->currentUser->hasPermission('administer bakers')
      || $this->currentUser->hasPermission('edit bb_project')
      || $this->provisioner->boundWorkspaceIdOf($this->currentUser) === NULL) {
      return;
    }
    $stored = $this->entityTypeManager->getStorage('bb_project')->loadUnchanged($project->id());
    if (!$stored instanceof BbProjectInterface) {
      return;
    }
    $kept = array_column($items->getValue(), 'target_id');
    $dropped = array_diff(array_column($stored->get('teams')->getValue(), 'target_id'), $kept);
    if ($dropped !== []) {
      $this->context->addViolation($constraint->message);
    }
  }

}
