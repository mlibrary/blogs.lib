<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit;

use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectIdTokenClientInterface;

/**
 * Fixture interface to mock a client exposing the id_token capability.
 *
 * PHPUnit mocks are built from a single type; this interface combines the
 * client plugin interface with the opt-in id_token capability the same way
 * OpenIDConnectClientBase implements both.
 *
 * @see \Drupal\openid_connect\Plugin\OpenIDConnectClientBase
 */
interface IdTokenCapableClientInterface extends OpenIDConnectClientInterface, OpenIDConnectIdTokenClientInterface {
}
