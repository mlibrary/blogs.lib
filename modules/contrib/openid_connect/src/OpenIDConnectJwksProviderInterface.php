<?php

declare(strict_types=1);

namespace Drupal\openid_connect;

/**
 * Provides the signing keys (JWKS) of an OpenID Connect provider.
 *
 * The provider fetches the JSON Web Key Set from the identity provider's
 * jwks_uri, caches the raw key material, and exposes it as a set of
 * \Firebase\JWT\Key objects ready to be passed to \Firebase\JWT\JWT::decode().
 *
 * @see \Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface
 * @see https://www.drupal.org/node/3616046
 */
interface OpenIDConnectJwksProviderInterface {

  /**
   * Returns the signing keys published at a jwks_uri.
   *
   * @param string $jwks_uri
   *   The absolute URL of the provider's JSON Web Key Set.
   * @param bool $force_refresh
   *   When TRUE, bypass the cache and re-fetch the key set. Used to recover
   *   from key rotation when an id_token references an unknown "kid".
   *   Implementations MUST rate-limit forced refreshes to avoid a denial of
   *   service triggered by tokens carrying forged "kid" values.
   * @param string $default_algorithm
   *   The algorithm of the keys that do not declare an "alg". The "alg" member
   *   is optional (RFC 7517 section 4.4), so callers pass the algorithm of the
   *   token being verified.
   *
   * @return \Firebase\JWT\Key[]
   *   Signing keys keyed by their "kid", ready for JWT::decode().
   *
   * @throws \Drupal\openid_connect\Exception\JwksException
   *   When no usable key set can be obtained (a URI that does not use https,
   *   network failure with no cached fallback, or malformed key material).
   */
  public function getKeySet(string $jwks_uri, bool $force_refresh = FALSE, string $default_algorithm = 'RS256'): array;

}
