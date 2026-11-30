<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\Render\Element;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\IdTokenVerificationPolicy;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectIdTokenClientInterface;
use Drupal\openid_connect_windows_aad\Plugin\OpenIDConnectClient\WindowsAad;
use Drupal\Tests\SchemaCheckTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Firebase\JWT\JWT;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;

/**
 * Tests the id_token verification with the openid_connect_windows_aad client.
 *
 * The Windows AAD client is the most widely used third-party client plugin. It
 * extends OpenIDConnectClientBase, so it inherits the id_token verification
 * capability, but declares its own configuration schema and overrides the
 * token and userinfo retrieval. These tests make sure the verification works
 * for it and does not break its existing configuration.
 *
 * @group openid_connect
 */
class WindowsAadCompatibilityTest extends KernelTestBase {

  use SchemaCheckTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'field',
    'file',
    'key',
    'openid_connect',
    'openid_connect_windows_aad',
    'system',
    'user',
  ];

  /**
   * The Entra ID tenant used in the test issuer.
   */
  protected const TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

  /**
   * The expected issuer, as published by the v2.0 discovery document.
   */
  protected const ISSUER = 'https://login.microsoftonline.com/' . self::TENANT . '/v2.0';

  /**
   * The JWKS endpoint of the tenant.
   */
  protected const JWKS_URI = 'https://login.microsoftonline.com/' . self::TENANT . '/discovery/v2.0/keys';

  /**
   * The application (client) id.
   */
  protected const CLIENT_ID = '6731de76-14a6-49ae-97bc-6eba6914391e';

  /**
   * The key id published in the mocked JWKS.
   */
  protected const KID = 'aad-test-key';

  /**
   * The end session endpoint of the tenant.
   */
  protected const END_SESSION = 'https://login.microsoftonline.com/' . self::TENANT . '/oauth2/v2.0/logout';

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
    require_once DRUPAL_ROOT . '/' . $this->container->get('extension.list.module')->getPath('openid_connect') . '/openid_connect.post_update.php';

    $this->providerKey = self::generatePrivateKey();
    $this->attackerKey = self::generatePrivateKey();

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
       * The collected [level, message template] pairs.
       *
       * @var array
       */
      public array $records = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->records[] = [$level, (string) $message];
      }

    };
    $this->container->get('logger.factory')->addLogger($this->logCollector);
  }

  /**
   * The Windows AAD client exposes the id_token verification capability.
   */
  public function testClientIsVerificationCapable(): void {
    $plugin = $this->createClient('capable', [])->getPlugin();

    $this->assertInstanceOf(WindowsAad::class, $plugin);
    $this->assertInstanceOf(OpenIDConnectIdTokenClientInterface::class, $plugin);
    $this->assertTrue($plugin->supportsIdTokenValidation());
    // Nothing configured yet: the non-blocking fallback applies.
    $this->assertSame(IdTokenVerificationPolicy::Warn, $plugin->getIdTokenVerificationPolicy());
    $this->assertNull($plugin->getIssuer());
    $this->assertNull($plugin->getJwksUri());
    $this->assertSame(['RS256'], $plugin->getAllowedSigningAlgorithms());

    // The Windows AAD defaults still include the new settings, which are not
    // written into a client that never configured them.
    $defaults = $plugin->defaultConfiguration();
    $this->assertSame('sub', $defaults['subject_key']);
    $this->assertSame('warn', $defaults['verify_id_token']);
    $this->assertArrayNotHasKey('verify_id_token', $plugin->getConfiguration());
  }

  /**
   * A verification-configured Windows AAD client is stored schema-valid.
   */
  public function testConfiguredClientMatchesSchema(): void {
    $client = $this->createClient('configured', $this->verificationSettings('strict'));

    $plugin = $client->getPlugin();
    $this->assertSame(IdTokenVerificationPolicy::Strict, $plugin->getIdTokenVerificationPolicy());
    $this->assertSame(self::ISSUER, $plugin->getIssuer());
    $this->assertSame(self::JWKS_URI, $plugin->getJwksUri());

    $this->assertConfigSchemaByName('openid_connect.client.configured');
  }

  /**
   * The post update migrates a pre-verification Windows AAD client to "warn".
   */
  public function testPostUpdateMigratesLegacyClient(): void {
    $this->createClient('legacy', ['subject_key' => 'oid']);

    // Strip the new keys through the raw config API, like a config export
    // made before the module update.
    $config = $this->container->get('config.factory')->getEditable('openid_connect.client.legacy');
    $settings = $config->get('settings');
    unset($settings['verify_id_token'], $settings['issuer'], $settings['jwks_uri'], $settings['id_token_signing_algorithms']);
    $config->set('settings', $settings)->save();

    openid_connect_post_update_add_id_token_verification_settings();

    $stored = $this->container->get('config.factory')->get('openid_connect.client.legacy')->get('settings');
    $this->assertSame('warn', $stored['verify_id_token']);
    $this->assertSame('', $stored['issuer']);
    $this->assertSame('', $stored['jwks_uri']);
    $this->assertSame(['RS256'], $stored['id_token_signing_algorithms']);
    // The Windows AAD settings are left untouched.
    $this->assertSame('oid', $stored['subject_key']);

    $this->assertConfigSchemaByName('openid_connect.client.legacy');
  }

  /**
   * The inherited settings form offers and validates the verification fields.
   */
  public function testSettingsForm(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $form_object = $this->container->get('entity_type.manager')->getFormObject('openid_connect_client', 'add');
    $entity = $storage->create(['id' => 'aad_new', 'label' => 'AAD', 'plugin' => 'windows_aad']);
    $form_object->setEntity($entity);
    $form_state = new FormState();
    $form_state->setFormObject($form_object);

    $form = $entity->getPlugin()->buildConfigurationForm([], $form_state);

    // The Windows AAD fields and the verification fields coexist.
    $this->assertArrayHasKey('authorization_endpoint_wa', $form);
    $this->assertArrayHasKey('subject_key', $form);
    $this->assertArrayHasKey('id_token_validation', $form);
    // The group comes after the Windows AAD fields.
    $children = Element::children($form, TRUE);
    $this->assertSame('id_token_validation', end($children));
    $this->assertSame('strict', $form['id_token_validation']['verify_id_token']['#default_value']);
    foreach (['verify_id_token', 'issuer', 'jwks_uri', 'id_token_signing_algorithms'] as $key) {
      $this->assertSame(['settings', $key], $form['id_token_validation'][$key]['#parents']);
    }

    // Strict verification requires the issuer and the JWKS URI...
    $errors = $this->runValidation($entity->getPlugin(), [
      'verify_id_token' => 'strict',
      'issuer' => '',
      'jwks_uri' => '',
    ]);
    $this->assertArrayHasKey('issuer', $errors);
    $this->assertArrayHasKey('jwks_uri', $errors);

    // ...which the Entra ID values satisfy.
    $errors = $this->runValidation($entity->getPlugin(), [
      'verify_id_token' => 'strict',
      'issuer' => self::ISSUER,
      'jwks_uri' => self::JWKS_URI,
    ]);
    $this->assertSame([], $errors);

    // An administrator can still save an unverified client in "warn" mode.
    $errors = $this->runValidation($entity->getPlugin(), ['verify_id_token' => 'warn', 'issuer' => '', 'jwks_uri' => '']);
    $this->assertSame([], $errors);
  }

  /**
   * A genuine Entra ID token passes strict verification.
   *
   * The JWKS keys carry no "alg" member, as Entra ID publishes them.
   */
  public function testStrictValidTokenPassesVerification(): void {
    $this->mockHandler->append($this->jwksResponse());
    $client = $this->createClient('strict_valid', $this->verificationSettings('strict'));

    $this->assertFalse($this->authorize($client, $this->signIdToken($this->providerKey)));

    // The flow was stopped by the missing email, NOT by the verification,
    // and the Windows AAD userinfo alter hook ran on the verified claims.
    $this->assertLogged('No email address provided', TRUE);
    $this->assertLogged('id_token validation failed', FALSE);
    $this->assertCount(0, $this->mockHandler, 'The JWKS was fetched.');
  }

  /**
   * A forged token is denied in strict mode before the claims are used.
   */
  public function testStrictForgedTokenIsDenied(): void {
    $this->mockHandler->append($this->jwksResponse());
    $client = $this->createClient('strict_forged', $this->verificationSettings('strict'));

    $this->assertFalse($this->authorize($client, $this->signIdToken($this->attackerKey, ['sub' => 'victim-sub'])));

    $this->assertLogged('id_token validation failed', TRUE);
    $this->assertLogged('No email address provided', FALSE);
  }

  /**
   * A token issued by another tenant is denied in strict mode.
   */
  public function testStrictOtherTenantTokenIsDenied(): void {
    $this->mockHandler->append($this->jwksResponse());
    $client = $this->createClient('strict_tenant', $this->verificationSettings('strict'));

    $other_tenant = 'https://login.microsoftonline.com/72f988bf-86f1-41af-91ab-2d7cd011db47/v2.0';
    $this->assertFalse($this->authorize($client, $this->signIdToken($this->providerKey, ['iss' => $other_tenant])));

    $this->assertLogged('id_token validation failed', TRUE);
    $this->assertLogged('No email address provided', FALSE);
  }

  /**
   * A Windows AAD client without verification settings still logs users in.
   */
  public function testLegacyClientStillLogsIn(): void {
    // No JWKS is queued: any HTTP request would fail the verification.
    $client = $this->createClient('legacy_login', []);

    $this->assertFalse($this->authorize($client, $this->signIdToken($this->attackerKey)));

    $this->assertLogged('id_token validation failed', FALSE);
    $this->assertLogged('No email address provided', TRUE);
  }

  /**
   * The Windows AAD logout alter hook adds the login hint of the ID token.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3518675
   */
  public function testLogoutAddsLogoutHint(): void {
    $id_token = $this->signIdToken($this->providerKey, ['login_hint' => 'aad-login-hint']);
    $response = $this->logout(['aad_a', 'aad_b'], $id_token, 'aad_b');

    $this->assertStringStartsWith(self::END_SESSION . '?', $response->getTargetUrl());
    parse_str(parse_url($response->getTargetUrl(), PHP_URL_QUERY), $query);
    $this->assertSame($id_token, $query['id_token_hint']);
    $this->assertSame('aad-login-hint', $query['logout_hint']);
  }

  /**
   * Logout works with the Windows AAD hook when the login client is unknown.
   *
   * The Windows AAD hook loads the client from $context['client'] without a
   * NULL check. The hook must not run without a known client.
   *
   * @param string[] $mappedClients
   *   The client IDs the user is mapped to.
   * @param bool $hasIdToken
   *   Whether the session holds an ID token.
   * @param string|null $sessionClient
   *   The client ID recorded in the session, or NULL for none.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3518675
   *
   * @dataProvider providerLogoutUnknownClient
   */
  public function testLogoutUnknownClient(array $mappedClients, bool $hasIdToken, ?string $sessionClient): void {
    $id_token = $hasIdToken ? $this->signIdToken($this->providerKey, ['login_hint' => 'aad-login-hint']) : NULL;
    // Core's logout response applies.
    $this->assertNull($this->logout($mappedClients, $id_token, $sessionClient));
  }

  /**
   * Data provider for testLogoutUnknownClient().
   */
  public static function providerLogoutUnknownClient(): array {
    return [
      'password login, two mappings' => [['aad_a', 'aad_b'], FALSE, NULL],
      'no session client, two mappings' => [['aad_a', 'aad_b'], TRUE, NULL],
      'session client deleted' => [['aad_a'], TRUE, 'deleted_client'],
    ];
  }

  /**
   * Builds the logout response for a user mapped to Windows AAD clients.
   *
   * @param string[] $mappedClients
   *   The client IDs the user is mapped to. Each is created with an end
   *   session endpoint.
   * @param string|null $idToken
   *   The ID token in the session, or NULL for none.
   * @param string|null $sessionClient
   *   The client ID recorded in the session, or NULL for none.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse|null
   *   The logout response, or NULL when core's logout response applies.
   */
  protected function logout(array $mappedClients, ?string $idToken, ?string $sessionClient) {
    $this->config('openid_connect.settings')
      ->set('end_session_enabled', TRUE)
      ->set('redirect_logout', '/bye')
      ->save();

    $account = $this->createUser();
    $this->setCurrentUser($account);
    $authmap = $this->container->get('externalauth.authmap');
    foreach ($mappedClients as $client_id) {
      $this->createClient($client_id, ['end_session_endpoint' => self::END_SESSION]);
      $authmap->save($account, 'openid_connect.' . $client_id, 'remote-' . $client_id);
    }
    $session = $this->container->get('openid_connect.session');
    if ($idToken !== NULL) {
      $session->saveIdToken($idToken);
    }
    if ($sessionClient !== NULL) {
      $session->saveClientName($sessionClient);
    }

    return $this->container->get('Drupal\openid_connect\Service\LogoutService')
      ->getProviderLogoutResponse();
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
   * Builds the JWKS response of the provider key, shaped like Entra ID's.
   *
   * @return \GuzzleHttp\Psr7\Response
   *   The JWKS response.
   */
  protected function jwksResponse(): Response {
    $details = openssl_pkey_get_details(openssl_pkey_get_private($this->providerKey));
    $base64url = fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    // Entra ID publishes its keys without an "alg" member.
    $jwk = [
      'kty' => 'RSA',
      'use' => 'sig',
      'kid' => self::KID,
      'n' => $base64url($details['rsa']['n']),
      'e' => $base64url($details['rsa']['e']),
    ];
    return new Response(200, [], json_encode(['keys' => [$jwk]]));
  }

  /**
   * Signs an Entra ID-style id_token for the test tenant and application.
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
      'iss' => self::ISSUER,
      'aud' => self::CLIENT_ID,
      'sub' => 'entra-pairwise-subject',
      'oid' => '00000000-0000-0000-66f3-3332eca7ea81',
      'tid' => self::TENANT,
      'exp' => time() + 3600,
      'iat' => time() - 10,
      'nbf' => time() - 10,
    ];
    return JWT::encode($claims, $private_pem, 'RS256', self::KID);
  }

  /**
   * Returns the id_token verification settings for the test tenant.
   *
   * @param string $policy
   *   The verification policy.
   *
   * @return array
   *   The settings.
   */
  protected function verificationSettings(string $policy): array {
    return [
      'verify_id_token' => $policy,
      'issuer' => self::ISSUER,
      'jwks_uri' => self::JWKS_URI,
      'id_token_signing_algorithms' => ['RS256'],
    ];
  }

  /**
   * Creates and reloads a Windows AAD client entity.
   *
   * @param string $id
   *   The entity id.
   * @param array $settings
   *   Settings to add to the base Windows AAD settings.
   *
   * @return \Drupal\openid_connect\OpenIDConnectClientEntityInterface
   *   The freshly reloaded client.
   */
  protected function createClient(string $id, array $settings): OpenIDConnectClientEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => $id,
      'label' => $id,
      'plugin' => 'windows_aad',
      'settings' => $settings + [
        'client_id' => self::CLIENT_ID,
        // The Windows AAD client stores a key id, not the secret itself.
        'client_secret' => 'aad_client_secret',
        'authorization_endpoint_wa' => 'https://login.microsoftonline.com/' . self::TENANT . '/oauth2/v2.0/authorize',
        'token_endpoint_wa' => 'https://login.microsoftonline.com/' . self::TENANT . '/oauth2/v2.0/token',
        // No userinfo endpoint: the (verified) id_token claims are the user
        // information, which keeps the flow free of a second HTTP mock.
        'userinfo_endpoint_wa' => '',
        'end_session_endpoint' => '',
        'userinfo_graph_api_wa' => 0,
        'subject_key' => 'sub',
      ],
    ])->save();
    return $storage->loadUnchanged($id);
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
   * Runs the plugin form validation and returns the errors.
   *
   * @param \Drupal\openid_connect\Plugin\OpenIDConnectClientInterface $plugin
   *   The client plugin.
   * @param array $values
   *   The submitted id_token validation values.
   *
   * @return array
   *   Errors keyed by element name.
   */
  protected function runValidation($plugin, array $values): array {
    $form_state = new FormState();
    $form_state->setValues($values);
    $form = [];
    $plugin->validateConfigurationForm($form, $form_state);
    return $form_state->getErrors();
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

}
