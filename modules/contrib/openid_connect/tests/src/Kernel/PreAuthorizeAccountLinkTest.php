<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Tests linking an account returned by the pre-authorize hook.
 *
 * The module logs in an account returned by
 * hook_openid_connect_pre_authorize(), but does not link it to the remote
 * "sub". Sites link it from hook_openid_connect_post_authorize(), as
 * documented in openid_connect.api.php. The test hooks module implements that
 * documented example.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3302944
 * @see hook_openid_connect_post_authorize()
 * @see _openid_connect_test_hooks_link_account()
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
class PreAuthorizeAccountLinkTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'file',
    'openid_connect',
    'openid_connect_test_hooks',
    'system',
    'user',
  ];

  /**
   * The remote user identifier in the id_token.
   */
  protected const SUB = 'remote-user-3302944';

  /**
   * The email address in the id_token.
   */
  protected const EMAIL = 'remote-3302944@example.com';

  /**
   * The externalauth provider name of the test client.
   *
   * It uses the client entity ID, which differs from the "generic" plugin ID.
   */
  protected const PROVIDER = 'openid_connect.corp_sso';

  /**
   * The key id published in the mocked JWKS.
   */
  protected const KID = 'pre-authorize-link-key';

  /**
   * The provider's RSA private key, as a PEM string.
   */
  protected string $providerKey;

  /**
   * An attacker's RSA private key, never published in the JWKS.
   */
  protected string $attackerKey;

  /**
   * The "sub" claim of the next id_token.
   */
  protected string $sub = self::SUB;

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

    // Serve the JWKS through a mocked HTTP layer. The JWKS is cached after
    // the first request.
    $jwks = new Response(200, [], Json::encode([
      'keys' => [self::publicJwk($this->providerKey, self::KID)],
    ]));
    $jwks_client = new Client([
      'handler' => HandlerStack::create(new MockHandler([$jwks])),
    ]);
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

    $this->container->get('state')->set('openid_connect_test_hooks.post_authorize', TRUE);
  }

  /**
   * Tests that the module itself does not link the hook's account.
   *
   * @covers ::completeAuthorization
   */
  public function testHookAccountIsNotLinkedByTheModule(): void {
    $account = $this->createLocalUser();
    $this->selectAccount($account);
    $client = $this->createClient('strict');

    $this->assertTrue($this->authorize($client));
    $this->assertSame((int) $account->id(), (int) $this->container->get('current_user')->id());
    $this->assertSame([], $this->authmap()->getAll((int) $account->id()));
    // Logout finds the client in the session, so it does not need the link.
    $this->assertSame('corp_sso', $this->container->get('openid_connect.session')->retrieveClientName());

    // Without the hook, the next login does not find the account. With
    // visitor registration, it creates another one.
    $this->selectAccount(NULL);
    $this->assertTrue($this->authorize($client));
    $this->assertNotSame((int) $account->id(), (int) $this->container->get('current_user')->id());
    $data = $this->getPostAuthorizeData();
    $this->assertTrue($data[1]['is_new']);
  }

  /**
   * Tests linking the hook's account from the post-authorize hook.
   *
   * @covers ::completeAuthorization
   */
  public function testPostAuthorizeLinksHookAccount(): void {
    $this->enableLinking();
    $account = $this->createLocalUser();
    $this->selectAccount($account);
    $client = $this->createClient('strict');

    $this->assertTrue($this->authorize($client));
    $this->assertSame(static::SUB, $this->authmap()->get((int) $account->id(), static::PROVIDER));

    // The next login finds the account by its "sub", without the hook.
    $this->selectAccount(NULL);
    $this->assertTrue($this->authorize($client));
    $this->assertSame((int) $account->id(), (int) $this->container->get('current_user')->id());
    $data = $this->getPostAuthorizeData();
    $this->assertSame((int) $account->id(), $data[1]['uid']);
    $this->assertFalse($data[1]['is_new']);
  }

  /**
   * Tests that linking keeps the account's mapping to another "sub".
   *
   * @param string $other_sub
   *   The "sub" the account is already mapped to.
   *
   * @covers ::completeAuthorization
   * @dataProvider providerOtherSub
   */
  public function testLinkingKeepsAccountMapping(string $other_sub): void {
    $this->enableLinking();
    $account = $this->createLocalUser();
    $this->externalAuth()->linkExistingAccount($other_sub, static::PROVIDER, $account);
    $this->selectAccount($account);

    $this->assertTrue($this->authorize($this->createClient('strict')));
    $this->assertSame((int) $account->id(), (int) $this->container->get('current_user')->id());
    $this->assertSame($other_sub, $this->authmap()->get((int) $account->id(), static::PROVIDER));
    $this->assertFalse($this->authmap()->getUid(static::SUB, static::PROVIDER));
  }

  /**
   * Data provider for testLinkingKeepsAccountMapping().
   *
   * @return array
   *   Test cases: the "sub" the account is already mapped to.
   */
  public static function providerOtherSub(): array {
    return [
      'another sub' => ['other-sub'],
      'a falsy sub' => ['0'],
    ];
  }

  /**
   * Tests that linking keeps a "sub" mapped to another account.
   *
   * @covers ::completeAuthorization
   */
  public function testLinkingKeepsSubMappedToAnotherAccount(): void {
    $this->enableLinking();
    $mapped = $this->createUser([], NULL, FALSE, ['mail' => static::EMAIL]);
    $this->externalAuth()->linkExistingAccount(static::SUB, static::PROVIDER, $mapped);
    $account = $this->createLocalUser();
    $this->selectAccount($account);

    $this->assertTrue($this->authorize($this->createClient('strict')));
    $this->assertSame((int) $account->id(), (int) $this->container->get('current_user')->id());
    $this->assertSame((int) $mapped->id(), (int) $this->authmap()->getUid(static::SUB, static::PROVIDER));
    $this->assertFalse($this->authmap()->get((int) $account->id(), static::PROVIDER));
  }

  /**
   * Tests that a blocked account is not linked.
   *
   * The post-authorize hook does not run when the login fails.
   *
   * @covers ::completeAuthorization
   */
  public function testBlockedAccountIsNotLinked(): void {
    $this->enableLinking();
    $account = $this->createLocalUser();
    $account->block()->save();
    $this->selectAccount($account);

    $this->assertFalse($this->authorize($this->createClient('strict')));
    $this->assertSame([], $this->getPostAuthorizeData());
    $this->assertSame([], $this->authmap()->getAll((int) $account->id()));
  }

  /**
   * Tests that an account is not linked from an unverified id_token.
   *
   * Both cases still log in: the warn policy tolerates a forged id_token, and
   * the disabled policy verifies nothing.
   *
   * @param string $policy
   *   The client's id_token verification policy.
   * @param bool $forged
   *   Whether the id_token is signed by a key absent from the JWKS.
   *
   * @covers ::completeAuthorization
   * @dataProvider providerUnverifiedToken
   */
  public function testUnverifiedTokenIsNotLinked(string $policy, bool $forged): void {
    $this->enableLinking();
    $account = $this->createLocalUser();
    $this->selectAccount($account);

    $this->assertTrue($this->authorize($this->createClient($policy), $forged ? $this->attackerKey : NULL));
    $this->assertSame((int) $account->id(), (int) $this->container->get('current_user')->id());
    $this->assertSame([], $this->authmap()->getAll((int) $account->id()));
  }

  /**
   * Data provider for testUnverifiedTokenIsNotLinked().
   *
   * @return array
   *   Test cases: policy, forged token.
   */
  public static function providerUnverifiedToken(): array {
    return [
      'warn, forged token' => ['warn', TRUE],
      'disabled, valid token' => ['disabled', FALSE],
    ];
  }

  /**
   * Tests linking for a client without an id_token.
   *
   * A plain OAuth 2.0 client has no verification policy. The GitHub client
   * uses the numeric GitHub user ID as the "sub".
   *
   * @covers ::completeAuthorization
   */
  public function testClientWithoutIdTokenIsLinked(): void {
    $this->enableLinking();
    $account = $this->createLocalUser();
    $this->selectAccount($account);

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
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => 'corp_github',
      'label' => 'Corporate GitHub',
      'plugin' => 'github',
      'settings' => [
        'client_id' => 'github-client-id',
        'client_secret' => 'secret',
      ],
    ])->save();

    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($storage->loadUnchanged('corp_github'), ['access_token' => 'github-access-token']));
    $this->assertSame('4242', $this->authmap()->get((int) $account->id(), 'openid_connect.corp_github'));
  }

  /**
   * Tests that a "sub" too long for the authmap does not break the login.
   *
   * OIDC Core allows a "sub" of up to 255 characters. Externalauth stores up
   * to 128, so the documented example catches its exception.
   *
   * @covers ::completeAuthorization
   */
  public function testTooLongSubIsNotLinked(): void {
    $this->enableLinking();
    $this->sub = str_repeat('a', 129);
    $account = $this->createLocalUser();
    $this->selectAccount($account);

    $this->assertTrue($this->authorize($this->createClient('strict')));
    $this->assertSame((int) $account->id(), (int) $this->container->get('current_user')->id());
    $this->assertSame([], $this->authmap()->getAll((int) $account->id()));
  }

  /**
   * Tests linking when the current user connects their account.
   *
   * The post-authorize hook also runs from connectCurrentUser(). When the
   * pre-authorize hook returns the current user, the module does not link it.
   *
   * @covers ::connectCurrentUser
   */
  public function testConnectCurrentUserIsLinked(): void {
    $this->enableLinking();
    $account = $this->createLocalUser();
    $this->selectAccount($account);
    $this->setCurrentUser($account);

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->connectCurrentUser($this->createClient('strict'), $this->tokens($this->providerKey)));
    $this->assertSame(static::SUB, $this->authmap()->get((int) $account->id(), static::PROVIDER));
  }

  /**
   * Tests that a blocked current user is not linked when connecting.
   *
   * The module does not check whether the account is blocked when the current
   * user connects their account, so the documented example does.
   *
   * @covers ::connectCurrentUser
   */
  public function testConnectBlockedCurrentUserIsNotLinked(): void {
    $this->enableLinking();
    $account = $this->createLocalUser();
    $account->block()->save();
    $this->selectAccount($account);
    $this->setCurrentUser($account);

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->connectCurrentUser($this->createClient('strict'), $this->tokens($this->providerKey)));
    $this->assertSame([], $this->authmap()->getAll((int) $account->id()));
  }

  /**
   * Creates an account that only the pre-authorize hook can select.
   *
   * Its email differs from the id_token, so neither the authmap lookup nor
   * the email match finds it.
   *
   * @return \Drupal\user\UserInterface
   *   The account.
   */
  protected function createLocalUser(): UserInterface {
    return $this->createUser([], NULL, FALSE, ['mail' => 'local@example.com']);
  }

  /**
   * Makes the pre-authorize test hook return an account.
   *
   * @param \Drupal\user\UserInterface|null $account
   *   The account to return, or NULL to return TRUE.
   */
  protected function selectAccount(?UserInterface $account): void {
    $state = $this->container->get('state');
    if ($account) {
      $state->set('openid_connect_test_hooks.pre_authorize_uid', $account->id());
    }
    else {
      $state->delete('openid_connect_test_hooks.pre_authorize_uid');
    }
  }

  /**
   * Enables the documented linking example in the post-authorize test hook.
   */
  protected function enableLinking(): void {
    $this->container->get('state')->set('openid_connect_test_hooks.post_authorize_link', TRUE);
  }

  /**
   * Runs completeAuthorization() as an anonymous user.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   The client.
   * @param string|null $signing_key
   *   The key that signs the id_token. Defaults to the provider's key.
   *
   * @return bool
   *   The authorization result.
   */
  protected function authorize(OpenIDConnectClientEntityInterface $client, ?string $signing_key = NULL): bool {
    $this->setCurrentUser(new AnonymousUserSession());
    return $this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, $this->tokens($signing_key ?? $this->providerKey));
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
      'sub' => $this->sub,
      'email' => static::EMAIL,
      'exp' => time() + 3600,
      'iat' => time() - 10,
    ], $signing_key, 'RS256', self::KID);
    return ['id_token' => $id_token, 'access_token' => 'opaque-access-token'];
  }

  /**
   * Creates a generic client whose id_token claims are the user information.
   *
   * @param string $policy
   *   The id_token verification policy.
   *
   * @return \Drupal\openid_connect\OpenIDConnectClientEntityInterface
   *   The client entity.
   */
  protected function createClient(string $policy): OpenIDConnectClientEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => 'corp_sso',
      'label' => 'Corporate SSO',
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
    return $storage->loadUnchanged('corp_sso');
  }

  /**
   * Returns the externalauth service.
   *
   * @return \Drupal\externalauth\ExternalAuthInterface
   *   The service.
   */
  protected function externalAuth() {
    return $this->container->get('externalauth.externalauth');
  }

  /**
   * Returns the externalauth authmap service.
   *
   * @return \Drupal\externalauth\AuthmapInterface
   *   The service.
   */
  protected function authmap() {
    return $this->container->get('externalauth.authmap');
  }

  /**
   * Returns the data captured by the post-authorize test hook.
   *
   * @return array
   *   A list of arrays with 'uid' and 'is_new' keys, one per invocation.
   */
  protected function getPostAuthorizeData(): array {
    return $this->container->get('state')
      ->get('openid_connect_test_hooks.post_authorize.data', []);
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
