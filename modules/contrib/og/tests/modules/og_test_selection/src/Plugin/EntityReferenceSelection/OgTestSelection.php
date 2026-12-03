<?php

declare(strict_types=1);

namespace Drupal\og_test_selection\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\og\Plugin\EntityReferenceSelection\OgSelection;

/**
 * Provides a custom OG selection handler for tests.
 */
#[EntityReferenceSelection(
  id: 'og:test_selection',
  label: new TranslatableMarkup('OG test selection'),
  group: 'og',
  weight: 0,
  entity_types: ['entity_test', 'node'],
)]
class OgTestSelection extends OgSelection {}
