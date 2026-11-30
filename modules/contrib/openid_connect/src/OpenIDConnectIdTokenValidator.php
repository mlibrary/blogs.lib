<?php

declare(strict_types=1);

namespace Drupal\openid_connect;

use Drupal\openid_connect\Exception\IdTokenValidationException;
use Drupal\openid_connect\Exception\JwksException;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;

/**
 * Validates id_token signatures and standard claims with firebase/php-jwt.
 *
 * \Firebase\JWT\JWT::decode() parses the token and checks its structure, the
 * "alg" header against the selected key, the signature and exp / iat / nbf.
 * This class only adds what the library does not do: the client's "alg"
 * allow-list, a single JWKS refresh on key rotation, and the OIDC claim checks
 * (exp / iat presence, sub, iss, aud / azp, nonce).
 *
 * @see \Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface
 * @see https://www.drupal.org/node/3616046
 */
class OpenIDConnectIdTokenValidator implements OpenIDConnectIdTokenValidatorInterface {

  /**
   * Constructs an OpenIDConnectIdTokenValidator.
   *
   * @param \Drupal\openid_connect\OpenIDConnectJwksProviderInterface $jwksProvider
   *   The provider that supplies the identity provider's signing keys.
   */
  public function __construct(
    protected OpenIDConnectJwksProviderInterface $jwksProvider,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function isAvailable(): bool {
    return class_exists(JWT::class);
  }

  /**
   * {@inheritdoc}
   */
  public function validate(
    string $id_token,
    string $jwks_uri,
    string $issuer,
    string $audience,
    array $allowed_algorithms = ['RS256'],
    ?string $nonce = NULL,
    int $leeway = 30,
  ): array {
    // The header is read unverified, only to apply the allow-list and to find
    // the key. firebase/php-jwt parses and checks the whole token again.
    $header = $this->peekHeader($id_token);
    $alg = $header['alg'] ?? NULL;
    $kid = isset($header['kid']) && is_string($header['kid']) ? $header['kid'] : NULL;

    // 1. Algorithm allow-list, enforced before any key lookup, so a disallowed
    // algorithm never causes a JWKS fetch. firebase/php-jwt then requires the
    // key's algorithm to equal this one, which blocks RS256 / HS256 key
    // confusion.
    // HMAC is never accepted: a JWKS key without "alg" gets the token's
    // algorithm, and an EC public key would then become the HMAC secret.
    if (!is_string($alg) || !in_array($alg, $allowed_algorithms, TRUE) || (JWT::$supported_algs[$alg][0] ?? NULL) === 'hash_hmac') {
      throw new IdTokenValidationException(is_string($alg)
        ? sprintf('The id_token algorithm "%s" is not an allowed signing algorithm for this OpenID Connect client.', $alg)
        : 'The id_token header names no signing algorithm.');
    }

    // 2. Signature + temporal claims (exp / iat / nbf), delegated to firebase.
    $keys = $this->resolveKeys($jwks_uri, $kid, $alg);
    try {
      $claims = $this->decodeAndVerify($id_token, $this->selectSigningKeys($keys, $kid, $alg), $leeway);
    }
    catch (IdTokenValidationException $e) {
      // Without a "kid", a rotated key shows up as an invalid signature.
      // Refresh the keys once, like for an unknown "kid".
      if ($kid !== NULL || !($e->getPrevious() instanceof SignatureInvalidException)) {
        throw $e;
      }
      $keys = $this->getKeySet($jwks_uri, TRUE, $alg);
      $claims = $this->decodeAndVerify($id_token, $this->selectSigningKeys($keys, $kid, $alg), $leeway);
    }

    // 3. OIDC Core makes "exp" and "iat" REQUIRED. firebase only checks
    // "exp" when it is present, so a validly signed token that simply omits it
    // would never expire and could be replayed indefinitely; require both.
    if (!isset($claims['exp'])) {
      throw new IdTokenValidationException('The id_token has no "exp" claim.');
    }
    if (!isset($claims['iat'])) {
      throw new IdTokenValidationException('The id_token has no "iat" claim.');
    }

    // 4. "sub" is REQUIRED too: a case-sensitive string of at most 255 ASCII
    // characters (OIDC Core section 2). It is kept verbatim, never normalized.
    $this->validateSubject($claims);

    // 5. Issuer: strict, constant-time comparison.
    if (!isset($claims['iss']) || !is_string($claims['iss'])) {
      throw new IdTokenValidationException('The id_token has no "iss" claim, or it is not a string.');
    }
    if (!hash_equals($issuer, $claims['iss'])) {
      throw new IdTokenValidationException(sprintf('The id_token "iss" "%s" does not match the expected issuer "%s".', $claims['iss'], $issuer));
    }

    // 6. Audience and authorized party.
    $this->validateAudience($claims, $audience);

    // 7. Nonce, when the authorization request carried one.
    if ($nonce !== NULL) {
      if (!isset($claims['nonce'])) {
        throw new IdTokenValidationException('The id_token has no "nonce" claim. The provider did not return the nonce of the authorization request.');
      }
      if (!is_string($claims['nonce']) || !hash_equals($nonce, $claims['nonce'])) {
        throw new IdTokenValidationException('The id_token "nonce" does not match the expected value.');
      }
    }

    return $claims;
  }

  /**
   * Reads the JOSE header without verifying anything.
   *
   * @param string $id_token
   *   The raw id_token.
   *
   * @return array
   *   The header as an associative array, or an empty array when it cannot be
   *   read. firebase/php-jwt reports malformed tokens itself.
   */
  protected function peekHeader(string $id_token): array {
    try {
      $header = JWT::jsonDecode(JWT::urlsafeB64Decode(explode('.', $id_token, 2)[0]));
    }
    catch (\DomainException | \InvalidArgumentException) {
      return [];
    }
    return $header instanceof \stdClass ? (array) $header : [];
  }

  /**
   * Returns the signing keys, following key rotation on an unknown "kid".
   *
   * @param string $jwks_uri
   *   The provider's JWKS URL.
   * @param string|null $kid
   *   The key id declared by the token, if any.
   * @param string $alg
   *   The allowed algorithm declared by the token. Keys without an "alg" get
   *   this algorithm. firebase/php-jwt still rejects a key whose material
   *   does not fit it.
   *
   * @return \Firebase\JWT\Key[]
   *   Signing keys keyed by "kid".
   *
   * @throws \Drupal\openid_connect\Exception\IdTokenValidationException
   *   When no usable key set can be obtained.
   */
  protected function resolveKeys(string $jwks_uri, ?string $kid, string $alg): array {
    $keys = $this->getKeySet($jwks_uri, FALSE, $alg);
    // An unknown "kid", or no key for the algorithm of a token without "kid",
    // usually means the provider rotated its keys; force a single
    // (rate-limited) refresh before giving up.
    $missing = $kid !== NULL
      ? !isset($keys[$kid])
      : !array_filter($keys, static fn (Key $key): bool => $key->getAlgorithm() === $alg);
    if ($missing) {
      $keys = $this->getKeySet($jwks_uri, TRUE, $alg);
    }

    // Still no key for this "kid" after a refresh: report it explicitly rather
    // than letting firebase raise a generic "kid invalid" further down.
    if ($kid !== NULL && !isset($keys[$kid])) {
      throw new IdTokenValidationException(sprintf('No signing key matches the id_token "kid" even after refreshing the JWKS from %s.', $jwks_uri));
    }

    return $keys;
  }

  /**
   * Returns the provider's signing keys.
   *
   * @param string $jwks_uri
   *   The provider's JWKS URL.
   * @param bool $force_refresh
   *   Whether to bypass the cached key set. The provider rate-limits this.
   * @param string $alg
   *   The algorithm of the keys that do not declare an "alg".
   *
   * @return \Firebase\JWT\Key[]
   *   Signing keys keyed by "kid".
   *
   * @throws \Drupal\openid_connect\Exception\IdTokenValidationException
   *   When no usable key set can be obtained.
   */
  protected function getKeySet(string $jwks_uri, bool $force_refresh, string $alg): array {
    try {
      return $this->jwksProvider->getKeySet($jwks_uri, $force_refresh, $alg);
    }
    catch (JwksException $e) {
      throw new IdTokenValidationException(sprintf('Unable to obtain the signing keys to verify the id_token: %s', $e->getMessage()), 0, $e);
    }
  }

  /**
   * Picks the signing key(s) to hand to firebase/php-jwt.
   *
   * With a "kid" the whole set is passed and firebase selects by id. Without a
   * "kid", the only key for the token's algorithm is passed. Otherwise the
   * whole set is passed and firebase rejects the token for its missing "kid".
   *
   * @param \Firebase\JWT\Key[] $keys
   *   The signing keys, keyed by "kid".
   * @param string|null $kid
   *   The key id declared by the token, if any.
   * @param string $alg
   *   The algorithm declared by the token.
   *
   * @return \Firebase\JWT\Key|\Firebase\JWT\Key[]
   *   A single key or the whole keyed set.
   */
  protected function selectSigningKeys(array $keys, ?string $kid, string $alg): Key|array {
    if ($kid === NULL) {
      $candidates = array_filter($keys, static fn (Key $key): bool => $key->getAlgorithm() === $alg);
      if (count($candidates) === 1) {
        return reset($candidates);
      }
    }
    return $keys;
  }

  /**
   * Verifies the token via firebase/php-jwt.
   *
   * @param string $id_token
   *   The raw id_token.
   * @param \Firebase\JWT\Key|\Firebase\JWT\Key[] $keys
   *   The candidate signing key, or keys keyed by "kid".
   * @param int $leeway
   *   Clock-skew tolerance in seconds for exp / iat / nbf.
   *
   * @return array
   *   The verified claims as an associative array.
   *
   * @throws \Drupal\openid_connect\Exception\IdTokenValidationException
   *   When firebase/php-jwt rejects the token.
   */
  protected function decodeAndVerify(string $id_token, Key|array $keys, int $leeway): array {
    // JWT::$leeway is a global; set it around the call and always restore it so
    // one validation cannot leak its tolerance onto another.
    $previous_leeway = JWT::$leeway;
    JWT::$leeway = $leeway;
    try {
      $claims = JWT::decode($id_token, $keys);
    }
    catch (\UnexpectedValueException | \DomainException | \InvalidArgumentException | \TypeError $e) {
      throw $this->mapFailure($e);
    }
    finally {
      JWT::$leeway = $previous_leeway;
    }

    // The conversion below turns a JSON object such as {"0": "x"} into a
    // list, so reject an object "aud" here.
    if (isset($claims->aud) && is_object($claims->aud)) {
      throw new IdTokenValidationException('The id_token "aud" is not a string or an array of strings.');
    }

    // Deep-convert the stdClass claim tree to an array to match the shape the
    // rest of the module expects from parseToken().
    return (array) json_decode((string) json_encode($claims), TRUE);
  }

  /**
   * Maps a firebase/php-jwt failure to a validation exception.
   *
   * The common failures get this module's own messages, so they do not change
   * with the firebase/php-jwt version. Other failures keep the library's
   * message. The firebase exception is kept as the previous exception.
   *
   * @param \Throwable $e
   *   The exception thrown by JWT::decode().
   *
   * @return \Drupal\openid_connect\Exception\IdTokenValidationException
   *   The exception to throw.
   */
  protected function mapFailure(\Throwable $e): IdTokenValidationException {
    $reason = match (TRUE) {
      $e instanceof ExpiredException => 'the id_token has expired.',
      $e instanceof BeforeValidException => 'the id_token is not valid yet.',
      $e instanceof SignatureInvalidException => 'the id_token signature is invalid.',
      default => $e->getMessage(),
    };
    return new IdTokenValidationException(sprintf('The id_token failed verification: %s', $reason), 0, $e);
  }

  /**
   * Validates the "sub" claim.
   *
   * Each rule fails with its own message, so an interoperability report
   * points straight at the offending one.
   *
   * @param array $claims
   *   The verified claims.
   *
   * @throws \Drupal\openid_connect\Exception\IdTokenValidationException
   *   When "sub" is missing, not a non-empty string, longer than 255
   *   characters or not ASCII.
   */
  protected function validateSubject(array $claims): void {
    if (!isset($claims['sub']) || !is_string($claims['sub']) || $claims['sub'] === '') {
      throw new IdTokenValidationException('The id_token has no "sub" claim, or it is not a non-empty string.');
    }
    // Check ASCII first: strlen() then counts characters, not bytes.
    if (preg_match('/[^\x00-\x7F]/', $claims['sub'])) {
      throw new IdTokenValidationException('The id_token "sub" claim contains non-ASCII characters.');
    }
    if (strlen($claims['sub']) > 255) {
      throw new IdTokenValidationException('The id_token "sub" claim exceeds 255 characters.');
    }
  }

  /**
   * Validates the "aud" and "azp" claims.
   *
   * @param array $claims
   *   The verified claims.
   * @param string $audience
   *   The audience the token must be addressed to (this client's client_id).
   *
   * @throws \Drupal\openid_connect\Exception\IdTokenValidationException
   *   When the audience does not include this client, when there are several
   *   audiences and "azp" is missing, or when "azp" points elsewhere.
   */
  protected function validateAudience(array $claims, string $audience): void {
    $aud = $claims['aud'] ?? NULL;
    $audiences = is_string($aud) ? [$aud] : $aud;
    // OIDC Core 2: a string or an array of strings.
    if (!is_array($audiences) || !array_is_list($audiences) || array_filter($audiences, static fn ($value): bool => !is_string($value))) {
      throw new IdTokenValidationException('The id_token "aud" is not a string or an array of strings.');
    }

    if (!in_array($audience, $audiences, TRUE)) {
      throw new IdTokenValidationException('The id_token "aud" does not include this client.');
    }

    // OIDC Core 3.1.3.7, steps 4 and 5: with several audiences, the authorized
    // party ("azp") must be present. When present, it must be this client.
    if (count($audiences) > 1 && !isset($claims['azp'])) {
      throw new IdTokenValidationException('The id_token has multiple audiences but no "azp" claim.');
    }
    if (isset($claims['azp']) && (!is_string($claims['azp']) || !hash_equals($audience, $claims['azp']))) {
      throw new IdTokenValidationException('The id_token "azp" does not match this client.');
    }
  }

}
