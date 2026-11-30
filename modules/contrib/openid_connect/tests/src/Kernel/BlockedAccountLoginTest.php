<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\openid_connect\Functional\OpenIdClientTestTrait;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the messages shown when logging in with a blocked account.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3390668
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
#[RunTestsInSeparateProcesses]
class BlockedAccountLoginTest extends KernelTestBase {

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
   * The sub claim returned by the provider.
   *
   * @var string
   */
  protected string $sub = 'remote-user-123';

  /**
   * The email claim returned by the provider.
   *
   * @var string
   */
  protected string $email = 'blocked@example.com';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user', 'openid_connect']);

    // The userinfo endpoint returns the sub and email claims.
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], Json::encode([
          'sub' => $this->sub,
          'email' => $this->email,
        ])),
      ])),
    ]));
  }

  /**
   * Tests a new account pending administrator approval.
   *
   * @covers ::completeAuthorization
   * @covers ::wasAuthorizationAccountBlocked
   */
  public function testNewAccountPendingApproval(): void {
    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL)
      ->save();

    $openIdConnect = $this->container->get('openid_connect.openid_connect');
    $this->assertFalse($this->completeAuthorization());

    $accounts = $this->container->get('entity_type.manager')
      ->getStorage('user')
      ->loadByProperties(['mail' => $this->email]);
    $this->assertCount(1, $accounts);
    $this->assertTrue(reset($accounts)->isBlocked());

    // Only the pending approval message is shown, not the blocked account
    // error.
    $this->assertSame([
      'Thank you for applying for an account. Your account is currently pending approval by the site administrator.',
    ], $this->getMessages(MessengerInterface::TYPE_STATUS));
    $this->assertSame([], $this->getMessages(MessengerInterface::TYPE_ERROR));

    $this->assertTrue($openIdConnect->wasAuthorizationAccountBlocked());
  }

  /**
   * Tests an existing blocked account that is mapped to the sub.
   *
   * @covers ::completeAuthorization
   * @covers ::wasAuthorizationAccountBlocked
   */
  public function testExistingMappedBlockedAccount(): void {
    $account = $this->createBlockedAccount();
    $this->container->get('externalauth.authmap')
      ->save($account, 'openid_connect.test_client', $this->sub);

    $this->assertBlockedAccountError($account);
  }

  /**
   * Tests an existing blocked account that is linked by its email address.
   *
   * @covers ::completeAuthorization
   * @covers ::wasAuthorizationAccountBlocked
   */
  public function testExistingEmailLinkedBlockedAccount(): void {
    $this->config('openid_connect.settings')
      ->set('connect_existing_users', TRUE)
      ->save();
    $account = $this->createBlockedAccount();

    $this->assertBlockedAccountError($account);
  }

  /**
   * Asserts the login fails with only the blocked account error.
   *
   * @param \Drupal\user\UserInterface $account
   *   The blocked account.
   */
  protected function assertBlockedAccountError(UserInterface $account): void {
    $this->assertFalse($this->completeAuthorization());

    $this->assertSame([
      'The username <em class="placeholder">' . $account->getAccountName() . '</em> has not been activated or is blocked.',
    ], $this->getMessages(MessengerInterface::TYPE_ERROR));
    $this->assertSame([], $this->getMessages(MessengerInterface::TYPE_STATUS));

    $this->assertTrue($this->container->get('openid_connect.openid_connect')->wasAuthorizationAccountBlocked());
  }

  /**
   * Runs completeAuthorization() for the test client.
   *
   * @return bool
   *   The completeAuthorization() result.
   */
  protected function completeAuthorization(): bool {
    $client = $this->createTestClient('test_client', 'Test Client');

    return $this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, ['access_token' => 'fake_access_token']);
  }

  /**
   * Creates a blocked account with the email address of the remote user.
   *
   * @return \Drupal\user\UserInterface
   *   The blocked account.
   */
  protected function createBlockedAccount(): UserInterface {
    $account = User::create([
      'name' => 'blocked_user',
      'mail' => $this->email,
      'status' => 0,
    ]);
    $account->save();

    return $account;
  }

  /**
   * Gets the messages of a type as strings.
   *
   * @param string $type
   *   The message type.
   *
   * @return string[]
   *   The messages.
   */
  protected function getMessages(string $type): array {
    return array_map(strval(...), $this->container->get('messenger')->messagesByType($type));
  }

}
