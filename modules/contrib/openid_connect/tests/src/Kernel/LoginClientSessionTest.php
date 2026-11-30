<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\openid_connect\Functional\OpenIdClientTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the session records the client used for the login.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3518675
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
#[RunTestsInSeparateProcesses]
class LoginClientSessionTest extends KernelTestBase {

  use OpenIdClientTestTrait;
  use UserCreationTrait;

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

    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user', 'openid_connect']);

    // Create uid 1 so test accounts never become the super user.
    $this->createUser([], 'admin');

    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS)
      ->save();
    $this->config('openid_connect.settings')
      ->set('end_session_enabled', TRUE)
      ->save();
  }

  /**
   * Tests the session records the client entity ID, not the plugin ID.
   *
   * @covers ::completeAuthorization
   */
  public function testLoginRecordsClientEntityId(): void {
    $this->mockUserinfoResponses(1);
    $client = $this->createTestClient('client_a', 'Client A');
    $this->assertNotSame($client->id(), $client->getPluginId());

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, $this->tokens()));

    $this->assertSame('client_a', $this->container->get('openid_connect.session')->retrieveClientName());
    $this->assertEndSessionTarget($client->getPlugin()->getEndpoints()['end_session']);
  }

  /**
   * Tests connecting a second client keeps the login client.
   *
   * @covers ::completeAuthorization
   * @covers ::connectCurrentUser
   */
  public function testConnectKeepsLoginClient(): void {
    $this->mockUserinfoResponses(2);
    $client_a = $this->createTestClient('client_a', 'Client A');
    $client_b = $this->createTestClient('client_b', 'Client B');
    $service = $this->container->get('openid_connect.openid_connect');

    $this->assertTrue($service->completeAuthorization($client_a, $this->tokens()));
    $this->assertTrue($service->connectCurrentUser($client_b, $this->tokens()));

    $this->assertSame('client_a', $this->container->get('openid_connect.session')->retrieveClientName());
    $this->assertEndSessionTarget($client_a->getPlugin()->getEndpoints()['end_session']);
  }

  /**
   * Asserts the logout response targets the given end session endpoint.
   *
   * @param string $endpoint
   *   The expected end session endpoint.
   */
  protected function assertEndSessionTarget(string $endpoint): void {
    // The tokens carry no ID token, so seed one as a provider login would.
    $this->container->get('openid_connect.session')->saveIdToken('test-id-token');
    $response = $this->container->get('Drupal\openid_connect\Service\LogoutService')
      ->getProviderLogoutResponse();
    $this->assertStringStartsWith($endpoint . '?', $response->getTargetUrl());
  }

  /**
   * Replaces the HTTP client with one returning valid userinfo responses.
   *
   * The plugin's create() pulls the http_client service, so this must run
   * before the client plugin is first instantiated.
   *
   * @param int $count
   *   The number of userinfo requests to answer.
   */
  protected function mockUserinfoResponses(int $count): void {
    $body = Json::encode(['sub' => 'remote-user-3518675', 'email' => 'client-session@example.com']);
    $responses = array_fill(0, $count, new Response(200, ['Content-Type' => 'application/json'], $body));
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler($responses)),
    ]));
  }

  /**
   * Returns the tokens passed to the authorization methods.
   *
   * @return array
   *   The tokens.
   */
  protected function tokens(): array {
    return ['access_token' => 'fake_access_token'];
  }

}
