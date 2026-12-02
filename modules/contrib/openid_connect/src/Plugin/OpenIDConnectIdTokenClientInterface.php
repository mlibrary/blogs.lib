<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Plugin;

use Drupal\openid_connect\IdTokenVerificationPolicy;

/**
 * Capability interface for clients whose id_token can be verified.
 *
 * A client that returns a signed OpenID Connect id_token exposes, through this
 * interface, everything OpenIDConnect needs to verify it before trusting its
 * claims: a per-client policy, the expected issuer, the JWKS endpoint and the
 * accepted signing algorithms.
 *
 * OpenIDConnectClientBase implements this, so every plugin extending the base
 * gains the capability. Plain OAuth 2.0 clients that never return a signed
 * id_token (Facebook, GitHub, LinkedIn) override supportsIdTokenValidation() to
 * return FALSE, and third-party plugins that implement OpenIDConnectClient
 * Interface without extending the base are simply skipped by the caller.
 *
 * @see \Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface
 * @see https://www.drupal.org/node/3616046
 */
interface OpenIDConnectIdTokenClientInterface {

  /**
   * Whether this client returns a verifiable, signed id_token.
   *
   * @return bool
   *   TRUE for real OpenID Connect clients; FALSE for OAuth 2.0-only clients
   *   that never return a signed id_token.
   */
  public function supportsIdTokenValidation(): bool;

  /**
   * Returns the id_token verification policy for this client.
   *
   * @return \Drupal\openid_connect\IdTokenVerificationPolicy
   *   The policy. Unknown values are normalized to the "warn" policy.
   */
  public function getIdTokenVerificationPolicy(): IdTokenVerificationPolicy;

  /**
   * Returns the exact issuer the id_token must declare.
   *
   * @return string|null
   *   The expected "iss" value: the configured issuer, else the provider's
   *   known issuer. NULL when neither is available.
   */
  public function getIssuer(): ?string;

  /**
   * Returns the JWKS endpoint publishing this provider's signing keys.
   *
   * @return string|null
   *   The absolute jwks_uri: the configured one, else the provider's known
   *   one. NULL when neither is available.
   */
  public function getJwksUri(): ?string;

  /**
   * Returns the signing algorithms accepted for this provider.
   *
   * @return string[]
   *   A non-empty list of JWS "alg" values (defaults to ['RS256']). "none" and
   *   HMAC algorithms are never part of it.
   */
  public function getAllowedSigningAlgorithms(): array;

}
