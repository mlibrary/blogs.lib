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

/**
 * Tests authorization with integer values where strings are expected.
 *
 * Providers can return JSON numbers for values that the module passes to
 * string parameters. For example, GitHub returns the user id as an integer.
 * The module must convert these values and not throw a TypeError.
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
class NonStringUserinfoTest extends KernelTestBase {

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
   * An integer subject, as GitHub returns it.
   */
  protected const SUB = 4242;

  /**
   * The email address returned by the mocked userinfo endpoint.
   */
  protected const EMAIL = 'non-string@example.com';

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
  }

  /**
   * Tests linking an existing account by email with an integer subject.
   *
   * @covers ::completeAuthorization
   */
  public function testConnectExistingUserWithIntegerSub(): void {
    $this->config('openid_connect.settings')
      ->set('connect_existing_users', TRUE)
      ->save();
    $existing = $this->createUser([], NULL, FALSE, ['mail' => static::EMAIL]);

    $this->mockUserinfo(['sub' => static::SUB, 'email' => static::EMAIL]);
    $client = $this->createTestClient('test_client', 'Test Client');

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, ['access_token' => 'token']));
    $this->assertAuthmapUid((int) $existing->id());
  }

  /**
   * Tests connecting the current user with an integer subject.
   *
   * @covers ::connectCurrentUser
   */
  public function testConnectCurrentUserWithIntegerSub(): void {
    $account = $this->createUser();
    $this->setCurrentUser($account);

    $this->mockUserinfo(['sub' => static::SUB, 'email' => static::EMAIL]);
    $client = $this->createTestClient('test_client', 'Test Client');

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->connectCurrentUser($client, ['access_token' => 'token']));
    $this->assertAuthmapUid((int) $account->id());
  }

  /**
   * Tests that an integer username claim becomes the username.
   *
   * @covers ::generateUsername
   */
  public function testIntegerUsernameClaim(): void {
    $this->mockUserinfo([
      'sub' => 'remote-user',
      'email' => static::EMAIL,
      'preferred_username' => 12345,
    ]);
    $client = $this->createTestClient('test_client', 'Test Client');

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, ['access_token' => 'token']));
    $this->assertSame('12345', $this->container->get('current_user')->getAccountName());
  }

  /**
   * Tests that an integer access token is passed to the userinfo request.
   *
   * @covers ::completeAuthorization
   */
  public function testIntegerAccessToken(): void {
    $this->mockUserinfo(['sub' => 'remote-user', 'email' => static::EMAIL]);
    $client = $this->createTestClient('test_client', 'Test Client');

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, ['access_token' => 98765]));
  }

  /**
   * Replaces the HTTP client with one returning a userinfo response.
   *
   * The plugin's create() pulls the http_client service, so this must run
   * before the client plugin is first instantiated.
   *
   * @param array $userinfo
   *   The userinfo claims to return.
   */
  protected function mockUserinfo(array $userinfo): void {
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], Json::encode($userinfo)),
      ])),
    ]));
  }

  /**
   * Asserts that the integer subject is mapped to the given account.
   *
   * @param int $uid
   *   The expected user ID.
   */
  protected function assertAuthmapUid(int $uid): void {
    $this->assertSame($uid, (int) $this->container->get('externalauth.authmap')
      ->getUid((string) static::SUB, 'openid_connect.test_client'));
  }

}
