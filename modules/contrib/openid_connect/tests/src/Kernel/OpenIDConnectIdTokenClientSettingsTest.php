<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\IdTokenVerificationPolicy;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Firebase\JWT\JWT;

/**
 * Tests the per-client id_token validation settings on the client base plugin.
 *
 * @coversDefaultClass \Drupal\openid_connect\Plugin\OpenIDConnectClientBase
 * @group openid_connect
 */
class OpenIDConnectIdTokenClientSettingsTest extends KernelTestBase {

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
   * Full settings round-trip through the config entity (also checks schema).
   *
   * @covers ::getIdTokenVerificationPolicy
   * @covers ::getIssuer
   * @covers ::getJwksUri
   * @covers ::getAllowedSigningAlgorithms
   */
  public function testSettingsPersistAndAreExposed(): void {
    $client = $this->createClient('generic', 'full', [
      'client_id' => 'client-abc',
      'client_secret' => 'secret',
      'issuer' => 'https://idp.example.com',
      'jwks_uri' => 'https://idp.example.com/jwks',
      'verify_id_token' => 'warn',
      'id_token_signing_algorithms' => ['RS256', 'ES256'],
    ]);

    $plugin = $client->getPlugin();
    $this->assertTrue($plugin->supportsIdTokenValidation());
    $this->assertSame(IdTokenVerificationPolicy::Warn, $plugin->getIdTokenVerificationPolicy());
    $this->assertSame('https://idp.example.com', $plugin->getIssuer());
    $this->assertSame('https://idp.example.com/jwks', $plugin->getJwksUri());
    $this->assertSame(['RS256', 'ES256'], $plugin->getAllowedSigningAlgorithms());
  }

  /**
   * HMAC and "none" are dropped from a stored algorithm list.
   *
   * @covers ::getAllowedSigningAlgorithms
   */
  public function testStoredHmacAlgorithmsAreIgnored(): void {
    $client = $this->createClient('generic', 'hmac', [
      'client_id' => 'client-abc',
      'client_secret' => 'secret',
      'id_token_signing_algorithms' => ['HS256', 'ES256', 'none'],
    ]);
    $this->assertSame(['ES256'], $client->getPlugin()->getAllowedSigningAlgorithms());

    $client = $this->createClient('generic', 'hmac_only', [
      'client_id' => 'client-abc',
      'client_secret' => 'secret',
      'id_token_signing_algorithms' => ['HS256'],
    ]);
    $this->assertSame(['RS256'], $client->getPlugin()->getAllowedSigningAlgorithms());
  }

  /**
   * A configuration without the policy key falls back to the safe "warn".
   *
   * The key can legitimately be missing at runtime (a pre-verification config
   * export imported after the post update ran, an entity created through the
   * API): the fallback must never be the blocking "strict".
   *
   * @covers ::defaultConfiguration
   * @covers ::getIdTokenVerificationPolicy
   */
  public function testMissingPolicyFallsBackToWarn(): void {
    $client = $this->createClient('generic', 'defaults', [
      'client_id' => 'client-abc',
      'client_secret' => 'secret',
    ]);

    $plugin = $client->getPlugin();
    $this->assertSame(IdTokenVerificationPolicy::Warn, $plugin->getIdTokenVerificationPolicy());
    $this->assertNull($plugin->getIssuer());
    $this->assertNull($plugin->getJwksUri());
    $this->assertSame(['RS256'], $plugin->getAllowedSigningAlgorithms());
  }

  /**
   * The policy select preselects "strict" for new clients only.
   *
   * @covers ::buildConfigurationForm
   */
  public function testPolicyFormDefault(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $form_object = $this->container->get('entity_type.manager')->getFormObject('openid_connect_client', 'add');

    // A client being created gets "strict" preselected, which the form then
    // persists explicitly.
    $new_entity = $storage->create(['id' => 'brand_new', 'label' => 'New', 'plugin' => 'generic']);
    $form_object->setEntity($new_entity);
    $form_state = new FormState();
    $form_state->setFormObject($form_object);
    $form = $new_entity->getPlugin()->buildConfigurationForm([], $form_state);
    $this->assertSame('strict', $form['id_token_validation']['verify_id_token']['#default_value']);

    // An existing client keeps showing its stored (or fallback) policy. The
    // settings mirror a realistically complete stored configuration, as the
    // generic form requires its endpoint and scopes keys.
    $existing = $this->createClient('generic', 'existing_warn', [
      'client_id' => 'client-abc',
      'client_secret' => 'secret',
      'provider_slug' => '',
      'iss_allowed_domains' => '',
      'issuer_url' => '',
      'authorization_endpoint' => 'https://example.com/oauth2/authorize',
      'token_endpoint' => 'https://example.com/oauth2/token',
      'userinfo_endpoint' => 'https://example.com/oauth2/userinfo',
      'end_session_endpoint' => '',
      'scopes' => ['openid', 'email'],
      'verify_id_token' => 'warn',
    ]);
    $form_object->setEntity($existing);
    $form_state = new FormState();
    $form_state->setFormObject($form_object);
    $form = $existing->getPlugin()->buildConfigurationForm([], $form_state);
    $this->assertSame('warn', $form['id_token_validation']['verify_id_token']['#default_value']);

    // Without a provider value, the fields have no placeholder and say they
    // are required for strict verification.
    foreach (['issuer', 'jwks_uri'] as $key) {
      $this->assertNull($form['id_token_validation'][$key]['#placeholder'], $key);
      $this->assertStringContainsString('Required for strict verification.', (string) $form['id_token_validation'][$key]['#description'], $key);
    }

    // Only algorithms the installed firebase/php-jwt can verify are offered.
    $options = array_keys($form['id_token_validation']['id_token_signing_algorithms']['#options']);
    $this->assertContains('RS256', $options);
    $this->assertSame([], array_diff($options, array_keys(JWT::$supported_algs)));
  }

  /**
   * The policy is normalized, and unknown values fall back to "warn".
   *
   * @covers ::getIdTokenVerificationPolicy
   */
  public function testPolicyNormalization(): void {
    $mixed_case = $this->createClient('generic', 'mixed_case', [
      'client_id' => 'c',
      'verify_id_token' => 'Strict',
    ]);
    $this->assertSame(IdTokenVerificationPolicy::Strict, $mixed_case->getPlugin()->getIdTokenVerificationPolicy());

    $unknown = $this->createClient('generic', 'unknown', [
      'client_id' => 'c',
      'verify_id_token' => 'bogus',
    ]);
    $this->assertSame(IdTokenVerificationPolicy::Warn, $unknown->getPlugin()->getIdTokenVerificationPolicy());
  }

  /**
   * OAuth 2.0-only clients do not advertise id_token validation.
   *
   * @covers ::supportsIdTokenValidation
   */
  public function testOauthClientsDoNotSupportValidation(): void {
    $generic = $this->createClient('generic', 'generic-support', ['client_id' => 'c']);
    $facebook = $this->createClient('facebook', 'facebook-support', ['client_id' => 'c']);

    $this->assertTrue($generic->getPlugin()->supportsIdTokenValidation());
    $this->assertFalse($facebook->getPlugin()->supportsIdTokenValidation());
  }

  /**
   * The form rejects http URLs and requires issuer + JWKS URI in strict mode.
   *
   * @covers ::validateConfigurationForm
   */
  public function testFormValidation(): void {
    $plugin = $this->createClient('generic', 'form_test', ['client_id' => 'c'])->getPlugin();

    // Strict with empty issuer / jwks_uri: both are required.
    $errors = $this->runValidation($plugin, [
      'verify_id_token' => 'strict',
      'issuer' => '',
      'jwks_uri' => '',
    ]);
    $this->assertArrayHasKey('issuer', $errors);
    $this->assertArrayHasKey('jwks_uri', $errors);

    // HTTP URLs are rejected even in warn mode.
    $errors = $this->runValidation($plugin, [
      'verify_id_token' => 'warn',
      'issuer' => 'http://idp.example.com',
      'jwks_uri' => 'http://idp.example.com/jwks',
    ]);
    $this->assertArrayHasKey('issuer', $errors);
    $this->assertArrayHasKey('jwks_uri', $errors);

    // Strict with valid https values: no error.
    $errors = $this->runValidation($plugin, [
      'verify_id_token' => 'strict',
      'issuer' => 'https://idp.example.com',
      'jwks_uri' => 'https://idp.example.com/jwks',
    ]);
    $this->assertSame([], $errors);
  }

  /**
   * The provider values are not stored, and the form shows them as hints.
   *
   * The getters and the strict check are covered by the unit test
   * \Drupal\Tests\openid_connect\Unit\Plugin\ProviderIssuerDefaultsTest.
   *
   * @covers ::getIssuer
   * @covers ::getJwksUri
   * @covers ::buildConfigurationForm
   */
  public function testProviderDefaults(): void {
    // A stored configuration without the keys gets the provider values, and
    // nothing is stored. The other keys are the ones the form reads.
    $google = $this->createClient('google', 'google', [
      'client_id' => 'c',
      'client_secret' => 'secret',
      'provider_slug' => '',
      'iss_allowed_domains' => '',
    ]);
    $plugin = $google->getPlugin();
    $defaults = [
      'issuer' => 'https://accounts.google.com',
      'jwks_uri' => 'https://www.googleapis.com/oauth2/v3/certs',
    ];
    $this->assertSame($defaults['issuer'], $plugin->getIssuer());
    $this->assertSame($defaults['jwks_uri'], $plugin->getJwksUri());
    $this->assertArrayNotHasKey('issuer', $google->get('settings'));
    $this->assertArrayNotHasKey('jwks_uri', $google->get('settings'));

    // The form shows the provider values as placeholders, not as values.
    $form_object = $this->container->get('entity_type.manager')->getFormObject('openid_connect_client', 'edit');
    $form_object->setEntity($google);
    $form_state = new FormState();
    $form_state->setFormObject($form_object);
    $form = $plugin->buildConfigurationForm([], $form_state)['id_token_validation'];
    foreach ($defaults as $key => $default) {
      $this->assertSame($default, $form[$key]['#placeholder'], $key);
      $this->assertSame('', $form[$key]['#default_value'], $key);
      $this->assertStringContainsString('Leave empty to use', (string) $form[$key]['#description'], $key);
      $this->assertStringNotContainsString('Required for strict', (string) $form[$key]['#description'], $key);
    }
  }

  /**
   * Builds the plugin form, runs its validation and returns the errors.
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
    // validateConfigurationForm reads only the submitted values (labels are
    // static), so an empty form array is enough here.
    $form = [];
    $plugin->validateConfigurationForm($form, $form_state);
    return $form_state->getErrors();
  }

  /**
   * Creates and reloads an openid_connect_client config entity.
   *
   * @param string $plugin
   *   The client plugin id.
   * @param string $id
   *   The entity id.
   * @param array $settings
   *   The plugin settings.
   *
   * @return \Drupal\openid_connect\OpenIDConnectClientEntityInterface
   *   The freshly reloaded client.
   */
  protected function createClient(string $plugin, string $id, array $settings): OpenIDConnectClientEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => $id,
      'label' => $id,
      'plugin' => $plugin,
      'settings' => $settings,
    ])->save();
    return $storage->loadUnchanged($id);
  }

}
