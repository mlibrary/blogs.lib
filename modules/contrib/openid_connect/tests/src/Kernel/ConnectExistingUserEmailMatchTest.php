<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\OpenIDConnect;
use Drupal\Tests\openid_connect\Functional\OpenIdClientTestTrait;
use Drupal\user\Entity\User;
use Drupal\user\UserStorageInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests which existing account is connected by its email address.
 *
 * The user storage is mocked to return the accounts that an accent and case
 * insensitive collation, such as MySQL, returns on every database.
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
#[RunTestsInSeparateProcesses]
class ConnectExistingUserEmailMatchTest extends KernelTestBase {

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
  protected string $sub = 'remote-sub';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user', 'openid_connect']);

    $this->config('openid_connect.settings')
      ->set('connect_existing_users', TRUE)
      ->save();

    // Take uid 1 so the existing accounts are regular accounts.
    User::create(['uid' => 1, 'name' => 'admin', 'mail' => 'admin@example.com'])->save();
  }

  /**
   * Tests which existing account, if any, the email claim connects to.
   *
   * @param string[] $emails
   *   The emails of the existing accounts, in creation order.
   * @param string $claim
   *   The email claim returned by the provider.
   * @param int|null $expected
   *   The index in $emails of the account to connect, or NULL for none.
   *
   * @covers ::completeAuthorization
   *
   * @dataProvider providerEmailCandidates
   */
  public function testConnectExistingUser(array $emails, string $claim, ?int $expected): void {
    $accounts = [];
    foreach ($emails as $delta => $email) {
      $account = User::create([
        'name' => 'user' . $delta,
        'mail' => $email,
        'status' => 1,
      ]);
      $account->save();
      $accounts[(int) $account->id()] = $account;
    }
    $this->mockMailLookup($claim, $accounts);
    $accounts = array_values($accounts);

    $this->assertSame($expected !== NULL, $this->completeAuthorization($claim));

    $authmap = $this->container->get('externalauth.authmap');
    foreach ($accounts as $delta => $account) {
      $this->assertSame($delta === $expected ? $this->sub : FALSE, $authmap->get((int) $account->id(), 'openid_connect.test_client'), sprintf('Connection of the %s account.', $account->getEmail()));
    }

    $current_uid = (int) $this->container->get('current_user')->id();
    if ($expected === NULL) {
      $this->assertSame(0, $current_uid);
      $errors = array_map('strval', $this->container->get('messenger')->messagesByType(MessengerInterface::TYPE_ERROR));
      $this->assertSame(['The email address is already taken: ' . $claim], $errors);
    }
    else {
      $this->assertSame((int) $accounts[$expected]->id(), $current_uid);
    }
  }

  /**
   * Provides existing account emails, the email claim, and the expected match.
   */
  public static function providerEmailCandidates(): array {
    return [
      'identical email' => [['person@example.eu'], 'person@example.eu', 0],
      'accented email' => [['person@example.eu'], 'person@exâmple.eu', NULL],
      'ASCII case difference' => [['person@example.eu'], 'PERSON@EXAMPLE.EU', 0],
      'non-ASCII case difference' => [['JOSÉ@example.eu'], 'josé@example.eu', 0],
      'final sigma case difference' => [['οδοσ@example.eu'], 'ΟΔΟΣ@example.eu', 0],
      'final sigma variant' => [['οδοσ@example.eu'], 'οδος@example.eu', 0],
      'capital sharp s' => [['straße@example.eu'], 'STRAẞE@example.eu', 0],
      'sharp s expansion' => [['strasse@example.eu'], 'straße@example.eu', NULL],
      'accented candidate first' => [['person@exâmple.eu', 'person@example.eu'], 'person@example.eu', 1],
      'exact candidate first' => [['person@example.eu', 'person@exâmple.eu'], 'person@example.eu', 0],
      'duplicate exact emails' => [['person@example.eu', 'person@example.eu'], 'person@example.eu', NULL],
      'duplicate case variants' => [['person@example.eu', 'PERSON@EXAMPLE.EU'], 'person@example.eu', NULL],
    ];
  }

  /**
   * Makes the user storage return the given accounts for the email claim.
   *
   * @param string $claim
   *   The email claim returned by the provider.
   * @param \Drupal\user\UserInterface[] $accounts
   *   The accounts to return, keyed by user ID.
   */
  protected function mockMailLookup(string $claim, array $accounts): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $mock = $this->createMock(UserStorageInterface::class);
    $mock->method('create')
      ->willReturnCallback($storage->create(...));
    $mock->method('loadByProperties')
      ->willReturnCallback(fn(array $values): array => $values === ['mail' => $claim] ? $accounts : $storage->loadByProperties($values));

    $service = $this->container->get('openid_connect.openid_connect');
    (new \ReflectionProperty(OpenIDConnect::class, 'userStorage'))->setValue($service, $mock);
  }

  /**
   * Runs completeAuthorization() with the given email claim.
   *
   * @param string $email
   *   The email claim returned by the provider.
   *
   * @return bool
   *   The completeAuthorization() result.
   */
  protected function completeAuthorization(string $email): bool {
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], Json::encode([
          'sub' => $this->sub,
          'email' => $email,
          'email_verified' => TRUE,
        ])),
      ])),
    ]));
    $client = $this->createTestClient('test_client', 'Test Client');

    return $this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, ['access_token' => 'fake_access_token']);
  }

}
