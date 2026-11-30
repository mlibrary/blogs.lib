<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Exception;

/**
 * Thrown when an id_token fails validation.
 *
 * A single exception type is raised for every failure mode (malformed token,
 * forbidden algorithm, bad signature, expired, wrong issuer or audience,
 * missing or unusable signing keys). Callers MUST treat any instance as a hard
 * verification failure: the token is untrusted and the login must be denied.
 *
 * The exact reason is carried in the message (and in a chained previous
 * exception where relevant) for logging only; it is never meant to be surfaced
 * to the end user.
 *
 * @see https://www.drupal.org/node/3616046
 */
class IdTokenValidationException extends \RuntimeException {

}
