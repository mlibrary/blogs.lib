<?php

declare(strict_types=1);

namespace Drupal\openid_connect;

/**
 * Validates the signature and standard claims of an OpenID Connect id_token.
 *
 * This closes the gap described in drupal.org issue #2458443:
 * OpenIDConnect::parseToken() decodes the payload without ever verifying the
 * signature, the "alg" header or the iss / aud / exp claims, so a forged token
 * can map a Drupal account from an attacker-chosen "sub". An implementation of
 * this interface MUST be called before the id_token claims are trusted.
 *
 * @internal
 *   This interface may change without notice, for example to accept the
 *   client secret as the key for HS* algorithms.
 *
 * @see \Drupal\openid_connect\OpenIDConnectJwksProviderInterface
 * @see https://www.drupal.org/node/3616046
 */
interface OpenIDConnectIdTokenValidatorInterface {

  /**
   * Whether the validator can run, i.e. its JWT library is installed.
   *
   * Sites installed from a tarball may lack the library; callers must then
   * fail closed or skip verification rather than call validate().
   *
   * @return bool
   *   TRUE when validate() can be called.
   */
  public function isAvailable(): bool;

  /**
   * Validates an id_token and returns its verified claims.
   *
   * Validation happens in this order, each step being a hard failure:
   *   1. the "alg" allow-list, checked before the JWKS is fetched;
   *   2. structure and signature, by firebase/php-jwt, against the provider's
   *      JWKS key whose algorithm equals the token's "alg" ("none" is never
   *      supported, and the key match prevents the RS256 / HS256
   *      key-confusion attack). A single key refresh is attempted when the
   *      token's "kid" is unknown, to follow key rotation; a token without a
   *      "kid" is accepted only when exactly one key uses its algorithm;
   *   3. the temporal claims exp / iat / nbf, with a configurable leeway,
   *      and the presence of the REQUIRED "exp", "iat" and "sub" claims ("sub"
   *      being a string of at most 255 ASCII characters);
   *   4. a strict "iss" match;
   *   5. "aud", and "azp" when present ("azp" is required when the token
   *      carries several audiences);
   *   6. "nonce", when the flow supplied one.
   *
   * @param string $id_token
   *   The raw compact-serialized id_token (header.payload.signature).
   * @param string $jwks_uri
   *   The absolute URL of the provider's JSON Web Key Set.
   * @param string $issuer
   *   The exact issuer ("iss") the token must declare.
   * @param string $audience
   *   The audience ("aud") the token must be addressed to, i.e. this client's
   *   client_id.
   * @param string[] $allowed_algorithms
   *   The signing algorithms accepted for this provider. RS256 by default.
   *   "none" is always rejected regardless of this list.
   * @param string|null $nonce
   *   The nonce expected in the token, or NULL to skip the nonce check (for
   *   flows that did not send one).
   * @param int $leeway
   *   Clock-skew tolerance in seconds applied to exp / iat / nbf.
   *
   * @return array
   *   The verified claims, as an associative array.
   *
   * @throws \Drupal\openid_connect\Exception\IdTokenValidationException
   *   On any validation failure. Callers MUST deny the login when this is
   *   thrown.
   */
  public function validate(
    string $id_token,
    string $jwks_uri,
    string $issuer,
    string $audience,
    array $allowed_algorithms = ['RS256'],
    ?string $nonce = NULL,
    int $leeway = 30,
  ): array;

}
