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
 * Tests the check of the userinfo "sub" against the id_token "sub".
 *
 * OIDC Core section 5.3.2: when the two differ, the userinfo response must
 * not be used.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/2458443
 *
 * @coversDefaultClass \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
class UserinfoSubjectTest extends KernelTestBase {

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

    // Create uid 1 so test accounts never become the super user.
    $this->createUser([], 'admin');
    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS)
      ->save();

    $this->container->get('state')->set('openid_connect_test_hooks.userinfo_alter', TRUE);
  }

  /**
   * The userinfo response is used only when its "sub" matches.
   *
   * @param mixed $id_token_sub
   *   The "sub" claim of the id_token.
   * @param array $userinfo
   *   The userinfo response, without the email address.
   * @param bool $expected
   *   Whether the login succeeds.
   *
   * @covers ::completeAuthorization
   * @covers ::buildContext
   * @covers ::subjectsMatch
   * @dataProvider providerSubject
   */
  public function testSubject(mixed $id_token_sub, array $userinfo, bool $expected): void {
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], Json::encode($userinfo + ['email' => 'subject@example.com'])),
      ])),
    ]));
    $client = $this->createTestClient('test_client', 'Test Client');

    $result = $this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, [
        'id_token' => $this->idToken(['sub' => $id_token_sub]),
        'access_token' => 'fake_access_token',
      ]);

    $this->assertSame($expected, $result);
    // A response with another "sub" never reaches the hooks.
    $hook_data = $this->container->get('state')->get('openid_connect_test_hooks.userinfo_alter.data');
    $this->assertSame($expected, $hook_data !== NULL);
  }

  /**
   * Data provider for testSubject().
   *
   * @return array
   *   Test cases: id_token "sub", userinfo response, expected result.
   */
  public static function providerSubject(): array {
    return [
      'same sub' => ['subject-1', ['sub' => 'subject-1'], TRUE],
      'no sub in userinfo' => ['subject-1', [], TRUE],
      'integer userinfo sub' => ['12345', ['sub' => 12345], TRUE],
      'other sub' => ['subject-1', ['sub' => 'subject-2'], FALSE],
      'case differs' => ['Subject-1', ['sub' => 'subject-1'], FALSE],
      'numeric strings' => ['1e3', ['sub' => '1000'], FALSE],
      'array sub' => ['subject-1', ['sub' => ['subject-1']], FALSE],
    ];
  }

  /**
   * A "sub" changed by the alter hook is compared strictly.
   *
   * @covers ::completeAuthorization
   * @covers ::buildContext
   */
  public function testSubjectChangedByHook(): void {
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], Json::encode(['email' => 'subject@example.com'])),
      ])),
    ]));
    $this->container->get('state')->set('openid_connect_test_hooks.userinfo_alter.sub', '1000');
    $client = $this->createTestClient('test_client', 'Test Client');

    $result = $this->container->get('openid_connect.openid_connect')
      ->completeAuthorization($client, [
        'id_token' => $this->idToken(['sub' => '1e3']),
        'access_token' => 'fake_access_token',
      ]);

    $this->assertFalse($result);
  }

  /**
   * Builds an unsigned id_token.
   *
   * The test client has no issuer, so the "warn" policy accepts the token
   * without verification.
   *
   * @param array $claims
   *   The claims.
   *
   * @return string
   *   The compact-serialized token.
   */
  protected function idToken(array $claims): string {
    $encode = static fn (array $data): string => rtrim(strtr(base64_encode(Json::encode($data)), '+/', '-_'), '=');
    return $encode(['alg' => 'none']) . '.' . $encode($claims) . '.';
  }

}
