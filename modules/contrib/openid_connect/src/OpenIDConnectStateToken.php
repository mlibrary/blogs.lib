<?php

declare(strict_types=1);

namespace Drupal\openid_connect;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Creates and validates state tokens.
 */
class OpenIDConnectStateToken implements OpenIDConnectStateTokenInterface, ContainerInjectionInterface {

  /**
   * Construct an instance of the OpenID Connect state token service.
   */
  public function __construct(protected OpenIDConnectSessionInterface $session) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): OpenIDConnectStateToken {
    return new static(
      $container->get('openid_connect.session')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function generateToken(): string {
    $state = Crypt::randomBytesBase64();
    $this->session->saveStateToken($state);
    // Discards (retrieves and clears) the nonce of an abandoned flow, so it is
    // never checked against the id_token of this flow.
    $this->session->retrieveNonce();
    return $state;
  }

  /**
   * {@inheritdoc}
   */
  public function generateNonce(): string {
    $nonce = Crypt::randomBytesBase64();
    $this->session->saveNonce($nonce);
    return $nonce;
  }

  /**
   * {@inheritdoc}
   */
  public function confirm(string $state_token): bool {
    $state = $this->session->retrieveStateToken(FALSE);
    return !empty($state) && ($state_token == $state);
  }

}
