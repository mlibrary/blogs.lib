<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit;

use Drupal\openid_connect\Exception\IdTokenValidationException;
use Drupal\openid_connect\Exception\JwksException;
use Drupal\openid_connect\OpenIDConnectIdTokenValidator;
use Drupal\openid_connect\OpenIDConnectJwksProviderInterface;
use Drupal\Tests\UnitTestCase;
use Firebase\JWT\JWT;
use Firebase\JWT\JWK;

/**
 * Tests id_token signature and standard-claim validation.
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnectIdTokenValidator
 * @group openid_connect
 */
class OpenIDConnectIdTokenValidatorTest extends UnitTestCase {

  protected const JWKS_URI = 'https://idp.example.com/jwks.json';
  protected const ISSUER = 'https://idp.example.com';
  protected const AUDIENCE = 'client-abc';
  protected const KID = 'kid-primary';
  protected const KID_SECOND = 'kid-secondary';

  /**
   * PEM private key matching the primary JWKS key.
   */
  protected string $privateKey;

  /**
   * PEM private key NOT present in the JWKS (for signature-failure tests).
   */
  protected string $foreignKey;

  /**
   * The provider's key set: a single key, keyed by KID.
   *
   * @var \Firebase\JWT\Key[]
   */
  protected array $keys;

  /**
   * A two-key set, for the "no kid + multiple keys" ambiguity test.
   *
   * @var \Firebase\JWT\Key[]
   */
  protected array $twoKeys;

  /**
   * A key set that never contains the primary KID (for kid-lookup tests).
   *
   * @var \Firebase\JWT\Key[]
   */
  protected array $otherKeys;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    [$this->privateKey, $primaryJwk] = $this->generateKeyPair(self::KID);
    [, $secondJwk] = $this->generateKeyPair(self::KID_SECOND);
    [$this->foreignKey] = $this->generateKeyPair('kid-foreign');

    $this->keys = JWK::parseKeySet(['keys' => [$primaryJwk]]);
    $this->twoKeys = JWK::parseKeySet(['keys' => [$primaryJwk, $secondJwk]]);
    $this->otherKeys = JWK::parseKeySet(['keys' => [$secondJwk]]);
  }

  /**
   * A correctly signed token with valid claims returns those claims.
   *
   * @covers ::validate
   */
  public function testValidToken(): void {
    $token = $this->sign($this->baseClaims() + ['sub' => 'user-1']);
    $claims = $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
    $this->assertSame('user-1', $claims['sub']);
    $this->assertSame(self::ISSUER, $claims['iss']);
  }

  /**
   * The "sub" claim must be a non-empty ASCII string of at most 255 chars.
   *
   * @param mixed $sub
   *   The "sub" claim, or NULL to omit it.
   * @param string|null $expected_error
   *   A substring of the expected validation error, or NULL when valid.
   *
   * @covers ::validate
   * @covers ::validateSubject
   * @dataProvider providerSubject
   */
  public function testSubject(mixed $sub, ?string $expected_error): void {
    $claims = $this->baseClaims();
    unset($claims['sub']);
    if ($sub !== NULL) {
      $claims['sub'] = $sub;
    }
    $validator = $this->validator($this->keys);

    if ($expected_error !== NULL) {
      $this->expectException(IdTokenValidationException::class);
      $this->expectExceptionMessage($expected_error);
    }
    $validated = $validator->validate($this->sign($claims), self::JWKS_URI, self::ISSUER, self::AUDIENCE);

    // A valid "sub" is returned verbatim: it is case-sensitive.
    $this->assertSame($sub, $validated['sub']);
  }

  /**
   * Data provider for testSubject().
   *
   * @return array
   *   Test cases: sub, expected error substring.
   */
  public static function providerSubject(): array {
    return [
      'missing' => [NULL, 'no "sub" claim'],
      'empty' => ['', 'no "sub" claim'],
      'not a string' => [12345, 'no "sub" claim'],
      'too long' => [str_repeat('a', 256), 'exceeds 255 characters'],
      'non-ASCII' => ['user-ü', 'non-ASCII'],
      'long non-ASCII' => [str_repeat('ü', 150), 'non-ASCII'],
      'maximum length' => [str_repeat('a', 255), NULL],
      'case is preserved' => ['MixedCase-Sub', NULL],
    ];
  }

  /**
   * The validator reports itself available when firebase/php-jwt is loaded.
   *
   * @covers ::isAvailable
   */
  public function testIsAvailable(): void {
    $this->assertTrue($this->validator($this->keys)->isAvailable());
  }

  /**
   * A token whose header names no algorithm is rejected without a fetch.
   *
   * @param string $header
   *   The raw first segment of the token.
   *
   * @covers ::validate
   * @covers ::peekHeader
   * @dataProvider providerHeaderWithoutAlgorithm
   */
  public function testHeaderWithoutAlgorithmRejectedWithoutFetch(string $header): void {
    $payload = $this->base64url((string) json_encode($this->baseClaims()));
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('names no signing algorithm');
    $this->noFetchValidator()->validate($header . '.' . $payload . '.sig', self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * Data provider for testHeaderWithoutAlgorithmRejectedWithoutFetch().
   *
   * @return array
   *   Test cases: raw header segment.
   */
  public static function providerHeaderWithoutAlgorithm(): array {
    $encode = static fn (string $json): string => rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    return [
      'empty' => [''],
      'not JSON' => [$encode('not json')],
      'JSON array' => [$encode('["RS256"]')],
      'JSON string' => [$encode('"RS256"')],
      'array alg' => [$encode('{"alg":["RS256"],"kid":"kid-primary"}')],
      'missing alg' => [$encode('{"kid":"kid-primary"}')],
    ];
  }

  /**
   * A token that is not a JWS is rejected without a fetch.
   *
   * @covers ::validate
   */
  public function testMalformedTokenRejected(): void {
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('names no signing algorithm');
    $this->noFetchValidator()->validate('not-a-jws', self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A four-segment token is rejected by firebase.
   *
   * @covers ::validate
   * @covers ::mapFailure
   */
  public function testFourSegmentTokenRejected(): void {
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('The id_token failed verification');
    $this->validator($this->keys)->validate($this->sign($this->baseClaims()) . '.extra', self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A disallowed algorithm with an unknown "kid" never reaches the provider.
   *
   * @covers ::validate
   */
  public function testDisallowedAlgWithUnknownKidMakesNoProviderCall(): void {
    $token = JWT::encode($this->baseClaims(), 'an-hmac-secret-of-sufficient-length', 'HS256', 'kid-unknown');
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('is not an allowed signing algorithm');
    $this->noFetchValidator()->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A "kid" whose key uses another algorithm than the token is rejected.
   *
   * @param string[] $allowed_algorithms
   *   The client's allow-list.
   *
   * @covers ::validate
   * @covers ::mapFailure
   * @testWith [["ES256"]]
   *           [["RS256", "ES256"]]
   */
  public function testKidWithOtherKeyAlgorithmRejected(array $allowed_algorithms): void {
    // The header says ES256 (allowed) but the key behind the kid is RS256, so
    // firebase rejects the token whether or not RS256 is allowed.
    [$ecPrivate] = $this->generateEcKeyPair(self::KID);
    $token = JWT::encode($this->baseClaims(), $ecPrivate, 'ES256', self::KID);
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('The id_token failed verification');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, $allowed_algorithms);
  }

  /**
   * A token without "kid" and no key for its algorithm is rejected.
   *
   * @covers ::validate
   * @covers ::selectSigningKeys
   */
  public function testNoKeyForTokenAlgorithmRejected(): void {
    [$ecPrivate] = $this->generateEcKeyPair('kid-ec');
    $token = JWT::encode($this->baseClaims(), $ecPrivate, 'ES256');
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('The id_token failed verification');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['ES256']);
  }

  /**
   * An ES256 token validates against an EC key from the JWKS.
   *
   * @covers ::validate
   */
  public function testEs256TokenValidates(): void {
    [$ecPrivate, $ecJwk] = $this->generateEcKeyPair('kid-ec');
    $keys = JWK::parseKeySet(['keys' => [$ecJwk]]);
    $token = JWT::encode($this->baseClaims(), $ecPrivate, 'ES256', 'kid-ec');
    $claims = $this->validator($keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['ES256']);
    $this->assertSame(self::ISSUER, $claims['iss']);
  }

  /**
   * Without "kid", the only key for the token's algorithm is used.
   *
   * @covers ::validate
   * @covers ::selectSigningKeys
   */
  public function testNoKidWithSingleAllowedKeyValidates(): void {
    // The provider publishes an RS256 and an ES256 key; only ES256 is allowed.
    [$ecPrivate, $ecJwk] = $this->generateEcKeyPair('kid-ec');
    [, $rsaJwk] = $this->generateKeyPair(self::KID_SECOND);
    $keys = JWK::parseKeySet(['keys' => [$rsaJwk, $ecJwk]]);
    $token = JWT::encode($this->baseClaims(), $ecPrivate, 'ES256');
    $claims = $this->validator($keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['ES256']);
    $this->assertSame(self::ISSUER, $claims['iss']);
  }

  /**
   * A claims segment that is not JSON is rejected with a mapped message.
   *
   * @covers ::validate
   * @covers ::mapFailure
   */
  public function testInvalidClaimsSegmentRejected(): void {
    [$header, , $signature] = explode('.', $this->sign($this->baseClaims()));
    $token = $header . '.' . $this->base64url('not json') . '.' . $signature;
    try {
      $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
      $this->fail('Expected an IdTokenValidationException.');
    }
    catch (IdTokenValidationException $e) {
      $this->assertStringContainsString('The id_token failed verification', $e->getMessage());
      $this->assertNotNull($e->getPrevious());
    }
  }

  /**
   * An "alg: none" token is rejected by the allow-list without a fetch.
   *
   * @covers ::validate
   */
  public function testAlgNoneRejected(): void {
    $token = $this->craftNoneToken($this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('algorithm "none" is not an allowed signing algorithm');
    $this->noFetchValidator()->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * An "alg: none" token is rejected by firebase even when allowed.
   *
   * @covers ::validate
   * @covers ::mapFailure
   */
  public function testAlgNoneRejectedByFirebase(): void {
    $token = $this->craftNoneToken($this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('The id_token failed verification');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['none']);
  }

  /**
   * An algorithm outside the allow-list is rejected.
   *
   * @covers ::validate
   */
  public function testAlgNotAllowedRejected(): void {
    // The token is RS256 but the provider is configured to allow ES256 only.
    $token = $this->sign($this->baseClaims(), 'RS256');
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('is not an allowed signing algorithm');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['ES256']);
  }

  /**
   * The RS256/HS256 key-confusion token is rejected by the allow-list.
   *
   * @covers ::validate
   */
  public function testHs256ConfusionRejected(): void {
    // Attacker signs with HS256, using the public key material as the HMAC
    // secret. The default allow-list (RS256) rejects it before any crypto.
    $publicKey = $this->publicPem($this->privateKey);
    $token = JWT::encode($this->baseClaims(), $publicKey, 'HS256', self::KID);
    // The allow-list must reject HS256 up front; asserting the message proves
    // it is the allow-list, not firebase's later key/alg mismatch, doing so.
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('is not an allowed signing algorithm');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A token signed by a key absent from the JWKS fails signature verification.
   *
   * @covers ::validate
   */
  public function testBadSignatureRejected(): void {
    $token = JWT::encode($this->baseClaims(), $this->foreignKey, 'RS256', self::KID);
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('The id_token failed verification: the id_token signature is invalid.');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * An expired token is rejected.
   *
   * @covers ::validate
   */
  public function testExpiredRejected(): void {
    $token = $this->sign(['exp' => time() - 100, 'iat' => time() - 200] + $this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('the id_token has expired.');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * The leeway widens the temporal window: expired-by-10s passes at leeway 30.
   *
   * @covers ::validate
   */
  public function testLeewayToleratesSmallSkew(): void {
    $token = $this->sign(['exp' => time() - 10, 'iat' => time() - 20] + $this->baseClaims());

    // Accepted with the default-ish 30s tolerance.
    $claims = $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS256'], NULL, 30);
    $this->assertSame(self::AUDIENCE, $claims['aud']);

    // Rejected with no tolerance.
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS256'], NULL, 0);
  }

  /**
   * A not-yet-valid ("nbf" in the future) token is rejected.
   *
   * @covers ::validate
   */
  public function testNotYetValidRejected(): void {
    $token = $this->sign(['nbf' => time() + 3600] + $this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('the id_token is not valid yet.');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A validly signed token without "exp" is rejected (OIDC requires it).
   *
   * @covers ::validate
   */
  public function testMissingExpRejected(): void {
    $claims = $this->baseClaims();
    unset($claims['exp']);
    $token = $this->sign($claims);
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A validly signed token without "iat" is rejected (OIDC requires it).
   *
   * @covers ::validate
   */
  public function testMissingIatRejected(): void {
    $claims = $this->baseClaims();
    unset($claims['iat']);
    $token = $this->sign($claims);
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A wrong issuer is rejected.
   *
   * @covers ::validate
   */
  public function testWrongIssuerRejected(): void {
    $token = $this->sign(['iss' => 'https://evil.example'] + $this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('The id_token "iss" "https://evil.example" does not match the expected issuer "https://idp.example.com".');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A token whose audience does not include this client is rejected.
   *
   * @covers ::validate
   */
  public function testWrongAudienceRejected(): void {
    $token = $this->sign(['aud' => 'someone-else'] + $this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * Multiple audiences without "azp" are rejected.
   *
   * @covers ::validate
   */
  public function testMultipleAudiencesWithoutAzpRejected(): void {
    $token = $this->sign(['aud' => [self::AUDIENCE, 'other']] + $this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * Multiple audiences with a matching "azp" are accepted.
   *
   * @covers ::validate
   */
  public function testMultipleAudiencesWithMatchingAzp(): void {
    $token = $this->sign(['aud' => [self::AUDIENCE, 'other'], 'azp' => self::AUDIENCE] + $this->baseClaims());
    $claims = $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
    $this->assertSame(self::AUDIENCE, $claims['azp']);
  }

  /**
   * Multiple audiences with a non-matching "azp" are rejected.
   *
   * @covers ::validate
   */
  public function testMultipleAudiencesWithWrongAzpRejected(): void {
    $token = $this->sign(['aud' => [self::AUDIENCE, 'other'], 'azp' => 'other'] + $this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A present "azp" must match the client, also with a single audience.
   *
   * @covers ::validate
   * @covers ::validateAudience
   */
  public function testSingleAudienceAzp(): void {
    $token = $this->sign(['azp' => self::AUDIENCE] + $this->baseClaims());
    $claims = $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
    $this->assertSame(self::AUDIENCE, $claims['azp']);

    $token = $this->sign(['azp' => 'another-client'] + $this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('The id_token "azp" does not match this client.');
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * The token's algorithm is the default for keys without an "alg".
   *
   * @covers ::validate
   * @covers ::resolveKeys
   */
  public function testTokenAlgorithmIsTheDefaultKeyAlgorithm(): void {
    [$private, $jwk] = $this->generateKeyPair(self::KID);
    unset($jwk['alg']);
    $token = JWT::encode($this->baseClaims(), $private, 'RS384', self::KID);
    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    $provider->expects($this->once())
      ->method('getKeySet')
      ->with(self::JWKS_URI, FALSE, 'RS384')
      ->willReturn(JWK::parseKeySet(['keys' => [$jwk]], 'RS384'));

    $claims = (new OpenIDConnectIdTokenValidator($provider))
      ->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS384']);
    $this->assertSame(self::ISSUER, $claims['iss']);
  }

  /**
   * A matching nonce passes; a wrong or missing one is rejected.
   *
   * @covers ::validate
   */
  public function testNonce(): void {
    $token = $this->sign(['nonce' => 'n-123'] + $this->baseClaims());

    $claims = $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS256'], 'n-123');
    $this->assertSame('n-123', $claims['nonce']);

    try {
      $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS256'], 'wrong');
      $this->fail('A wrong nonce must be rejected.');
    }
    catch (IdTokenValidationException $e) {
      $this->assertStringContainsString('"nonce" does not match', $e->getMessage());
    }

    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('no "nonce" claim');
    $this->validator($this->keys)->validate($this->sign($this->baseClaims()), self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS256'], 'n-123');
  }

  /**
   * An expected nonce absent from the token is rejected.
   *
   * @covers ::validate
   */
  public function testMissingExpectedNonceRejected(): void {
    $token = $this->sign($this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS256'], 'expected');
  }

  /**
   * An unknown "kid" triggers exactly one forced refresh, then validates.
   *
   * @covers ::validate
   */
  public function testUnknownKidTriggersSingleRefresh(): void {
    $token = $this->sign($this->baseClaims());

    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    // First (cached) read lacks the kid; the forced refresh returns it.
    $provider->expects($this->exactly(2))
      ->method('getKeySet')
      ->willReturnOnConsecutiveCalls($this->otherKeys, $this->keys);

    $claims = (new OpenIDConnectIdTokenValidator($provider))
      ->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
    $this->assertSame(self::ISSUER, $claims['iss']);
  }

  /**
   * A "kid" absent even after a forced refresh is reported explicitly.
   *
   * @covers ::validate
   */
  public function testUnknownKidAfterRefreshRejected(): void {
    $token = $this->sign($this->baseClaims());
    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    // Neither the cached read nor the forced refresh knows this kid.
    $provider->expects($this->exactly(2))
      ->method('getKeySet')
      ->willReturn($this->otherKeys);
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('No signing key matches');
    (new OpenIDConnectIdTokenValidator($provider))
      ->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A JwksException from the provider is wrapped, preserving the cause.
   *
   * @covers ::validate
   */
  public function testJwksExceptionIsWrapped(): void {
    $token = $this->sign($this->baseClaims());
    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    $provider->method('getKeySet')->willThrowException(new JwksException('boom'));
    try {
      (new OpenIDConnectIdTokenValidator($provider))
        ->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
      $this->fail('Expected an IdTokenValidationException.');
    }
    catch (IdTokenValidationException $e) {
      $this->assertInstanceOf(JwksException::class, $e->getPrevious());
      // The reason reaches the log message.
      $this->assertSame('Unable to obtain the signing keys to verify the id_token: boom', $e->getMessage());
    }
  }

  /**
   * A non-string "alg" header is rejected without a type-coercion warning.
   *
   * @covers ::validate
   */
  public function testNonStringAlgRejected(): void {
    // "alg" as an array; crafted by hand since JWT::encode cannot produce it.
    $header = $this->base64url((string) json_encode(['alg' => ['RS256'], 'kid' => self::KID]));
    $payload = $this->base64url((string) json_encode($this->baseClaims()));
    $token = $header . '.' . $payload . '.sig';
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('names no signing algorithm');
    $this->noFetchValidator()->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A token with no "aud" claim is rejected.
   *
   * @covers ::validate
   */
  public function testMissingAudienceRejected(): void {
    $claims = $this->baseClaims();
    unset($claims['aud']);
    $token = $this->sign($claims);
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * A non-string (integer) "aud" is rejected, freezing the spec behavior.
   *
   * @covers ::validate
   */
  public function testIntegerAudienceRejected(): void {
    $token = $this->sign(['aud' => 12345] + $this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, '12345');
  }

  /**
   * The leeway also widens the "nbf" window.
   *
   * @covers ::validate
   */
  public function testLeewayAppliesToNbf(): void {
    $token = $this->sign(['nbf' => time() + 10] + $this->baseClaims());

    // Accepted with a 30s tolerance.
    $claims = $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS256'], NULL, 30);
    $this->assertSame(self::ISSUER, $claims['iss']);

    // Rejected with no tolerance.
    $this->expectException(IdTokenValidationException::class);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS256'], NULL, 0);
  }

  /**
   * A token without "kid" validates when the provider publishes a single key.
   *
   * @covers ::validate
   */
  public function testNoKidWithSingleKeyValidates(): void {
    // keyId = NULL -> no "kid" in the header.
    $token = JWT::encode($this->baseClaims(), $this->privateKey, 'RS256');
    $claims = $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
    $this->assertSame(self::ISSUER, $claims['iss']);
  }

  /**
   * A token without "kid" is rejected when several keys use its algorithm.
   *
   * @covers ::validate
   * @covers ::selectSigningKeys
   */
  public function testNoKidWithMultipleKeysRejected(): void {
    $token = JWT::encode($this->baseClaims(), $this->privateKey, 'RS256');
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('The id_token failed verification');
    $this->validator($this->twoKeys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * Without "kid", an invalid signature triggers one forced refresh.
   *
   * @covers ::validate
   */
  public function testNoKidKeyRotationTriggersSingleRefresh(): void {
    $token = JWT::encode($this->baseClaims(), $this->privateKey, 'RS256');

    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    // The cached set holds the old key; the forced refresh returns the new one.
    $provider->expects($this->exactly(2))
      ->method('getKeySet')
      ->willReturnCallback(fn (string $uri, bool $force_refresh): array => $force_refresh ? $this->keys : $this->otherKeys);

    $claims = (new OpenIDConnectIdTokenValidator($provider))
      ->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
    $this->assertSame(self::ISSUER, $claims['iss']);
  }

  /**
   * Without "kid", a signature still invalid after the refresh is rejected.
   *
   * @covers ::validate
   */
  public function testNoKidBadSignatureAfterRefreshRejected(): void {
    $token = JWT::encode($this->baseClaims(), $this->foreignKey, 'RS256');

    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    $provider->expects($this->exactly(2))
      ->method('getKeySet')
      ->willReturn($this->keys);

    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('The id_token failed verification: the id_token signature is invalid.');
    (new OpenIDConnectIdTokenValidator($provider))
      ->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * With a "kid", an invalid signature does not trigger a refresh.
   *
   * @covers ::validate
   */
  public function testKidBadSignatureMakesNoRefresh(): void {
    $token = JWT::encode($this->baseClaims(), $this->foreignKey, 'RS256', self::KID);

    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    $provider->expects($this->once())
      ->method('getKeySet')
      ->with(self::JWKS_URI, FALSE)
      ->willReturn($this->keys);

    $this->expectException(IdTokenValidationException::class);
    (new OpenIDConnectIdTokenValidator($provider))
      ->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
  }

  /**
   * An HS256 token keyed with an EC public key is rejected, even if allowed.
   *
   * Without "alg", the EC key takes the token's algorithm, and its public PEM
   * would become the HMAC secret.
   *
   * @covers ::validate
   */
  public function testHmacWithPublicKeyRejected(): void {
    [, $ecJwk] = $this->generateEcKeyPair('kid-ec');
    unset($ecJwk['alg']);
    $public_pem = JWK::parseKey($ecJwk, 'HS256')->getKeyMaterial();
    $token = JWT::encode($this->baseClaims(), $public_pem, 'HS256');

    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    $provider->expects($this->never())->method('getKeySet');

    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage('"HS256" is not an allowed signing algorithm');
    (new OpenIDConnectIdTokenValidator($provider))
      ->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['HS256', 'ES256']);
  }

  /**
   * Without "kid" and no cached key for its algorithm, the keys are refreshed.
   *
   * @covers ::validate
   * @covers ::resolveKeys
   */
  public function testNoKidNoKeyForAlgorithmTriggersRefresh(): void {
    [, $ecJwk] = $this->generateEcKeyPair('kid-ec');
    $token = JWT::encode($this->baseClaims(), $this->privateKey, 'RS256');

    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    // The cached set only has an ES256 key; the refresh returns the RS256 key.
    $provider->expects($this->exactly(2))
      ->method('getKeySet')
      ->willReturnCallback(fn (string $uri, bool $force_refresh): array => $force_refresh ? $this->keys : JWK::parseKeySet(['keys' => [$ecJwk]]));

    $claims = (new OpenIDConnectIdTokenValidator($provider))
      ->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE);
    $this->assertSame(self::ISSUER, $claims['iss']);
  }

  /**
   * Claims of the wrong type are rejected without PHP warnings.
   *
   * @param array $claims
   *   Claims that override the valid base claims.
   * @param string $expected_error
   *   A substring of the expected validation error.
   *
   * @covers ::validate
   * @covers ::validateAudience
   * @dataProvider providerClaimTypes
   */
  public function testClaimTypes(array $claims, string $expected_error): void {
    $token = $this->sign($claims + $this->baseClaims());
    $this->expectException(IdTokenValidationException::class);
    $this->expectExceptionMessage($expected_error);
    $this->validator($this->keys)->validate($token, self::JWKS_URI, self::ISSUER, self::AUDIENCE, ['RS256'], 'nonce-1');
  }

  /**
   * Data provider for testClaimTypes().
   *
   * @return array
   *   Test cases: claims, expected error.
   */
  public static function providerClaimTypes(): array {
    return [
      'array iss' => [['iss' => [self::ISSUER]], 'no "iss" claim, or it is not a string'],
      'integer aud in a list' => [['aud' => [self::AUDIENCE, 1]], '"aud" is not a string or an array of strings'],
      'object aud' => [['aud' => ['a' => self::AUDIENCE]], '"aud" is not a string or an array of strings'],
      'numeric-key object aud' => [
        ['aud' => (object) ['0' => self::AUDIENCE]],
        '"aud" is not a string or an array of strings',
      ],
      'array azp' => [['azp' => [self::AUDIENCE]], '"azp" does not match this client'],
      'array nonce' => [['nonce' => ['nonce-1']], '"nonce" does not match'],
    ];
  }

  /**
   * Builds a validator backed by a provider returning the given key set.
   *
   * @param \Firebase\JWT\Key[] $keys
   *   The key set the stub provider returns.
   *
   * @return \Drupal\openid_connect\OpenIDConnectIdTokenValidator
   *   The validator under test.
   */
  protected function validator(array $keys): OpenIDConnectIdTokenValidator {
    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    $provider->method('getKeySet')->willReturn($keys);
    return new OpenIDConnectIdTokenValidator($provider);
  }

  /**
   * Builds a validator whose provider must never be called.
   *
   * @return \Drupal\openid_connect\OpenIDConnectIdTokenValidator
   *   The validator under test.
   */
  protected function noFetchValidator(): OpenIDConnectIdTokenValidator {
    $provider = $this->createMock(OpenIDConnectJwksProviderInterface::class);
    $provider->expects($this->never())->method('getKeySet');
    return new OpenIDConnectIdTokenValidator($provider);
  }

  /**
   * The default set of valid claims.
   *
   * @return array
   *   Claims with a valid iss / aud / exp / iat.
   */
  protected function baseClaims(): array {
    return [
      'iss' => self::ISSUER,
      'aud' => self::AUDIENCE,
      'sub' => 'user-1',
      'exp' => time() + 3600,
      'iat' => time(),
    ];
  }

  /**
   * Signs claims into an RS256 id_token bearing the primary KID.
   *
   * @param array $claims
   *   The claim set.
   * @param string $alg
   *   The signing algorithm header (defaults to RS256).
   *
   * @return string
   *   The compact-serialized token.
   */
  protected function sign(array $claims, string $alg = 'RS256'): string {
    return JWT::encode($claims, $this->privateKey, $alg, self::KID);
  }

  /**
   * Crafts an unsigned "alg: none" token by hand.
   *
   * @param array $claims
   *   The claim set.
   *
   * @return string
   *   The header.payload. token with an empty signature.
   */
  protected function craftNoneToken(array $claims): string {
    $header = $this->base64url((string) json_encode(['alg' => 'none', 'typ' => 'JWT']));
    $payload = $this->base64url((string) json_encode($claims));
    return $header . '.' . $payload . '.';
  }

  /**
   * Generates an RSA key pair and its public JWK.
   *
   * @param string $kid
   *   The key id to stamp on the JWK.
   *
   * @return array
   *   A tuple: [PEM private key, JWK array].
   */
  protected function generateKeyPair(string $kid): array {
    $resource = openssl_pkey_new([
      'private_key_bits' => 2048,
      'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    openssl_pkey_export($resource, $private);
    $details = openssl_pkey_get_details($resource);
    $jwk = [
      'kty' => 'RSA',
      'use' => 'sig',
      'alg' => 'RS256',
      'kid' => $kid,
      'n' => $this->base64url($details['rsa']['n']),
      'e' => $this->base64url($details['rsa']['e']),
    ];
    return [$private, $jwk];
  }

  /**
   * Generates a P-256 EC key pair and its public ES256 JWK.
   *
   * @param string $kid
   *   The key id to stamp on the JWK.
   *
   * @return array
   *   A tuple: [PEM private key, JWK array].
   */
  protected function generateEcKeyPair(string $kid): array {
    $resource = openssl_pkey_new([
      'private_key_type' => OPENSSL_KEYTYPE_EC,
      'curve_name' => 'prime256v1',
    ]);
    openssl_pkey_export($resource, $private);
    $details = openssl_pkey_get_details($resource);
    $jwk = [
      'kty' => 'EC',
      'use' => 'sig',
      'alg' => 'ES256',
      'kid' => $kid,
      'crv' => 'P-256',
      'x' => $this->base64url(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
      'y' => $this->base64url(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
    ];
    return [$private, $jwk];
  }

  /**
   * Extracts the PEM public key from a PEM private key.
   */
  protected function publicPem(string $privatePem): string {
    return openssl_pkey_get_details(openssl_pkey_get_private($privatePem))['key'];
  }

  /**
   * Base64url-encodes a string (no padding).
   */
  protected function base64url(string $bytes): string {
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
  }

}
