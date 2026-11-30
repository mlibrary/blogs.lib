<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Tests provider clients with non-string values in API responses.
 *
 * The clients pass some response values to functions that take strings. With
 * strict types, a value of another type must not cause a TypeError.
 *
 * @group openid_connect
 */
class ProviderNonStringResponseTest extends KernelTestBase {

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
    $this->installConfig(['openid_connect']);
  }

  /**
   * Tests the GitHub updated_at conversion.
   *
   * @dataProvider providerGithubUpdatedAt
   */
  public function testGithubUpdatedAt(int|string $updated_at, int|NULL $expected): void {
    $client = $this->createClient('github', [
      Json::encode([
        'id' => 4242,
        'login' => 'octocat',
        'email' => 'octocat@example.com',
        'updated_at' => $updated_at,
      ]),
    ]);

    $claims = $client->retrieveUserInfo('token');
    $this->assertSame('octocat@example.com', $claims['email']);
    $this->assertSame($expected, $claims['updated_at'] ?? NULL);
  }

  /**
   * Data provider for testGithubUpdatedAt().
   *
   * @return array<string, array{int|string, int|null}>
   *   The updated_at value from GitHub, and the expected claim.
   */
  public static function providerGithubUpdatedAt(): array {
    return [
      'ISO 8601 string' => ['2024-01-02T03:04:05Z', 1704164645],
      'integer' => [1704164645, NULL],
    ];
  }

  /**
   * Tests that LinkedIn returns no email for a non-string email address.
   */
  public function testLinkedinNonStringEmail(): void {
    $client = $this->createClient('linkedin', [
      Json::encode([
        'id' => 'linkedin-id',
        'localizedFirstName' => 'Ada',
        'localizedLastName' => 'Lovelace',
      ]),
      Json::encode([
        'elements' => [
          ['handle~' => ['emailAddress' => 12345]],
        ],
      ]),
    ]);

    $userinfo = $client->retrieveUserInfo('token');
    $this->assertSame('linkedin-id', $userinfo['sub']);
    $this->assertArrayNotHasKey('email', $userinfo);
  }

  /**
   * Creates a client plugin whose HTTP requests get the given responses.
   *
   * @param string $plugin_id
   *   The client plugin ID.
   * @param string[] $bodies
   *   The JSON response bodies, in request order.
   *
   * @return \Drupal\openid_connect\Plugin\OpenIDConnectClientInterface
   *   The client plugin.
   */
  protected function createClient(string $plugin_id, array $bodies): OpenIDConnectClientInterface {
    $responses = array_map(
      static fn (string $body): Response => new Response(200, ['Content-Type' => 'application/json'], $body),
      $bodies,
    );
    // The plugin's create() pulls the http_client service, so this must run
    // before the plugin is first instantiated.
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler($responses)),
    ]));

    $entity = $this->container->get('entity_type.manager')
      ->getStorage('openid_connect_client')
      ->create([
        'id' => $plugin_id,
        'label' => $plugin_id,
        'plugin' => $plugin_id,
        'settings' => [
          'client_id' => 'client-id',
          'client_secret' => 'secret',
        ],
      ]);
    return $entity->getPlugin();
  }

}
