<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;

/**
 * End-to-end coverage of the id_token verification gate.
 *
 * Uses the real container services (main service, validator, JWKS provider,
 * client plugin) with real RSA signatures; only the HTTP layer serving the
 * JWKS is mocked. The id_token deliberately carries no email address, so
 * every flow that passes the verification gate stops deterministically on
 * the "No email address provided" error: reaching it proves the login was
 * not denied by verification, without involving the session-bound login
 * finalization that a kernel test cannot perform.
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
class OpenIDConnectIdTokenIntegrationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'field',
    'file',
    'openid_connect',
    'system',
    'user',
  ];

  /**
   * The key id published in the mocked JWKS.
   */
  protected const KID = 'integration-test-key';

  /**
   * The provider's RSA private key, as a PEM string.
   *
   * @var string
   */
  protected string $providerKey;

  /**
   * An attacker's RSA private key, never published in the JWKS.
   *
   * @var string
   */
  protected string $attackerKey;

  /**
   * The JWKS document matching the provider key.
   *
   * @var array
   */
  protected array $jwks;

  /**
   * The Guzzle mock handler serving the JWKS responses.
   *
   * @var \GuzzleHttp\Handler\MockHandler
   */
  protected MockHandler $mockHandler;

  /**
   * Collects every message logged during the test.
   *
   * @var object
   */
  protected object $logCollector;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installConfig(['user', 'openid_connect']);

    $this->providerKey = self::generatePrivateKey();
    $this->attackerKey = self::generatePrivateKey();
    $this->jwks = ['keys' => [self::publicJwk($this->providerKey, self::KID)]];

    // Serve the JWKS through a mocked HTTP layer.
    $this->mockHandler = new MockHandler();
    $mock_client = new Client(['handler' => HandlerStack::create($this->mockHandler)]);
    $factory = new class ($mock_client) extends ClientFactory {

      // phpcs:ignore Drupal.Commenting.FunctionComment.Missing -- test stub.
      public function __construct(protected Client $mockClient) {}

      /**
       * {@inheritdoc}
       */
      public function fromOptions(array $config = []) {
        return $this->mockClient;
      }

    };
    $this->container->set('http_client_factory', $factory);

    // Collect the log messages: they are the observable outcome of the gate.
    $this->logCollector = new class () implements LoggerInterface {
      use RfcLoggerTrait;

      /**
       * The collected [level, message] pairs, placeholders replaced.
       *
       * @var array
       */
      public array $records = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $placeholders = array_filter($context, fn ($value, $key): bool => is_string($key) && str_starts_with($key, '@') && is_scalar($value), ARRAY_FILTER_USE_BOTH);
        $this->records[] = [$level, strtr((string) $message, $placeholders)];
      }

    };
    $this->container->get('logger.factory')->addLogger($this->logCollector);
  }

  /**
   * Generates an RSA private key.
   *
   * @return string
   *   The private key as a PEM string.
   */
  protected static function generatePrivateKey(): string {
    $resource = openssl_pkey_new([
      'private_key_bits' => 2048,
      'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    openssl_pkey_export($resource, $pem);
    return $pem;
  }

  /**
   * Builds the public JWK of a private key.
   *
   * @param string $private_pem
   *   The private key.
   * @param string $kid
   *   The key id to publish.
   *
   * @return array
   *   The JWK.
   */
  protected static function publicJwk(string $private_pem, string $kid): array {
    $details = openssl_pkey_get_details(openssl_pkey_get_private($private_pem));
    $base64url = fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    return [
      'kty' => 'RSA',
      'alg' => 'RS256',
      'use' => 'sig',
      'kid' => $kid,
      'n' => $base64url($details['rsa']['n']),
      'e' => $base64url($details['rsa']['e']),
    ];
  }

  /**
   * Signs an id_token for the test issuer / audience.
   *
   * @param string $private_pem
   *   The signing key.
   * @param array $claim_overrides
   *   Claims to add or override.
   *
   * @return string
   *   The compact-serialized token.
   */
  protected function signIdToken(string $private_pem, array $claim_overrides = []): string {
    $claims = $claim_overrides + [
      'iss' => 'https://idp.example.com/realm',
      'aud' => 'kernel-client-id',
      'sub' => 'integration-sub',
      'exp' => time() + 3600,
      'iat' => time() - 10,
    ];
    return JWT::encode($claims, $private_pem, 'RS256', self::KID);
  }

  /**
   * Creates a generic client configured for verification.
   *
   * @param string $id
   *   The entity id.
   * @param string $policy
   *   The verification policy.
   * @param string[] $algorithms
   *   The allowed signing algorithms.
   *
   * @return \Drupal\openid_connect\OpenIDConnectClientEntityInterface
   *   The client entity.
   */
  protected function createClient(string $id, string $policy, array $algorithms = ['RS256']): OpenIDConnectClientEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => $id,
      'label' => $id,
      'plugin' => 'generic',
      'settings' => [
        'client_id' => 'kernel-client-id',
        'client_secret' => 'secret',
        'issuer' => 'https://idp.example.com/realm',
        'jwks_uri' => 'https://idp.example.com/oauth2/certs',
        'verify_id_token' => $policy,
        'id_token_signing_algorithms' => $algorithms,
        'issuer_url' => '',
        'authorization_endpoint' => 'https://idp.example.com/oauth2/authorize',
        'token_endpoint' => 'https://idp.example.com/oauth2/token',
        // No userinfo endpoint: the (verified) id_token claims are the user
        // information, which keeps the flow free of a second HTTP mock.
        'userinfo_endpoint' => '',
        'end_session_endpoint' => '',
        'scopes' => ['openid', 'email'],
      ],
    ])->save();
    return $storage->loadUnchanged($id);
  }

  /**
   * Asserts whether a message containing the substring was logged.
   *
   * @param string $needle
   *   The message substring.
   * @param bool $expected
   *   TRUE when the message must have been logged, FALSE when it must not.
   */
  protected function assertLogged(string $needle, bool $expected): void {
    $found = FALSE;
    foreach ($this->logCollector->records as [, $message]) {
      if (str_contains($message, $needle)) {
        $found = TRUE;
        break;
      }
    }
    $this->assertSame($expected, $found, sprintf('Message "%s" was %slogged.', $needle, $expected ? 'not ' : ''));
  }

  /**
   * Runs completeAuthorization() for a client and an id_token.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   The client.
   * @param string $id_token
   *   The id_token.
   *
   * @return bool
   *   The authorization result.
   */
  protected function authorize(OpenIDConnectClientEntityInterface $client, string $id_token): bool {
    return $this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, [
        'id_token' => $id_token,
        'access_token' => 'opaque-access-token',
      ]);
  }

  /**
   * A genuinely signed token passes verification; the JWKS fetch is cached.
   *
   * @covers ::completeAuthorization
   * @covers ::validateIdToken
   */
  public function testStrictValidTokenPassesVerification(): void {
    $this->mockHandler->append(new Response(200, [], json_encode($this->jwks)));
    $client = $this->createClient('strict_valid', 'strict');

    $this->assertFalse($this->authorize($client, $this->signIdToken($this->providerKey)));

    // The flow was stopped by the missing email, NOT by the verification.
    $this->assertLogged('No email address provided', TRUE);
    $this->assertLogged('id_token validation failed', FALSE);
    $this->assertCount(0, $this->mockHandler, 'The JWKS was fetched.');

    // A second login does not fetch the JWKS again: the mock queue is empty,
    // so only the cache can have provided the keys.
    $this->logCollector->records = [];
    $this->assertFalse($this->authorize($client, $this->signIdToken($this->providerKey)));
    $this->assertLogged('No email address provided', TRUE);
    $this->assertLogged('id_token validation failed', FALSE);
  }

  /**
   * A token signed by an attacker key is denied in strict mode.
   *
   * @covers ::completeAuthorization
   * @covers ::validateIdToken
   */
  public function testStrictForgedTokenIsDenied(): void {
    $this->mockHandler->append(new Response(200, [], json_encode($this->jwks)));
    $client = $this->createClient('strict_forged', 'strict');

    // Same kid as the provider key: the attacker fully controls the token
    // header and payload, only the signature cannot match.
    $this->assertFalse($this->authorize($client, $this->signIdToken($this->attackerKey, ['sub' => 'victim-sub'])));

    $this->assertLogged('id_token validation failed', TRUE);
    // The login was denied before any claim was used.
    $this->assertLogged('No email address provided', FALSE);
  }

  /**
   * The same forged token is tolerated, but logged, in warn mode.
   *
   * @covers ::completeAuthorization
   * @covers ::validateIdToken
   */
  public function testWarnForgedTokenProceedsWithWarning(): void {
    $this->mockHandler->append(new Response(200, [], json_encode($this->jwks)));
    $client = $this->createClient('warn_forged', 'warn');

    $this->assertFalse($this->authorize($client, $this->signIdToken($this->attackerKey)));

    $this->assertLogged('id_token validation failed', TRUE);
    // The flow proceeded past the gate and stopped on the missing email.
    $this->assertLogged('No email address provided', TRUE);
  }

  /**
   * A key published without "alg" verifies tokens of any allowed algorithm.
   *
   * The "alg" member of a JWK is optional (RFC 7517 section 4.4).
   *
   * @covers ::completeAuthorization
   * @covers ::validateIdToken
   */
  public function testKeyWithoutAlgVerifiesOtherAlgorithms(): void {
    $jwk = self::publicJwk($this->providerKey, self::KID);
    unset($jwk['alg']);
    $this->mockHandler->append(new Response(200, [], json_encode(['keys' => [$jwk]])));
    $client = $this->createClient('no_alg', 'strict', ['RS384', 'RS512']);

    foreach (['RS384', 'RS512'] as $alg) {
      $this->logCollector->records = [];
      $id_token = JWT::encode([
        'iss' => 'https://idp.example.com/realm',
        'aud' => 'kernel-client-id',
        'sub' => 'integration-sub',
        'exp' => time() + 3600,
        'iat' => time() - 10,
      ], $this->providerKey, $alg, self::KID);

      $this->assertFalse($this->authorize($client, $id_token));
      // The flow was stopped by the missing email, NOT by the verification.
      $this->assertLogged('id_token validation failed', FALSE);
      $this->assertLogged('No email address provided', TRUE);
    }
  }

  /**
   * The disabled policy never touches the network.
   *
   * @covers ::completeAuthorization
   * @covers ::validateIdToken
   */
  public function testDisabledPolicySkipsVerification(): void {
    // Nothing is queued: any HTTP request would make the flow observable as
    // a validation failure.
    $client = $this->createClient('disabled', 'disabled');

    $this->assertFalse($this->authorize($client, $this->signIdToken($this->attackerKey)));

    $this->assertLogged('id_token validation failed', FALSE);
    $this->assertLogged('No email address provided', TRUE);
  }

  /**
   * Data provider for testNonce().
   *
   * @return array
   *   The policy, the nonce stored in the session, the nonce claim of the
   *   token, whether the login must pass the verification gate, the
   *   expected policy log message, and the expected nonce error.
   */
  public static function nonceProvider(): array {
    $warn = 'login allowed, policy is "warn"';
    return [
      'strict, matching nonce' => ['strict', 'flow-nonce', 'flow-nonce', TRUE, NULL, NULL],
      'strict, wrong nonce' => [
        'strict', 'flow-nonce', 'replayed-nonce', FALSE, 'Login denied', '"nonce" does not match',
      ],
      'strict, nonce missing from the token' => [
        'strict', 'flow-nonce', NULL, FALSE, 'Login denied', 'no "nonce" claim',
      ],
      'warn, matching nonce' => ['warn', 'flow-nonce', 'flow-nonce', TRUE, NULL, NULL],
      'warn, wrong nonce' => ['warn', 'flow-nonce', 'replayed-nonce', TRUE, $warn, '"nonce" does not match'],
      'warn, nonce missing from the token' => ['warn', 'flow-nonce', NULL, TRUE, $warn, 'no "nonce" claim'],
      // A request without a nonce, for example from a client that overrides
      // getUrlOptions(), has nothing to check.
      'strict, no session nonce, token with nonce' => ['strict', NULL, 'any-nonce', TRUE, NULL, NULL],
      'strict, no session nonce, token without nonce' => ['strict', NULL, NULL, TRUE, NULL, NULL],
    ];
  }

  /**
   * The nonce of the authorization request is checked, then consumed.
   *
   * @param string $policy
   *   The verification policy.
   * @param string|null $session_nonce
   *   The nonce stored in the session, or NULL for none.
   * @param string|null $token_nonce
   *   The nonce claim of the id_token, or NULL for none.
   * @param bool $expect_proceed
   *   Whether the login must pass the verification gate.
   * @param string|null $expected_log
   *   A substring of the expected verification log message, or NULL.
   * @param string|null $expected_error
   *   A substring of the expected nonce error, or NULL.
   *
   * @covers ::completeAuthorization
   * @covers ::validateIdToken
   * @dataProvider nonceProvider
   */
  public function testNonce(string $policy, ?string $session_nonce, ?string $token_nonce, bool $expect_proceed, ?string $expected_log, ?string $expected_error): void {
    $this->mockHandler->append(new Response(200, [], json_encode($this->jwks)));
    $client = $this->createClient('nonce_' . $policy, $policy);
    $session = $this->container->get('openid_connect.session');
    if ($session_nonce !== NULL) {
      $session->saveNonce($session_nonce);
    }

    $claims = $token_nonce === NULL ? [] : ['nonce' => $token_nonce];
    $this->assertFalse($this->authorize($client, $this->signIdToken($this->providerKey, $claims)));

    $this->assertLogged('No email address provided', $expect_proceed);
    if ($expected_log === NULL) {
      $this->assertLogged('id_token validation failed', FALSE);
    }
    else {
      $this->assertLogged($expected_log, TRUE);
      $this->assertLogged($expected_error, TRUE);
    }
    $this->assertNull($session->retrieveNonce(FALSE), 'The nonce is single use.');
  }

  /**
   * The nonce is consumed even when the policy skips verification.
   *
   * @covers ::validateIdToken
   */
  public function testNonceConsumedWhenVerificationDisabled(): void {
    $client = $this->createClient('nonce_disabled', 'disabled');
    $session = $this->container->get('openid_connect.session');
    $session->saveNonce('flow-nonce');

    $this->assertFalse($this->authorize($client, $this->signIdToken($this->providerKey)));

    $this->assertNull($session->retrieveNonce(FALSE));
  }

}
