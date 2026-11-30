<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;

/**
 * Tests OpenIDConnectGenericClient::getEndpoints().
 *
 * A client can be stored without end_session_endpoint, for example by a
 * configuration import that runs after openid_connect_update_8207().
 *
 * @coversDefaultClass \Drupal\openid_connect\Plugin\OpenIDConnectClient\OpenIDConnectGenericClient
 * @group openid_connect
 * @see https://www.drupal.org/project/openid_connect/issues/3585057
 */
class GenericClientEndpointsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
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
    $this->installConfig(['openid_connect', 'system']);
  }

  /**
   * Data provider for testEndSessionEndpoint().
   *
   * @return array<string, array{array<string, string>, string}>
   *   The end session settings to store, and the expected endpoint.
   */
  public static function endSessionEndpointProvider(): array {
    return [
      'key missing from the stored settings' => [
        [],
        '',
      ],
      'key stored empty' => [
        ['end_session_endpoint' => ''],
        '',
      ],
      'key stored with an endpoint' => [
        ['end_session_endpoint' => 'https://example.com/oauth2/logout'],
        'https://example.com/oauth2/logout',
      ],
    ];
  }

  /**
   * Tests the end session endpoint of a generic client.
   *
   * @param array<string, string> $end_session_settings
   *   The end session settings to store with the client.
   * @param string $expected
   *   The expected end session endpoint.
   *
   * @covers ::getEndpoints
   * @dataProvider endSessionEndpointProvider
   */
  public function testEndSessionEndpoint(array $end_session_settings, string $expected): void {
    $client = $this->storeGenericClient($end_session_settings);

    $this->assertSame($expected, $client->getPlugin()->getEndpoints()['end_session']);
  }

  /**
   * Stores a generic client the way a configuration import does.
   *
   * The configuration is written directly, so the client entity and its plugin
   * do not fill in any setting on the way.
   *
   * @param array<string, string> $end_session_settings
   *   The end session settings to store with the client.
   *
   * @return \Drupal\openid_connect\OpenIDConnectClientEntityInterface
   *   The stored client.
   */
  protected function storeGenericClient(array $end_session_settings): OpenIDConnectClientEntityInterface {
    $this->container->get('config.factory')
      ->getEditable('openid_connect.client.legacy')
      ->setData([
        'langcode' => 'en',
        'status' => TRUE,
        'dependencies' => [],
        'id' => 'legacy',
        'label' => 'Legacy',
        'plugin' => 'generic',
        'settings' => [
          'client_id' => 'client_id',
          'client_secret' => 'client_secret',
          'iss_allowed_domains' => '',
          'issuer_url' => '',
          'authorization_endpoint' => 'https://example.com/oauth2/authorize',
          'token_endpoint' => 'https://example.com/oauth2/token',
          'userinfo_endpoint' => 'https://example.com/oauth2/userinfo',
          'scopes' => ['openid', 'email'],
        ] + $end_session_settings,
      ])
      ->save(TRUE);

    $client = $this->container->get('entity_type.manager')
      ->getStorage('openid_connect_client')
      ->load('legacy');
    $this->assertInstanceOf(OpenIDConnectClientEntityInterface::class, $client);

    return $client;
  }

}
