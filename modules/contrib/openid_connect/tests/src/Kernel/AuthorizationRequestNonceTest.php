<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;
use Drupal\Tests\openid_connect\Functional\OpenIdClientTestTrait;

/**
 * Tests the nonce of the authorization request.
 *
 * @coversDefaultClass \Drupal\openid_connect\Plugin\OpenIDConnectClientBase
 * @group openid_connect
 */
class AuthorizationRequestNonceTest extends KernelTestBase {

  use OpenIdClientTestTrait;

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
   * Creates a generic client and returns its plugin.
   *
   * @return \Drupal\openid_connect\Plugin\OpenIDConnectClientInterface
   *   The client plugin.
   */
  protected function genericPlugin(): OpenIDConnectClientInterface {
    $plugin = $this->createTestClient('generic', 'Generic')->getPlugin();
    // The test client of the trait has no client id.
    $plugin->setConfiguration(['client_id' => 'generic-client-id']);
    return $plugin;
  }

  /**
   * Returns the query of the authorization request sent by a client.
   *
   * @param \Drupal\openid_connect\Plugin\OpenIDConnectClientInterface $plugin
   *   The client plugin.
   * @param array $additional_params
   *   Additional query parameters passed to authorize().
   *
   * @return array
   *   The query parameters.
   */
  protected function authorizationQuery(OpenIDConnectClientInterface $plugin, array $additional_params = []): array {
    $location = $plugin->authorize('openid email', $additional_params)->getTargetUrl();
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    return $query;
  }

  /**
   * An OpenID Connect client sends a new nonce and stores it in the session.
   *
   * @covers ::authorize
   * @covers ::getUrlOptions
   */
  public function testOpenIdConnectClientSendsNonce(): void {
    $plugin = $this->genericPlugin();
    $session = $this->container->get('openid_connect.session');

    $first = $this->authorizationQuery($plugin);
    $this->assertNotEmpty($first['nonce']);
    $this->assertSame($first['nonce'], $session->retrieveNonce(FALSE));

    $second = $this->authorizationQuery($plugin);
    $this->assertNotSame($first['nonce'], $second['nonce']);
    $this->assertSame($second['nonce'], $session->retrieveNonce(FALSE));
  }

  /**
   * An additional nonce parameter does not replace the stored nonce.
   *
   * @covers ::authorize
   */
  public function testAdditionalNonceIsIgnored(): void {
    $plugin = $this->genericPlugin();

    $query = $this->authorizationQuery($plugin, [
      'nonce' => 'caller-nonce',
      'login_hint' => 'user@example.com',
    ]);

    $this->assertNotSame('caller-nonce', $query['nonce']);
    $this->assertSame($query['nonce'], $this->container->get('openid_connect.session')->retrieveNonce(FALSE));
    $this->assertSame('user@example.com', $query['login_hint']);
  }

  /**
   * An OAuth 2.0 client sends no nonce and drops the nonce of an earlier flow.
   *
   * @covers ::getUrlOptions
   */
  public function testOauthClientSendsNoNonce(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => 'github',
      'label' => 'GitHub',
      'plugin' => 'github',
      'settings' => ['client_id' => 'github-client-id', 'client_secret' => 'secret'],
    ])->save();
    $session = $this->container->get('openid_connect.session');
    $session->saveNonce('abandoned-flow-nonce');

    $this->assertArrayNotHasKey('nonce', $this->authorizationQuery($storage->load('github')->getPlugin()));
    $this->assertNull($session->retrieveNonce(FALSE));
  }

}
