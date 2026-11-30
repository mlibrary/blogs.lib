<?php

declare(strict_types=1);

namespace Drupal\openid_connect_test_attribute\Plugin\Derivative;

use Drupal\Component\Plugin\Derivative\DeriverBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Provides two derivatives of the derived test client.
 */
class OpenIDConnectTestClientDeriver extends DeriverBase {

  /**
   * {@inheritdoc}
   */
  public function getDerivativeDefinitions($base_plugin_definition): array {
    foreach (['one' => 'One', 'two' => 'Two'] as $id => $name) {
      $this->derivatives[$id] = [
        'label' => new TranslatableMarkup('Test derived client @name', ['@name' => $name]),
      ] + $base_plugin_definition;
    }
    return $this->derivatives;
  }

}
