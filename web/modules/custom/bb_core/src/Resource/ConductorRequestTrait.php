<?php

declare(strict_types=1);

namespace Drupal\bb_core\Resource;

use Symfony\Component\HttpFoundation\Request;

/**
 * Reads the attributes a runner sends with a heartbeat or a claim.
 */
trait ConductorRequestTrait {

  /**
   * Reads conductor_id, accepting legacy machine_id as an alias.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming HTTP request.
   *
   * @return string
   *   The registration id, or an empty string when neither is sent.
   */
  private function registrationId(Request $request): string {
    $attributes = $this->requestAttributes($request);
    if (isset($attributes['conductor_id']) && is_string($attributes['conductor_id']) && $attributes['conductor_id'] !== '') {
      return $attributes['conductor_id'];
    }
    if (isset($attributes['machine_id']) && is_string($attributes['machine_id']) && $attributes['machine_id'] !== '') {
      return $attributes['machine_id'];
    }
    return '';
  }

  /**
   * Decodes and returns the data.attributes map from the JSON:API request body.
   *
   * Returns an empty array when the body is absent or does not conform to the
   * expected JSON:API structure.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming HTTP request.
   *
   * @return array<string, mixed>
   *   The decoded attributes map, or an empty array.
   */
  private function requestAttributes(Request $request): array {
    $raw = $request->getContent();
    if ($raw === '') {
      return [];
    }
    $decoded = json_decode($raw, TRUE);
    return is_array($decoded) && isset($decoded['data']['attributes']) && is_array($decoded['data']['attributes'])
      ? $decoded['data']['attributes']
      : [];
  }

  /**
   * Extracts the lease_seconds attribute from the request body.
   *
   * Falls back to 300 seconds when the attribute is absent or non-numeric.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The incoming HTTP request.
   *
   * @return int
   *   The requested lease duration in seconds.
   */
  private function leaseSeconds(Request $request): int {
    $attributes = $this->requestAttributes($request);
    return isset($attributes['lease_seconds']) && is_numeric($attributes['lease_seconds'])
      ? (int) $attributes['lease_seconds']
      : 300;
  }

}
