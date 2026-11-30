<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\Plugin\Derivative\OpenIDConnectAddLinks;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectFacebookClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGenericClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGithubClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGoogleClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectLinkedinClient;
use Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectOktaClient;
use Drupal\openid_connect_test\Plugin\OpenIDConnectClient\OpenIDConnectTestDashClient;
use Drupal\openid_connect_test_annotation\Plugin\OpenIDConnectClient\OpenIDConnectTestAnnotationClient;
use Drupal\openid_connect_test_attribute\Plugin\OpenIDConnectClient\OpenIDConnectTestDerivedClient;
use Drupal\openid_connect_test_attribute\Plugin\OpenIDConnectClient\OpenIDConnectTestNoLabelClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests discovery of client plugins defined by attribute and by annotation.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3624522
 *
 * @coversDefaultClass \Drupal\openid_connect\Plugin\OpenIDConnectClientManager
 * @group openid_connect
 */
#[RunTestsInSeparateProcesses]
class ClientPluginDiscoveryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'file',
    'openid_connect',
    'openid_connect_test',
    'system',
    'user',
  ];

  /**
   * Data provider for testAttributeDiscovery().
   *
   * @return array<string, array{string, class-string, string, string}>
   *   The plugin ID, the plugin class, the label, and the provider.
   */
  public static function attributeClientProvider(): array {
    return [
      'facebook' => ['facebook', OpenIDConnectFacebookClient::class, 'Facebook', 'openid_connect'],
      'generic' => ['generic', OpenIDConnectGenericClient::class, 'Generic OAuth 2.0', 'openid_connect'],
      'github' => ['github', OpenIDConnectGithubClient::class, 'GitHub', 'openid_connect'],
      'google' => ['google', OpenIDConnectGoogleClient::class, 'Google', 'openid_connect'],
      'linkedin' => ['linkedin', OpenIDConnectLinkedinClient::class, 'LinkedIn', 'openid_connect'],
      'okta' => ['okta', OpenIDConnectOktaClient::class, 'Okta', 'openid_connect'],
      'dash in the ID' => ['acm-idm', OpenIDConnectTestDashClient::class, 'Test dash client', 'openid_connect_test'],
    ];
  }

  /**
   * Tests that clients defined by the attribute are discovered.
   *
   * @dataProvider attributeClientProvider
   */
  #[DataProvider('attributeClientProvider')]
  public function testAttributeDiscovery(string $plugin_id, string $class, string $label, string $provider): void {
    $manager = $this->container->get('plugin.manager.openid_connect_client');

    $definition = $manager->getDefinition($plugin_id);
    $this->assertSame($class, $definition['class']);
    $this->assertSame($provider, $definition['provider']);
    $this->assertSame($label, (string) $definition['label']);
    $this->assertSame($label, $manager->createInstance($plugin_id)->getLabel());
  }

  /**
   * Tests a client defined without a label.
   *
   * @covers \Drupal\openid_connect\Plugin\OpenIDConnectClientBase::getLabel
   * @covers \Drupal\openid_connect\Plugin\Derivative\OpenIDConnectAddLinks::getDerivativeDefinitions
   */
  public function testOmittedLabel(): void {
    $this->enableModules(['openid_connect_test_attribute']);
    $manager = $this->container->get('plugin.manager.openid_connect_client');

    $definition = $manager->getDefinition('test_no_label');
    $this->assertSame(OpenIDConnectTestNoLabelClient::class, $definition['class']);
    $this->assertNull($definition['label']);
    $this->assertSame('test_no_label', $manager->createInstance('test_no_label')->getLabel());

    $links = (new OpenIDConnectAddLinks($manager))->getDerivativeDefinitions([]);
    $this->assertSame('test_no_label', $links['entity.openid_connect_client.add_form.test_no_label']['title']);
  }

  /**
   * Tests a client defined with a deriver.
   */
  public function testDeriver(): void {
    $this->enableModules(['openid_connect_test_attribute']);
    $manager = $this->container->get('plugin.manager.openid_connect_client');

    $this->assertFalse($manager->hasDefinition('test_derived'));
    foreach (['one' => 'One', 'two' => 'Two'] as $id => $name) {
      $plugin_id = 'test_derived:' . $id;
      $definition = $manager->getDefinition($plugin_id);
      $this->assertSame(OpenIDConnectTestDerivedClient::class, $definition['class']);
      $this->assertSame('Test derived client ' . $name, $manager->createInstance($plugin_id)->getLabel());
    }
  }

  /**
   * Tests that clients defined by the legacy annotation are discovered.
   *
   * Drupal 11.2 and later report annotation use as deprecated.
   *
   * @group legacy
   */
  #[IgnoreDeprecations]
  public function testAnnotationDiscovery(): void {
    $this->enableModules(['openid_connect_test_annotation']);
    $manager = $this->container->get('plugin.manager.openid_connect_client');

    $definition = $manager->getDefinition('test_annotation');
    $this->assertSame(OpenIDConnectTestAnnotationClient::class, $definition['class']);
    $this->assertSame('Test annotation client', (string) $definition['label']);
    $this->assertSame('Test annotation client', $manager->createInstance('test_annotation')->getLabel());

    // Attribute and annotation clients are discovered together.
    $this->assertTrue($manager->hasDefinition('generic'));
  }

}
