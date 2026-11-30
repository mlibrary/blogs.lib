<?php

declare(strict_types=1);

namespace Drupal\openid_connect_test_attribute\Plugin\OpenIDConnectClient;

use Drupal\openid_connect\Attribute\OpenIDConnectClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClientBase;

/**
 * Client plugin defined without a label.
 */
#[OpenIDConnectClient(
  id: 'test_no_label',
)]
class OpenIDConnectTestNoLabelClient extends OpenIDConnectClientBase {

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
