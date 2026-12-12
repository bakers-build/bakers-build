<?php

declare(strict_types=1);

namespace Drupal\bb_oauth_device\Entities;

use League\OAuth2\Server\Entities\DeviceCodeEntityInterface;
use League\OAuth2\Server\Entities\Traits\DeviceCodeTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

/**
 * The device code value object handed to and from league's grant.
 */
class DeviceCodeEntity implements DeviceCodeEntityInterface {

  use EntityTrait;
  use TokenEntityTrait;
  use DeviceCodeTrait;

  /**
   * The label the asking machine gave itself, unverified.
   */
  protected ?string $machineLabel = NULL;

  /**
   * The label the asking machine gave itself, if any.
   */
  public function getMachineLabel(): ?string {
    return $this->machineLabel;
  }

  /**
   * Sets the label the asking machine gave itself.
   */
  public function setMachineLabel(?string $machineLabel): void {
    $this->machineLabel = $machineLabel;
  }

}
