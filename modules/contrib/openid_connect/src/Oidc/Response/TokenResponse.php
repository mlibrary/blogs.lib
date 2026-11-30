<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Oidc\Response;

use Drupal\openid_connect\OpenIDConnectClientEntityInterface;

/**
 * Response from a token request.
 *
 * @internal
 *   This class is not part of the public API and may change at any time.
 *
 * @see \Drupal\openid_connect\Plugin\OpenIDConnectClientInterface::retrieveTokens()
 *
 * @phpstan-type OidcTokens array{
 *   id_token?: string,
 *   access_token?: string,
 *   refresh_token?: string|false,
 *   expire?: int,
 * }
 */
final class TokenResponse {

  /**
   * Construct a token response.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   OIDC client connected to the response.
   * @param OidcTokens $tokens
   *   The tokens as returned by OpenIDConnectClientInterface::retrieveTokens().
   *   Plain OAuth 2.0 providers, such as GitHub, return no id_token.
   */
  public function __construct(
    public readonly OpenIDConnectClientEntityInterface $client,
    public readonly array $tokens,
  ) {}

  /**
   * Get the ID of the client used to make the request.
   *
   * @return string
   *   Client ID.
   */
  public function getProviderId(): string {
    return $this->client->id();
  }

  /**
   * Get the id_token as returned by the provider.
   *
   * @return string|null
   *   The encoded id_token, or NULL when the response has none or it is not
   *   a string.
   */
  public function getRawIdToken(): ?string {
    $id_token = $this->tokens['id_token'] ?? NULL;
    return is_string($id_token) ? $id_token : NULL;
  }

}
