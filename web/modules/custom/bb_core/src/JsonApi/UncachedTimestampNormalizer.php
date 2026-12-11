<?php

declare(strict_types=1);

namespace Drupal\bb_core\JsonApi;

use Drupal\bb_core\Field\UncachedTimestampData;
use Drupal\serialization\Normalizer\NormalizerBase;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Normalizes UncachedTimestampData like core and bubbles its max-age 0.
 *
 * Core's timestamp normalizer drops the cacheability of the data it formats.
 */
final class UncachedTimestampNormalizer extends NormalizerBase {

  public function __construct(
    private readonly NormalizerInterface $timestamps,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function normalize(mixed $data, ?string $format = NULL, array $context = []): array|string|int|float|bool|\ArrayObject|NULL {
    $this->addCacheableDependency($context, $data);
    return $this->timestamps->normalize($data, $format, $context);
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedTypes(?string $format): array {
    return [UncachedTimestampData::class => TRUE];
  }

}
