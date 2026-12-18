<?php

declare(strict_types=1);

namespace Drupal\bb_addon\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\bb_addon\Preview\PreviewNames;
use Drupal\bb_addon\Preview\PreviewSettings;
use Drupal\bb_core\Entity\BbConductorInterface;
use Drupal\bb_core\Entity\BbTicketInterface;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Preview server tokens and host names.
 */
final class PreviewCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly PreviewNames $names,
    private readonly PreviewSettings $settings,
  ) {
    parent::__construct();
  }

  /**
   * Issues a conductor's preview token, or revokes it.
   *
   * @param string $conductor
   *   The runner ID (conductor_id) or entity ID.
   * @param array<string, bool> $options
   *   The options.
   */
  #[CLI\Command(name: 'bb:preview-token')]
  #[CLI\Argument(name: 'conductor', description: 'The runner ID or entity ID.')]
  #[CLI\Option(name: 'revoke', description: 'Revoke the token instead of issuing one.')]
  #[CLI\Usage(name: 'drush bb:preview-token cw-framework-bakers-conductor', description: 'Prints a new token; the earlier one stops working.')]
  public function token(string $conductor, array $options = ['revoke' => FALSE]): string {
    $entity = $this->conductor($conductor);
    if ($options['revoke']) {
      $this->names->revokeToken($entity);
      $this->logger()?->success(dt('Revoked the preview token of @id.', ['@id' => $entity->getConductorId()]));
      return '';
    }
    return $this->names->issueToken($entity);
  }

  /**
   * Prints the preview host the server assigns to a ticket's link.
   */
  #[CLI\Command(name: 'bb:preview-host')]
  #[CLI\Argument(name: 'ticket', description: 'The ticket identifier, e.g. BAKERS-12.')]
  #[CLI\Argument(name: 'key', description: 'The link key, e.g. web.')]
  public function host(string $ticket, string $key): string {
    $tickets = $this->entityTypeManager->getStorage('bb_ticket')->loadByProperties(['identifier' => strtoupper($ticket)]);
    $entity = reset($tickets);
    $conductor = $entity instanceof BbTicketInterface ? $entity->getConductor() : NULL;
    if ($conductor === NULL) {
      throw new \InvalidArgumentException("Ticket $ticket does not exist or has no runner.");
    }
    $domain = $this->settings->domain() ?? throw new \RuntimeException('No preview domain is set (PREVIEW_DOMAIN).');
    return $this->names->assigned($conductor, $entity, $key) . ".$domain";
  }

  /**
   * Loads a conductor by runner ID or entity ID.
   */
  private function conductor(string $id): BbConductorInterface {
    $storage = $this->entityTypeManager->getStorage('bb_conductor');
    $found = $storage->loadByProperties(['conductor_id' => $id]);
    $conductor = reset($found) ?: (ctype_digit($id) ? $storage->load($id) : NULL);
    if (!$conductor instanceof BbConductorInterface) {
      throw new \InvalidArgumentException("Runner $id does not exist.");
    }
    return $conductor;
  }

}
