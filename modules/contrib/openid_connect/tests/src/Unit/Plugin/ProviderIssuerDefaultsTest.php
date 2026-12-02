<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit\Plugin;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\openid_connect\OpenIDConnectAutoDiscover;
use Drupal\openid_connect\OpenIDConnectStateTokenInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGoogleClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectOktaClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClientBase;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\ClientInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the issuer and JWKS URI defaults of the Google and Okta clients.
 *
 * @coversDefaultClass \Drupal\openid_connect\Plugin\OpenIDConnectClientBase
 * @group openid_connect
 */
class ProviderIssuerDefaultsTest extends UnitTestCase {

  private const GOOGLE_ISSUER = 'https://accounts.google.com';

  private const GOOGLE_JWKS_URI = 'https://www.googleapis.com/oauth2/v3/certs';

  /**
   * Provides Google settings with the expected issuer and JWKS URI.
   *
   * @return array
   *   Test cases: settings, issuer, JWKS URI.
   */
  public static function googleProvider(): array {
    return [
      'no keys' => [[], self::GOOGLE_ISSUER, self::GOOGLE_JWKS_URI],
      'empty values' => [['issuer' => '', 'jwks_uri' => ' '], self::GOOGLE_ISSUER, self::GOOGLE_JWKS_URI],
      'entered values' => [
        ['issuer' => ' https://idp.example.com ', 'jwks_uri' => 'https://idp.example.com/jwks'],
        'https://idp.example.com',
        'https://idp.example.com/jwks',
      ],
    ];
  }

  /**
   * An empty setting falls back to the Google value. An entered one wins.
   *
   * @covers ::getIssuer
   * @covers ::getJwksUri
   * @covers \Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGoogleClient::getDefaultIssuer
   * @covers \Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGoogleClient::getDefaultJwksUri
   *
   * @dataProvider googleProvider
   */
  #[DataProvider('googleProvider')]
  public function testGoogle(array $settings, string $issuer, string $jwks_uri): void {
    $plugin = $this->createPlugin(OpenIDConnectGoogleClient::class, 'google', $settings);
    $this->assertSame($issuer, $plugin->getIssuer());
    $this->assertSame($jwks_uri, $plugin->getJwksUri());
  }

  /**
   * Provides Okta domains with the expected base URL.
   *
   * @return array
   *   Test cases: Okta domain, base URL or NULL when there is no domain.
   */
  public static function oktaDomainProvider(): array {
    return [
      'domain' => ['example.okta.com', 'https://example.okta.com'],
      'whitespace and trailing slash' => [' example.okta.com/ ', 'https://example.okta.com'],
      'empty' => ['', NULL],
      'whitespace only' => ['   ', NULL],
      'slash only' => ['/', NULL],
      'slash with whitespace' => [' / ', NULL],
    ];
  }

  /**
   * The Okta values and endpoints use the same normalized domain.
   *
   * @covers \Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectOktaClient::getDefaultIssuer
   * @covers \Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectOktaClient::getDefaultJwksUri
   * @covers \Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectOktaClient::getEndpoints
   *
   * @dataProvider oktaDomainProvider
   */
  #[DataProvider('oktaDomainProvider')]
  public function testOktaDomain(string $domain, ?string $base_url): void {
    $plugin = $this->createPlugin(OpenIDConnectOktaClient::class, 'okta', ['okta_domain' => $domain]);
    $this->assertSame($base_url, $plugin->getIssuer());
    $this->assertSame($base_url === NULL ? NULL : $base_url . '/oauth2/v1/keys', $plugin->getJwksUri());
    if ($base_url !== NULL) {
      $this->assertSame($base_url . '/oauth2/v1/token', $plugin->getEndpoints()['token']);
    }
  }

  /**
   * Provides strict submissions with empty issuer and JWKS URI fields.
   *
   * @return array
   *   Test cases: plugin class, plugin id, stored settings, submitted values,
   *   the expected error keys.
   */
  public static function strictValidationProvider(): array {
    $strict = ['verify_id_token' => 'strict', 'issuer' => '', 'jwks_uri' => ''];
    return [
      'google' => [OpenIDConnectGoogleClient::class, 'google', [], $strict, []],
      'okta, domain submitted for an empty stored domain' => [
        OpenIDConnectOktaClient::class,
        'okta',
        ['okta_domain' => ''],
        $strict + ['okta_domain' => 'example.okta.com'],
        [],
      ],
      'okta, stored domain cleared in the submission' => [
        OpenIDConnectOktaClient::class,
        'okta',
        ['okta_domain' => 'example.okta.com'],
        $strict + ['okta_domain' => ''],
        ['issuer', 'jwks_uri'],
      ],
    ];
  }

  /**
   * The strict check falls back to the provider values of the submission.
   *
   * @covers ::validateConfigurationForm
   *
   * @dataProvider strictValidationProvider
   */
  #[DataProvider('strictValidationProvider')]
  public function testStrictValidation(string $class, string $plugin_id, array $settings, array $values, array $expected_errors): void {
    $plugin = $this->createPlugin($class, $plugin_id, $settings);

    $errors = [];
    $form_state = $this->createMock(FormStateInterface::class);
    $form_state->method('getValues')->willReturn($values);
    $form_state->method('setErrorByName')
      ->willReturnCallback(function (string $name) use (&$errors, $form_state): FormStateInterface {
        $errors[] = $name;
        return $form_state;
      });

    $form = [];
    $plugin->validateConfigurationForm($form, $form_state);
    $this->assertSame($expected_errors, $errors);
  }

  /**
   * Creates a client plugin with mocked services.
   *
   * @param class-string<\Drupal\openid_connect\Plugin\OpenIDConnectClientBase> $class
   *   The plugin class.
   * @param string $plugin_id
   *   The plugin id.
   * @param array $settings
   *   The plugin configuration.
   *
   * @return \Drupal\openid_connect\Plugin\OpenIDConnectClientBase
   *   The plugin.
   */
  private function createPlugin(string $class, string $plugin_id, array $settings): OpenIDConnectClientBase {
    $plugin = new $class(
      $settings + ['client_id' => 'c'],
      $plugin_id,
      ['id' => $plugin_id, 'label' => $plugin_id],
      $this->createMock(RequestStack::class),
      $this->createMock(ClientInterface::class),
      $this->createMock(LoggerChannelFactoryInterface::class),
      $this->createMock(TimeInterface::class),
      $this->createMock(KillSwitch::class),
      $this->createMock(LanguageManagerInterface::class),
      $this->createMock(OpenIDConnectStateTokenInterface::class),
      $this->createMock(OpenIDConnectAutoDiscover::class),
    );
    $plugin->setStringTranslation($this->getStringTranslationStub());
    return $plugin;
  }

}
