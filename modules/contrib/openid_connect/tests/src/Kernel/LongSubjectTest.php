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
 * Tests a "sub" longer than the 128 characters externalauth can store.
 *
 * OIDC Core allows a "sub" of up to 255 characters. Externalauth rejects an
 * authname over 128 characters before it writes anything. The login must fail
 * without an error page and without writing a user or an authmap row.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3627093
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
class LongSubjectTest extends KernelTestBase {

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
   * The email address returned by the mocked userinfo endpoint.
   */
  protected const EMAIL = 'long-sub@example.com';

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
   * A 129-character "sub" is neither registered nor linked.
   *
   * @param string $scenario
   *   One of "register", "register_approval", "link_by_email" or "connect".
   *
   * @covers ::completeAuthorization
   * @covers ::connectCurrentUser
   * @dataProvider providerRejectsLongSubject
   */
  public function testRejectsLongSubject(string $scenario): void {
    $connect = FALSE;
    switch ($scenario) {
      case 'register_approval':
        $this->config('user.settings')
          ->set('register', UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL)
          ->save();
        break;

      case 'link_by_email':
        $this->config('openid_connect.settings')
          ->set('connect_existing_users', TRUE)
          ->save();
        $this->createUser([], NULL, FALSE, ['mail' => static::EMAIL]);
        break;

      case 'connect':
        $this->setCurrentUser($this->createUser());
        $connect = TRUE;
        break;
    }
    $uids = fn (): array => $this->container->get('entity_type.manager')
      ->getStorage('user')
      ->getQuery()
      ->accessCheck(FALSE)
      ->execute();
    $uids_before = $uids();

    $this->assertFalse($this->authorize(str_repeat('a', 129), $connect));

    $this->assertSame($uids_before, $uids(), 'No user is created.');
    $authmap_rows = $this->container->get('database')->select('authmap')
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->assertSame(0, (int) $authmap_rows, 'No authmap row is written.');
    $this->assertSame([], $this->container->get('state')
      ->get('openid_connect_test_hooks.post_authorize.data', []), 'The post authorize hook is not invoked.');
  }

  /**
   * Data provider for testRejectsLongSubject().
   *
   * @return array
   *   Test cases: the scenario.
   */
  public static function providerRejectsLongSubject(): array {
    return [
      'register' => ['register'],
      'register with administrator approval' => ['register_approval'],
      'link by email' => ['link_by_email'],
      'connect current user' => ['connect'],
    ];
  }

  /**
   * A 128-character "sub" registers and is stored in full.
   *
   * @covers ::completeAuthorization
   */
  public function testRegisterAcceptsMaximumLengthSubject(): void {
    $sub = str_repeat('a', 128);

    $this->assertTrue($this->authorize($sub));

    $accounts = $this->container->get('entity_type.manager')
      ->getStorage('user')
      ->loadByProperties(['mail' => static::EMAIL]);
    $this->assertCount(1, $accounts);
    $this->assertSame($sub, $this->container->get('externalauth.authmap')
      ->get((int) reset($accounts)->id(), 'openid_connect.test_client'));
  }

  /**
   * Logs in or connects with a userinfo response carrying the given "sub".
   *
   * The tokens carry no id_token, so the "sub" comes only from userinfo and
   * the id_token validator's 255-character limit does not apply.
   *
   * @param string $sub
   *   The "sub" claim of the userinfo response.
   * @param bool $connect
   *   TRUE to connect the current user, FALSE to log in.
   *
   * @return bool
   *   The result of the authorization method.
   */
  protected function authorize(string $sub, bool $connect = FALSE): bool {
    // The plugin's create() pulls the http_client service, so set it before
    // the client is created.
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], Json::encode(['sub' => $sub, 'email' => static::EMAIL])),
      ])),
    ]));
    $client = $this->createTestClient('test_client', 'Test Client');
    $service = $this->container->get('openid_connect.openid_connect');
    $tokens = ['access_token' => 'fake_access_token'];

    return $connect
      ? $service->connectCurrentUser($client, $tokens)
      : $service->completeAuthorization($client, $tokens);
  }

}
