<?php

declare(strict_types=1);

namespace Drupal\openid_connect_test_attribute\Plugin\OpenIDConnectClient;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\openid_connect\Attribute\OpenIDConnectClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClientBase;
use Drupal\openid_connect_test_attribute\Plugin\Derivative\OpenIDConnectTestClientDeriver;

/**
 * Client plugin with derivatives.
 */
#[OpenIDConnectClient(
  id: 'test_derived',
  label: new TranslatableMarkup('Test derived client'),
  deriver: OpenIDConnectTestClientDeriver::class,
)]
class OpenIDConnectTestDerivedClient extends OpenIDConnectClientBase {

  /**
   * {@inheritdoc}
   */
  public function getEndpoints(): array {
    return [
      'authorization' => 'https://example.com/authorize',
      'token' => 'https://example.com/token',
      'userinfo' => 'https://example.com/userinfo',
    ];
  }

}
