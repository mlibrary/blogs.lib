<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\openid_connect\Functional\OpenIdClientTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\openid_connect\Form\OpenIDConnectSettingsForm;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Locks in the documented hook_openid_connect_user_properties_ignore_alter().
 *
 * The test hook runs the example implementation from openid_connect.api.php,
 * so these tests fail if the documented example or the documented behavior
 * stops working.
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
class UserPropertiesIgnoreAlterTest extends KernelTestBase {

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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user', 'openid_connect']);
  }

  /**
   * Turns the documented example implementation on.
   */
  protected function enableDocumentedHook(): void {
    $this->container->get('state')->set('openid_connect_test_hooks.documented_properties_ignore', TRUE);
  }

  /**
   * Builds the authorization context for a client.
   *
   * @param string $plugin_id
   *   The client entity ID, passed as plugin_id.
   * @param array $userinfo
   *   The user information.
   *
   * @return array
   *   The context passed to saveUserinfo().
   */
  protected function authorizationContext(string $plugin_id, array $userinfo = []): array {
    return [
      'tokens' => [],
      'user_data' => [],
      'userinfo' => $userinfo,
      'plugin_id' => $plugin_id,
      'sub' => 'test_subject_123',
    ];
  }

  /**
   * Tests that the hook receives a list of property names, not a keyed array.
   *
   * Existing implementations rely on list functions such as array_diff() and
   * on appending with [], so the shape must not change.
   *
   * @covers ::userPropertiesIgnore
   */
  public function testHookReceivesListOfPropertyNames(): void {
    $this->enableDocumentedHook();
    $state = $this->container->get('state');
    $openid_connect = $this->container->get('openid_connect.openid_connect');

    foreach ([[], $this->authorizationContext('my_client')] as $context) {
      $state->delete('openid_connect_test_hooks.documented_properties_ignore.received');
      $openid_connect->userPropertiesIgnore($context);

      $received = $state->get('openid_connect_test_hooks.documented_properties_ignore.received');
      $this->assertIsArray($received);
      $this->assertTrue(array_is_list($received), 'The hook receives a list.');
      $this->assertContains('name', $received);
      $this->assertArrayNotHasKey('name', $received);
    }
  }

  /**
   * Data provider for testDocumentedExample().
   *
   * @return array<string, array{array, bool}>
   *   The context, and whether 'name' is expected to be ignored.
   */
  public static function documentedExampleProvider(): array {
    return [
      'settings form (empty context)' => [[], FALSE],
      'matching client' => [['plugin_id' => 'my_client'], FALSE],
      'other client' => [['plugin_id' => 'other_client'], TRUE],
    ];
  }

  /**
   * Tests the result of the documented example in each context.
   *
   * @covers ::userPropertiesIgnore
   * @dataProvider documentedExampleProvider
   */
  public function testDocumentedExample(array $context, bool $name_ignored): void {
    $this->enableDocumentedHook();
    $result = $this->container->get('openid_connect.openid_connect')->userPropertiesIgnore($context);

    // Callers check the result with isset(), so it is keyed by property name.
    $this->assertSame($name_ignored, isset($result['name']));
    $this->assertSame('uid', $result['uid'] ?? NULL);
    $this->assertSame('field_internal_notes', $result['field_internal_notes'] ?? NULL, 'An appended property is ignored.');
    $this->assertSame(array_keys($result), array_values($result));
  }

  /**
   * Tests that the username mapping is only offered once 'name' is removed.
   */
  public function testSettingsFormOffersUsernameMapping(): void {
    $form_builder = $this->container->get('form_builder');

    $form = $form_builder->getForm(OpenIDConnectSettingsForm::class);
    $this->assertArrayNotHasKey('name', $form['userinfo_mappings']);

    $this->enableDocumentedHook();
    $form = $form_builder->getForm(OpenIDConnectSettingsForm::class);
    $this->assertArrayHasKey('name', $form['userinfo_mappings']);
  }

  /**
   * Data provider for testUsernameUpdatedOnLogin().
   *
   * @return array<string, array{bool, string, array, string}>
   *   Whether the hook is enabled, the client entity ID, the userinfo
   *   mappings, and the expected username after saving.
   */
  public static function usernameUpdateProvider(): array {
    $mapping = ['name' => 'preferred_username'];
    return [
      'matching client with a mapping' => [TRUE, 'my_client', $mapping, 'remote_name'],
      'matching client without a mapping' => [TRUE, 'my_client', [], 'local_name'],
      'other client with a mapping' => [TRUE, 'other_client', $mapping, 'local_name'],
      'hook not implemented' => [FALSE, 'my_client', $mapping, 'local_name'],
    ];
  }

  /**
   * Tests that a returning user's username follows the mapped claim.
   *
   * This is the scenario from the issue: an admin renamed the account, and
   * the next login should apply the provider value again.
   *
   * @covers ::saveUserinfo
   * @dataProvider usernameUpdateProvider
   */
  public function testUsernameUpdatedOnLogin(bool $hook_enabled, string $plugin_id, array $mappings, string $expected_name): void {
    if ($hook_enabled) {
      $this->enableDocumentedHook();
    }
    $this->config('openid_connect.settings')
      ->set('userinfo_mappings', $mappings)
      ->save();

    $account = User::create(['name' => 'local_name', 'status' => 1]);
    $account->save();

    $result = $this->container->get('openid_connect.openid_connect')->saveUserinfo(
      $account,
      $this->authorizationContext($plugin_id, ['preferred_username' => 'remote_name']),
    );

    $this->assertTrue($result);
    $this->assertSame($expected_name, $this->reload($account)->getAccountName());
  }

  /**
   * Tests that a username used by another account makes the save fail.
   *
   * @covers ::saveUserinfo
   */
  public function testDuplicateUsernameIsNotSaved(): void {
    $this->enableDocumentedHook();
    $this->config('openid_connect.settings')
      ->set('userinfo_mappings', [
        'name' => 'preferred_username',
        'timezone' => 'zoneinfo',
      ])
      ->save();

    User::create(['name' => 'taken_name', 'status' => 1])->save();
    $account = User::create([
      'name' => 'local_name',
      'timezone' => 'UTC',
      'status' => 1,
    ]);
    $account->save();

    $result = $this->container->get('openid_connect.openid_connect')->saveUserinfo(
      $account,
      $this->authorizationContext('my_client', [
        'name' => 'Remote Name',
        'preferred_username' => 'taken_name',
        'zoneinfo' => 'Europe/Oslo',
      ]),
    );

    $this->assertFalse($result);
    $account = $this->reload($account);
    $this->assertSame('local_name', $account->getAccountName());
    $this->assertSame('UTC', $account->getTimeZone(), 'Other mapped properties are not stored.');
  }

  /**
   * Data provider for testUsernameRestoredOnNextLogin().
   *
   * @return array<string, array{bool, string}>
   *   The "Save user claims on every login" setting, and the expected
   *   username after the second login.
   */
  public static function nextLoginProvider(): array {
    return [
      'save user claims on every login' => [TRUE, 'remote_name'],
      'save user claims on account creation only' => [FALSE, 'renamed_by_admin'],
    ];
  }

  /**
   * Tests the issue scenario through the full login flow.
   *
   * The user logs in, an admin renames the account, and the user logs in
   * again with the same client.
   *
   * @covers ::completeAuthorization
   * @dataProvider nextLoginProvider
   */
  public function testUsernameRestoredOnNextLogin(bool $always_save_userinfo, string $expected_name): void {
    // Create uid 1 so the test account never becomes the super user.
    $this->createUser([], 'admin');
    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS)
      ->save();
    $this->config('openid_connect.settings')
      ->set('always_save_userinfo', $always_save_userinfo)
      ->set('userinfo_mappings', ['name' => 'preferred_username'])
      ->save();
    $this->enableDocumentedHook();

    $body = Json::encode([
      'sub' => 'remote-user-3577653',
      'email' => 'next-login@example.com',
      'preferred_username' => 'remote_name',
    ]);
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], $body),
        new Response(200, ['Content-Type' => 'application/json'], $body),
      ])),
    ]));
    $client = $this->createTestClient('my_client', 'My Client');
    $service = $this->container->get('openid_connect.openid_connect');
    $tokens = ['access_token' => 'fake_access_token'];

    $this->assertTrue($service->completeAuthorization($client, $tokens));
    $accounts = $this->container->get('entity_type.manager')->getStorage('user')
      ->loadByProperties(['mail' => 'next-login@example.com']);
    $this->assertCount(1, $accounts);
    $account = reset($accounts);
    $this->assertSame('remote_name', $account->getAccountName());

    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $account->setUsername('renamed_by_admin')->save();

    $this->assertTrue($service->completeAuthorization($client, $tokens));
    $this->assertSame($expected_name, $this->reload($account)->getAccountName());
  }

  /**
   * Tests that an existing account connected by email gets its claims saved.
   *
   * Claims are saved on the first login of an account connected by email,
   * even when "Save user claims on every login" is disabled.
   *
   * @covers ::completeAuthorization
   */
  public function testConnectedAccountUpdatedOnFirstLogin(): void {
    // Create uid 1 so the test account never becomes the super user.
    $this->createUser([], 'admin');
    $this->config('openid_connect.settings')
      ->set('always_save_userinfo', FALSE)
      ->set('connect_existing_users', TRUE)
      ->set('userinfo_mappings', ['name' => 'preferred_username'])
      ->save();
    $this->enableDocumentedHook();

    $account = User::create([
      'name' => 'local_name',
      'mail' => 'connected@example.com',
      'status' => 1,
    ]);
    $account->save();

    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], Json::encode([
          'sub' => 'remote-user-3577653',
          'email' => 'connected@example.com',
          'preferred_username' => 'remote_name',
        ])),
      ])),
    ]));
    $client = $this->createTestClient('my_client', 'My Client');

    $this->assertTrue($this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, ['access_token' => 'fake_access_token']));
    $this->assertSame('remote_name', $this->reload($account)->getAccountName());
  }

  /**
   * Loads a fresh copy of an account from storage.
   */
  protected function reload(UserInterface $account): UserInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache([$account->id()]);
    $reloaded = $storage->load($account->id());
    $this->assertInstanceOf(UserInterface::class, $reloaded);
    return $reloaded;
  }

}
