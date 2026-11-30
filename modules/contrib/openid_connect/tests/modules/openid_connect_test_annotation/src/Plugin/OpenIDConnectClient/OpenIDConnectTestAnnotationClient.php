<?php

declare(strict_types=1);

namespace Drupal\openid_connect_test_annotation\Plugin\OpenIDConnectClient;

use Drupal\openid_connect\Plugin\OpenIDConnectClientBase;

/**
 * Client plugin defined with the legacy annotation.
 *
 * Contributed modules still use the annotation. Keep this plugin on the
 * annotation until the annotation class is removed.
 *
 * @OpenIDConnectClient(
 *   id = "test_annotation",
 *   label = @Translation("Test annotation client")
 * )
 */
class OpenIDConnectTestAnnotationClient extends OpenIDConnectClientBase {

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
