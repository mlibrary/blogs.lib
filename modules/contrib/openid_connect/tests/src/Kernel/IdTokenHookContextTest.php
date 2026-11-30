<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\IdTokenVerificationPolicy;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Tests the id_token verification keys passed to the hooks.
 *
 * Every hook that receives the authorization context must get
 * "id_token_verified" and "id_token_policy".
 *
 * @see https://www.drupal.org/project/openid_connect/issues/2458443
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
class IdTokenHookContextTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'field',
    'file',
    'openid_connect',
    'openid_connect_test_hooks',
    'system',
    'user',
  ];

  /**
   * The hooks that receive the authorization context during a login.
   */
  protected const HOOKS = [
    'userinfo_alter',
    'pre_authorize',
    'user_properties_ignore_alter',
    'userinfo_claim_alter',
    'userinfo_save',
    'post_authorize',
  ];

  /**
   * The key id published in the mocked JWKS.
   */
  protected const KID = 'hook-context-key';

  /**
   * The provider's RSA private key, as a PEM string.
   */
  protected string $providerKey;

  /**
   * An attacker's RSA private key, never published in the JWKS.
   */
  protected string $attackerKey;

  /**
   * The Guzzle mock handler serving the JWKS responses.
   */
  protected MockHandler $jwksHandler;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user', 'openid_connect']);

    // Create uid 1 so test accounts never become the super user.
    $this->createUser([], 'admin');
    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS)
      ->save();

    $this->providerKey = self::generatePrivateKey();
    $this->attackerKey = self::generatePrivateKey();

    // Serve the JWKS through a mocked HTTP layer.
    $this->jwksHandler = new MockHandler();
    $this->jwksHandler->append(new Response(200, [], Json::encode([
      'keys' => [self::publicJwk($this->providerKey, self::KID)],
    ])));
    $jwks_client = new Client(['handler' => HandlerStack::create($this->jwksHandler)]);
    $this->container->set('http_client_factory', new class ($jwks_client) extends ClientFactory {

      // phpcs:ignore Drupal.Commenting.FunctionComment.Missing -- test stub.
      public function __construct(protected Client $mockClient) {}

      /**
       * {@inheritdoc}
       */
      public function fromOptions(array $config = []) {
        return $this->mockClient;
      }

    });

    $this->container->get('state')->set('openid_connect_test_hooks.id_token_context', TRUE);
  }

  /**
   * Every hook receives the verification outcome and the client's policy.
   *
   * @param string $policy
   *   The client's verification policy.
   * @param bool $forged
   *   Whether the id_token is signed by a key absent from the JWKS.
   * @param bool $expected_verified
   *   The expected "id_token_verified" value.
   *
   * @covers ::completeAuthorization
   * @covers ::buildContext
   * @dataProvider providerHookContext
   */
  public function testHookContext(string $policy, bool $forged, bool $expected_verified): void {
    $client = $this->createClient($policy);

    $this->assertTrue($this->authorize($client, $forged ? $this->attackerKey : $this->providerKey));

    $this->assertHookContext($expected_verified, IdTokenVerificationPolicy::from($policy), self::HOOKS);
  }

  /**
   * Data provider for testHookContext().
   *
   * @return array
   *   Test cases: policy, forged token, expected "id_token_verified".
   */
  public static function providerHookContext(): array {
    return [
      'strict, valid token' => ['strict', FALSE, TRUE],
      'warn, valid token' => ['warn', FALSE, TRUE],
      'warn, forged token' => ['warn', TRUE, FALSE],
      'disabled, valid token' => ['disabled', FALSE, FALSE],
    ];
  }

  /**
   * With the strict policy, no hook runs for a forged id_token.
   *
   * @covers ::completeAuthorization
   * @covers ::buildContext
   */
  public function testStrictForgedTokenRunsNoHook(): void {
    $client = $this->createClient('strict');

    $this->assertFalse($this->authorize($client, $this->attackerKey));

    $this->assertSame([], $this->getHookContextData());
  }

  /**
   * The connect flow passes the same keys to its hooks.
   *
   * @covers ::connectCurrentUser
   * @covers ::buildContext
   */
  public function testConnectCurrentUserHookContext(): void {
    $this->config('openid_connect.settings')->set('always_save_userinfo', TRUE)->save();
    $this->setCurrentUser($this->createUser());
    $client = $this->createClient('strict');

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->connectCurrentUser($client, $this->tokens($this->providerKey)));

    $this->assertHookContext(TRUE, IdTokenVerificationPolicy::Strict, self::HOOKS);
  }

  /**
   * A hook can deny logins with an unverified id_token.
   *
   * @covers ::completeAuthorization
   */
  public function testHookDeniesUnverifiedToken(): void {
    $this->container->get('state')->set('openid_connect_test_hooks.deny_unverified', TRUE);
    $client = $this->createClient('warn');

    $this->assertFalse($this->authorize($client, $this->attackerKey));
    $this->assertHookContext(FALSE, IdTokenVerificationPolicy::Warn, ['userinfo_alter', 'pre_authorize']);

    // The same client accepts a valid id_token.
    $this->container->get('state')->delete('openid_connect_test_hooks.id_token_context.data');
    $this->assertTrue($this->authorize($client, $this->providerKey));
    $this->assertHookContext(TRUE, IdTokenVerificationPolicy::Warn, self::HOOKS);
  }

  /**
   * A plain OAuth 2.0 client has no policy.
   *
   * @covers ::completeAuthorization
   * @covers ::getIdTokenVerificationPolicy
   */
  public function testUnsupportedClientHookContext(): void {
    // The GitHub client reads the user from its API, through http_client.
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], Json::encode([
          'id' => 4242,
          'login' => 'octocat',
          'email' => 'octocat@example.com',
        ])),
      ])),
    ]));
    // A hook that denies unverified logins must still let these through.
    $this->container->get('state')->set('openid_connect_test_hooks.deny_unverified', TRUE);
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => 'github',
      'label' => 'GitHub',
      'plugin' => 'github',
      'settings' => [
        'client_id' => 'github-client-id',
        'client_secret' => 'secret',
      ],
    ])->save();

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($storage->loadUnchanged('github'), ['access_token' => 'github-access-token']));

    // GitHub provides no "zoneinfo" claim, so the claim alter hook does not
    // run.
    $this->assertHookContext(FALSE, NULL, array_diff(self::HOOKS, ['userinfo_claim_alter']));
  }

  /**
   * Asserts that exactly the listed hooks ran, and the keys they received.
   *
   * @param bool $verified
   *   The expected "id_token_verified" value.
   * @param \Drupal\openid_connect\IdTokenVerificationPolicy|null $policy
   *   The expected "id_token_policy" value.
   * @param string[] $hooks
   *   The hooks that must have run. No other hook may run.
   */
  protected function assertHookContext(bool $verified, ?IdTokenVerificationPolicy $policy, array $hooks): void {
    $expected = array_fill_keys($hooks, [
      'keys_present' => TRUE,
      'id_token_verified' => $verified,
      'id_token_policy' => $policy,
    ]);
    $data = $this->getHookContextData();
    ksort($expected);
    ksort($data);
    $this->assertSame($expected, $data);
  }

  /**
   * Returns the keys recorded by the test hooks, keyed by hook name.
   *
   * @return array
   *   The recorded data.
   */
  protected function getHookContextData(): array {
    return $this->container->get('state')->get('openid_connect_test_hooks.id_token_context.data', []);
  }

  /**
   * Runs completeAuthorization() as an anonymous user.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   The client.
   * @param string $signing_key
   *   The key that signs the id_token.
   *
   * @return bool
   *   The authorization result.
   */
  protected function authorize(OpenIDConnectClientEntityInterface $client, string $signing_key): bool {
    $this->setCurrentUser(new AnonymousUserSession());
    return $this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, $this->tokens($signing_key));
  }

  /**
   * Returns a token response with a signed id_token.
   *
   * @param string $signing_key
   *   The key that signs the id_token.
   *
   * @return array
   *   The tokens.
   */
  protected function tokens(string $signing_key): array {
    $id_token = JWT::encode([
      'iss' => 'https://idp.example.com/realm',
      'aud' => 'kernel-client-id',
      'sub' => 'hook-context-sub',
      'email' => 'hook-context@example.com',
      'zoneinfo' => 'Europe/Paris',
      'exp' => time() + 3600,
      'iat' => time() - 10,
    ], $signing_key, 'RS256', self::KID);
    return ['id_token' => $id_token, 'access_token' => 'opaque-access-token'];
  }

  /**
   * Creates a generic client whose id_token claims are the user information.
   *
   * @param string $policy
   *   The verification policy.
   *
   * @return \Drupal\openid_connect\OpenIDConnectClientEntityInterface
   *   The client entity.
   */
  protected function createClient(string $policy): OpenIDConnectClientEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => 'generic',
      'label' => 'Generic',
      'plugin' => 'generic',
      'settings' => [
        'client_id' => 'kernel-client-id',
        'client_secret' => 'secret',
        'issuer' => 'https://idp.example.com/realm',
        'jwks_uri' => 'https://idp.example.com/oauth2/certs',
        'verify_id_token' => $policy,
        'id_token_signing_algorithms' => ['RS256'],
        'issuer_url' => '',
        'authorization_endpoint' => 'https://idp.example.com/oauth2/authorize',
        'token_endpoint' => 'https://idp.example.com/oauth2/token',
        'userinfo_endpoint' => '',
        'end_session_endpoint' => '',
        'scopes' => ['openid', 'email'],
      ],
    ])->save();
    return $storage->loadUnchanged('generic');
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

}
