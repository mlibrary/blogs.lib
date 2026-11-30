<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Exception;

/**
 * Thrown when a usable JWKS key set cannot be obtained.
 *
 * Callers should treat this as a hard verification failure: without the signing
 * keys an id_token cannot be validated and must not be trusted.
 *
 * @see https://www.drupal.org/node/3616046
 */
class JwksException extends \RuntimeException {

}
