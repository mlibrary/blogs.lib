<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\openid_connect\Functional\OpenIdClientTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Tests that hook_openid_connect_post_authorize() receives $context['is_new'].
 *
 * Implementations of hook_openid_connect_post_authorize() need to know whether
 * the account was created during the current authorization. The account has
 * already been saved by then, so $account->isNew() is always FALSE.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3365448
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
class PostAuthorizeIsNewTest extends KernelTestBase {

  use OpenIdClientTestTrait;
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
   * The remote user identifier returned by the mocked userinfo endpoint.
   */
  protected const SUB = 'remote-user-3365448';

  /**
   * The email address returned by the mocked userinfo endpoint.
   */
  protected const EMAIL = 'is-new@example.com';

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

    $this->container->get('state')->set('openid_connect_test_hooks.post_authorize', TRUE);
  }

  /**
   * Tests is_new for a newly created account and a returning account.
   *
   * @covers ::completeAuthorization
   */
  public function testCompleteAuthorizationIsNew(): void {
    $this->mockUserinfoResponses(2);
    $client = $this->createTestClient('test_client', 'Test Client');
    $service = $this->container->get('openid_connect.openid_connect');

    // First login creates the account.
    $this->assertTrue($service->completeAuthorization($client, $this->tokens()));
    // Second login, after logging out, loads the existing account.
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertTrue($service->completeAuthorization($client, $this->tokens()));

    $data = $this->getPostAuthorizeData();
    $this->assertCount(2, $data);
    $this->assertTrue($data[0]['is_new'], 'is_new is TRUE when the account was created during authorization.');
    $this->assertFalse($data[1]['is_new'], 'is_new is FALSE when an existing account logs in.');
    $this->assertSame($data[0]['uid'], $data[1]['uid']);
  }

  /**
   * Tests is_new when an existing account is linked by its email address.
   *
   * @covers ::completeAuthorization
   */
  public function testCompleteAuthorizationConnectExistingUser(): void {
    $this->config('openid_connect.settings')
      ->set('connect_existing_users', TRUE)
      ->save();
    $existing = $this->createUser([], NULL, FALSE, ['mail' => static::EMAIL]);

    $this->mockUserinfoResponses(1);
    $client = $this->createTestClient('test_client', 'Test Client');

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, $this->tokens()));

    $data = $this->getPostAuthorizeData();
    $this->assertCount(1, $data);
    $this->assertSame((int) $existing->id(), $data[0]['uid']);
    $this->assertFalse($data[0]['is_new'], 'is_new is FALSE when an existing account is connected.');
  }

  /**
   * Tests is_new when the current user connects their account.
   *
   * @covers ::connectCurrentUser
   */
  public function testConnectCurrentUserIsNew(): void {
    $account = $this->createUser();
    $this->setCurrentUser($account);

    $this->mockUserinfoResponses(1);
    $client = $this->createTestClient('test_client', 'Test Client');

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->connectCurrentUser($client, $this->tokens()));

    $data = $this->getPostAuthorizeData();
    $this->assertCount(1, $data);
    $this->assertSame((int) $account->id(), $data[0]['uid']);
    $this->assertFalse($data[0]['is_new'], 'is_new is FALSE when the current user connects their account.');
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
    $body = Json::encode(['sub' => static::SUB, 'email' => static::EMAIL]);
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

  /**
   * Returns the data captured by the post authorize test hook.
   *
   * @return array
   *   A list of arrays with 'uid' and 'is_new' keys, one per invocation.
   */
  protected function getPostAuthorizeData(): array {
    return $this->container->get('state')
      ->get('openid_connect_test_hooks.post_authorize.data', []);
  }

}
