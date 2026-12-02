<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\OpenIDConnectAutoDiscover;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGenericClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;

/**
 * Tests id_token verification settings discovery on the generic client.
 *
 * The provider metadata document exposes the exact "iss" value and the
 * jwks_uri needed to verify id_tokens; the generic client fills its empty
 * verification settings from it when auto discovery is enabled.
 *
 * @coversDefaultClass \Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGenericClient
 * @group openid_connect
 */
class OpenIDConnectGenericDiscoveryTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installConfig(['user', 'openid_connect']);
  }

  /**
   * Builds a well-formed provider metadata document.
   *
   * @param array $overrides
   *   Keys to add or override; a NULL value removes the key.
   *
   * @return array
   *   The document.
   */
  protected static function buildDocument(array $overrides = []): array {
    $document = array_merge([
      'issuer' => 'https://idp.example.com/realm',
      'authorization_endpoint' => 'https://idp.example.com/oauth2/authorize',
      'token_endpoint' => 'https://idp.example.com/oauth2/token',
      'userinfo_endpoint' => 'https://idp.example.com/oauth2/userinfo',
      'jwks_uri' => 'https://idp.example.com/oauth2/certs',
    ], $overrides);
    return array_filter($document, fn ($value) => $value !== NULL);
  }

  /**
   * Replaces the auto discovery service with a stub serving a fixed document.
   *
   * @param array $document
   *   The provider metadata document the stub returns.
   */
  protected function stubDiscovery(array $document): void {
    $stub = new class ($document) extends OpenIDConnectAutoDiscover {

      // phpcs:ignore Drupal.Commenting.FunctionComment.Missing -- test stub.
      public function __construct(protected array $document) {}

      /**
       * {@inheritdoc}
       */
      public function fetch(string $base_url, string $path = '.well-known/openid-configuration'): array|false {
        return $this->document;
      }

    };
    $this->container->set('openid_connect.autodiscover', $stub);
  }

  /**
   * Creates a generic client and returns its plugin.
   *
   * @param string $id
   *   The entity id.
   * @param array $settings
   *   Extra plugin settings.
   *
   * @return \Drupal\openid_connect\Plugin\OpenIDConnectClientInterface
   *   The generic client plugin.
   */
  protected function createGenericPlugin(string $id, array $settings = []): OpenIDConnectClientInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => $id,
      'label' => $id,
      'plugin' => 'generic',
      'settings' => $settings + ['client_id' => 'client-abc', 'client_secret' => 'secret'],
    ])->save();
    return $storage->loadUnchanged($id)->getPlugin();
  }

  /**
   * Runs the plugin form validation and returns [errors, form_state].
   *
   * @param \Drupal\openid_connect\Plugin\OpenIDConnectClientInterface $plugin
   *   The client plugin.
   * @param array $values
   *   The submitted values.
   *
   * @return array
   *   A two-item array: the form errors and the form state.
   */
  protected function runValidation(OpenIDConnectClientInterface $plugin, array $values): array {
    $form_state = new FormState();
    $form_state->setValues($values);
    $form = [];
    $plugin->validateConfigurationForm($form, $form_state);
    return [$form_state->getErrors(), $form_state];
  }

  /**
   * Empty settings are seeded from the metadata; strict validation passes.
   *
   * @covers ::validateConfigurationForm
   */
  public function testDiscoverySeedsVerificationSettings(): void {
    $this->stubDiscovery(static::buildDocument());
    $plugin = $this->createGenericPlugin('seeded');

    [$errors, $form_state] = $this->runValidation($plugin, [
      'use_well_known' => 1,
      // Discovery needs a trailing slash on a path-based issuer URL; the
      // comparison with the document's issuer ignores it.
      'issuer_url' => 'https://idp.example.com/realm/',
      'verify_id_token' => 'strict',
      'issuer' => '',
      'jwks_uri' => '',
    ]);

    $this->assertSame([], $errors);
    $this->assertSame('https://idp.example.com/realm', $form_state->getValue('issuer'));
    $this->assertSame('https://idp.example.com/oauth2/certs', $form_state->getValue('jwks_uri'));
  }

  /**
   * Values the administrator submitted are never overridden by discovery.
   *
   * @covers ::validateConfigurationForm
   * @covers ::submitConfigurationForm
   */
  public function testDiscoveryDoesNotOverrideSubmittedValues(): void {
    $this->stubDiscovery(static::buildDocument());
    $plugin = $this->createGenericPlugin('manual');

    $values = [
      'use_well_known' => 1,
      'issuer_url' => 'https://manual.example.com',
      'verify_id_token' => 'strict',
      'issuer' => 'https://manual.example.com/issuer',
      'jwks_uri' => 'https://manual.example.com/jwks',
      'scopes' => 'openid email',
    ];

    [$errors, $form_state] = $this->runValidation($plugin, $values);
    $this->assertSame([], $errors);
    $this->assertSame('https://manual.example.com/issuer', $form_state->getValue('issuer'));
    $this->assertSame('https://manual.example.com/jwks', $form_state->getValue('jwks_uri'));

    $form = [];
    $plugin->submitConfigurationForm($form, $form_state);
    $configuration = $plugin->getConfiguration();
    $this->assertSame('https://manual.example.com/issuer', $configuration['issuer']);
    $this->assertSame('https://manual.example.com/jwks', $configuration['jwks_uri']);
  }

  /**
   * Discovered http values are not filled in, so the form still saves.
   *
   * @param string $policy
   *   The verification policy.
   * @param bool $expect_error
   *   Whether the missing issuer and JWKS URI are reported.
   *
   * @covers ::validateConfigurationForm
   * @covers ::submitConfigurationForm
   * @dataProvider providerDiscoveredHttpValues
   */
  public function testDiscoveredHttpValuesAreNotUsed(string $policy, bool $expect_error): void {
    $this->stubDiscovery(static::buildDocument([
      'issuer' => 'http://keycloak:8080/realms/x',
      'jwks_uri' => 'http://keycloak:8080/realms/x/certs',
    ]));
    $plugin = $this->createGenericPlugin('http-' . $policy);
    $values = [
      'use_well_known' => 1,
      'issuer_url' => 'http://keycloak:8080/realms/x',
      'verify_id_token' => $policy,
      'issuer' => '',
      'jwks_uri' => '',
      'scopes' => 'openid email',
    ];

    [$errors, $form_state] = $this->runValidation($plugin, $values);
    $this->assertSame('', $form_state->getValue('issuer'));
    $this->assertSame('', $form_state->getValue('jwks_uri'));
    $this->assertSame($expect_error, isset($errors['issuer']));
    $this->assertSame($expect_error, isset($errors['jwks_uri']));

    $form = [];
    $plugin->submitConfigurationForm($form, $form_state);
    $this->assertNull($plugin->getIssuer());
    $this->assertNull($plugin->getJwksUri());
  }

  /**
   * Data provider for testDiscoveredHttpValuesAreNotUsed().
   *
   * @return array
   *   Test cases: policy, whether the missing values are reported.
   */
  public static function providerDiscoveredHttpValues(): array {
    return [
      'disabled' => ['disabled', FALSE],
      'warn' => ['warn', FALSE],
      'strict' => ['strict', TRUE],
    ];
  }

  /**
   * Submit persists the discovered settings alongside the endpoints.
   *
   * The userinfo_endpoint is optional in the provider metadata. Without it, a
   * saved UserInfo URL is cleared and the claims come from the id_token.
   *
   * @covers ::validateConfigurationForm
   * @covers ::submitConfigurationForm
   * @covers ::autoDiscoverEndpoints
   */
  public function testSubmitPersistsDiscoveredValues(): void {
    $this->stubDiscovery(static::buildDocument());
    $plugin = $this->createGenericPlugin('persisted');

    $form_state = new FormState();
    $form_state->setValues([
      'use_well_known' => 1,
      'issuer_url' => 'https://idp.example.com/realm',
      'issuer' => '',
      'jwks_uri' => '',
      'scopes' => 'openid email',
    ]);
    $form = [];
    $plugin->submitConfigurationForm($form, $form_state);

    $configuration = $plugin->getConfiguration();
    $this->assertSame('https://idp.example.com/realm', $configuration['issuer']);
    $this->assertSame('https://idp.example.com/oauth2/certs', $configuration['jwks_uri']);
    // The pre-existing endpoint persistence is untouched.
    $this->assertSame('https://idp.example.com/oauth2/authorize', $configuration['authorization_endpoint']);
    $this->assertSame('https://idp.example.com/oauth2/token', $configuration['token_endpoint']);
    $this->assertSame('https://idp.example.com/oauth2/userinfo', $configuration['userinfo_endpoint']);
    $this->assertTrue($plugin->usesUserInfo());

    // Discovery results are cached per issuer URL, so use a new one.
    $issuer_url = 'https://idp.example.com/no-userinfo';
    $this->stubDiscovery(static::buildDocument([
      'issuer' => $issuer_url,
      'authorization_endpoint' => 'https://idp.example.com/v2/authorize',
      'token_endpoint' => 'https://idp.example.com/v2/token',
      'userinfo_endpoint' => NULL,
    ]));
    // The discovery service is injected, so rebuild the plugin for the stub.
    $plugin = $this->createGenericPlugin('no_userinfo', $plugin->getConfiguration());
    [$errors, $form_state] = $this->runValidation($plugin, [
      'use_well_known' => 1,
      'issuer_url' => $issuer_url,
      'verify_id_token' => 'strict',
      'issuer' => '',
      'jwks_uri' => '',
      'scopes' => 'openid email',
    ]);
    $this->assertSame([], $errors);

    $plugin->submitConfigurationForm($form, $form_state);
    $configuration = $plugin->getConfiguration();
    $this->assertSame('https://idp.example.com/v2/authorize', $configuration['authorization_endpoint']);
    $this->assertSame('https://idp.example.com/v2/token', $configuration['token_endpoint']);
    $this->assertSame('', $configuration['userinfo_endpoint']);
    $this->assertFalse($plugin->usesUserInfo());
  }

  /**
   * A failed discovery keeps its error and seeds nothing.
   *
   * @covers ::validateConfigurationForm
   */
  public function testFailedDiscoverySeedsNothing(): void {
    // A document without the required endpoints is treated as a failed
    // discovery by the generic client.
    $this->stubDiscovery(static::buildDocument(['token_endpoint' => NULL]));
    $plugin = $this->createGenericPlugin('failed');

    [$errors, $form_state] = $this->runValidation($plugin, [
      'use_well_known' => 1,
      'issuer_url' => 'https://failed.example.com',
      'verify_id_token' => 'warn',
      'issuer' => '',
      'jwks_uri' => '',
    ]);

    $this->assertArrayHasKey('issuer_url', $errors);
    $this->assertSame('', $form_state->getValue('issuer'));
    $this->assertSame('', $form_state->getValue('jwks_uri'));
  }

  /**
   * A discovered issuer that differs from the issuer URL is never used.
   *
   * @covers ::validateConfigurationForm
   * @covers ::submitConfigurationForm
   */
  public function testMismatchedIssuerIsNotUsed(): void {
    $this->stubDiscovery(static::buildDocument(['issuer' => 'https://other.example.com']));
    $plugin = $this->createGenericPlugin('mismatch');
    $values = [
      'use_well_known' => 1,
      'issuer_url' => 'https://idp.example.com/realm',
      'verify_id_token' => 'warn',
      'issuer' => '',
      'jwks_uri' => '',
      'scopes' => 'openid email',
    ];

    // In "warn" mode the form saves, without the discovered values.
    [$errors, $form_state] = $this->runValidation($plugin, $values);
    $this->assertSame([], $errors);
    $this->assertSame('', $form_state->getValue('issuer'));
    $this->assertSame('', $form_state->getValue('jwks_uri'));

    $form = [];
    $plugin->submitConfigurationForm($form, $form_state);
    $configuration = $plugin->getConfiguration();
    $this->assertSame('', $configuration['issuer'] ?? '');
    $this->assertSame('', $configuration['jwks_uri'] ?? '');

    // In "strict" mode the error names the mismatch.
    [$errors] = $this->runValidation($plugin, ['verify_id_token' => 'strict'] + $values);
    $this->assertArrayHasKey('issuer', $errors);
    $this->assertStringContainsString('https://other.example.com', (string) $errors['issuer']);
  }

  /**
   * The form and the status report share one issuer comparison.
   *
   * @covers ::issuerMatchesUrl
   * @dataProvider providerIssuerMatchesUrl
   */
  public function testIssuerMatchesUrl(string $issuer, string $issuer_url, bool $expected): void {
    $this->assertSame($expected, OpenIDConnectGenericClient::issuerMatchesUrl($issuer, $issuer_url));
  }

  /**
   * Data provider for testIssuerMatchesUrl().
   *
   * @return array
   *   Test cases: issuer, issuer URL, expected result.
   */
  public static function providerIssuerMatchesUrl(): array {
    return [
      'identical' => ['https://idp.example.com/realm', 'https://idp.example.com/realm', TRUE],
      'trailing slash' => ['https://idp.example.com/realm', 'https://idp.example.com/realm/', TRUE],
      'whitespace' => [' https://idp.example.com/realm', 'https://idp.example.com/realm ', TRUE],
      'other path' => ['https://idp.example.com/other', 'https://idp.example.com/realm', FALSE],
      'case differs' => ['https://idp.example.com/Realm', 'https://idp.example.com/realm', FALSE],
    ];
  }

}
