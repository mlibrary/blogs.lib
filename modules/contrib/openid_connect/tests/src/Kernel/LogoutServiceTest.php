<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Url;
use Drupal\externalauth\AuthmapInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\Http\EndSessionRedirectResponse;
use Drupal\openid_connect\Service\LogoutService;
use Drupal\Tests\openid_connect\Functional\OpenIdClientTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Tests the logout redirect built by the logout service.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3566112
 *
 * @coversDefaultClass \Drupal\openid_connect\Service\LogoutService
 * @group openid_connect
 */
#[RunTestsInSeparateProcesses]
class LogoutServiceTest extends KernelTestBase {

  use OpenIdClientTestTrait;
  use UserCreationTrait;

  const CLIENT_ID = 'test_client';

  const END_SESSION = 'http://localhost/endsession/' . self::CLIENT_ID;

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
   * Warnings logged to the openid_connect channel.
   *
   * @var string[]
   */
  protected array $warnings = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installConfig(['user', 'openid_connect']);

    $this->createTestClient(self::CLIENT_ID, 'Test client');

    $warnings = &$this->warnings;
    $this->container->get('logger.factory')->addLogger(new class($warnings) extends AbstractLogger {

      /**
       * Constructs the logger.
       */
      public function __construct(protected array &$warnings) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if ($level === RfcLogLevel::WARNING && ($context['channel'] ?? '') === 'openid_connect') {
          $this->warnings[] = (string) $message;
        }
      }

    });
  }

  /**
   * Tests the redirect for each combination of settings and session state.
   *
   * @param bool $endSessionEnabled
   *   The end_session_enabled setting.
   * @param bool $hasIdToken
   *   Whether the session holds an ID token.
   * @param bool $hasEndpoint
   *   Whether the client has an end session endpoint.
   * @param bool $isMapped
   *   Whether the user is mapped to the client.
   * @param string $redirectLogout
   *   The redirect_logout setting.
   * @param string $expected
   *   The literal 'end_session' for the provider endpoint, or the expected
   *   internal path.
   * @param bool $expectWarning
   *   Whether a missing end session endpoint warning is expected.
   *
   * @covers ::getProviderLogoutResponse
   * @dataProvider providerLogoutRedirect
   */
  public function testLogoutRedirect(bool $endSessionEnabled, bool $hasIdToken, bool $hasEndpoint, bool $isMapped, string $redirectLogout, string $expected, bool $expectWarning): void {
    $this->config('openid_connect.settings')
      ->set('end_session_enabled', $endSessionEnabled)
      ->set('redirect_logout', $redirectLogout)
      ->save();

    if (!$hasEndpoint) {
      $client = $this->getTestClient(self::CLIENT_ID);
      $plugin = $client->getPlugin();
      $configuration = $plugin->getConfiguration();
      $configuration['end_session_endpoint'] = '';
      $plugin->setConfiguration($configuration);
      $client->save();
    }

    $account = $this->createUser();
    $this->setCurrentUser($account);
    if ($isMapped) {
      $this->container->get('externalauth.authmap')
        ->save($account, 'openid_connect.' . self::CLIENT_ID, 'remote-user');
    }
    if ($hasIdToken) {
      // A provider login records both the ID token and the client.
      $session = $this->container->get('openid_connect.session');
      $session->saveIdToken('test-id-token');
      $session->saveClientName(self::CLIENT_ID);
    }

    $response = $this->getLogoutResponse();
    $target = parse_url($response->getTargetUrl());

    if ($expected === 'end_session') {
      $this->assertInstanceOf(EndSessionRedirectResponse::class, $response);
      $this->assertStringStartsWith(self::END_SESSION . '?', $response->getTargetUrl());
      parse_str($target['query'], $query);
      $this->assertSame('test-id-token', $query['id_token_hint']);
      if ($redirectLogout === '') {
        $this->assertArrayNotHasKey('post_logout_redirect_uri', $query);
      }
      else {
        $this->assertSame(Url::fromUri('internal:' . $redirectLogout)->setAbsolute()->toString(), $query['post_logout_redirect_uri']);
      }
    }
    else {
      $this->assertNotInstanceOf(EndSessionRedirectResponse::class, $response);
      $this->assertSame(Url::fromUri('internal:' . $expected)->toString(), $target['path']);
    }

    if ($response instanceof CacheableResponseInterface) {
      $this->assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());
    }

    $this->assertCount($expectWarning ? 1 : 0, $this->warnings, implode("\n", $this->warnings));
  }

  /**
   * Tests which client ends the provider session for the session client.
   *
   * @param string[] $mappedClients
   *   The client IDs the user is mapped to.
   * @param string|null $sessionClient
   *   The client ID recorded in the session, or NULL for none.
   * @param string|null $expectedClient
   *   The client whose end session endpoint is expected, or NULL to expect
   *   no response, so core's logout applies.
   * @param bool $expectWarning
   *   Whether an unknown client warning is expected.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3518675
   *
   * @covers ::getProviderLogoutResponse
   * @dataProvider providerSessionClient
   */
  public function testSessionClient(array $mappedClients, ?string $sessionClient, ?string $expectedClient, bool $expectWarning): void {
    $this->config('openid_connect.settings')
      ->set('end_session_enabled', TRUE)
      ->set('redirect_logout', '/bye')
      ->save();
    $this->createTestClient('client_a', 'Client A');
    $this->createTestClient('client_b', 'Client B');

    $account = $this->createUser();
    $this->setCurrentUser($account);
    $authmap = $this->container->get('externalauth.authmap');
    foreach ($mappedClients as $client_id) {
      $authmap->save($account, 'openid_connect.' . $client_id, 'remote-user');
    }
    $session = $this->container->get('openid_connect.session');
    $session->saveIdToken('test-id-token');
    if ($sessionClient !== NULL) {
      $session->saveClientName($sessionClient);
    }

    $response = $this->getLogoutService()->getProviderLogoutResponse();
    if ($expectedClient !== NULL) {
      $this->assertStringStartsWith('http://localhost/endsession/' . $expectedClient . '?', $response->getTargetUrl());
    }
    else {
      // Without a known client, core's logout response applies.
      $this->assertNull($response);
    }
    $this->assertCount($expectWarning ? 1 : 0, $this->warnings, implode("\n", $this->warnings));
    if ($expectWarning) {
      $this->assertStringStartsWith('The client used for the login is unknown.', $this->warnings[0]);
    }
  }

  /**
   * Data provider for testSessionClient().
   */
  public static function providerSessionClient(): array {
    return [
      'session client' => [['client_a', 'client_b'], 'client_b', 'client_b', FALSE],
      // The user disconnected the client after the login.
      'session client not mapped' => [['client_a'], 'client_b', 'client_b', FALSE],
      'session client deleted' => [['client_a'], 'deleted_client', NULL, TRUE],
      // The user disconnected all clients after the login.
      'session client, no mappings' => [[], 'client_a', 'client_a', FALSE],
      'session client deleted, no mappings' => [[], 'deleted_client', NULL, TRUE],
      // Sessions without a recorded client use the only mapped client.
      'no session client, one mapping' => [['client_b'], NULL, 'client_b', FALSE],
      'no session client, two mappings' => [['client_a', 'client_b'], NULL, NULL, TRUE],
      // A session with an ID token but no recorded client, after the user
      // disconnected all clients.
      'no session client, no mappings' => [[], NULL, NULL, TRUE],
    ];
  }

  /**
   * Tests logout of a user mapped only by another externalauth module.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3518675
   *
   * @covers ::getProviderLogoutResponse
   */
  public function testOtherExternalauthProvider(): void {
    $this->config('openid_connect.settings')
      ->set('end_session_enabled', TRUE)
      ->set('redirect_logout', '/bye')
      ->save();

    $account = $this->createUser();
    $this->setCurrentUser($account);
    $this->container->get('externalauth.authmap')
      ->save($account, 'samlauth', 'remote-user');

    $response = $this->getLogoutResponse();
    $this->assertSame(Url::fromUri('internal:/')->toString(), parse_url($response->getTargetUrl())['path']);
  }

  /**
   * Tests logout with an authmap that declares the interface's int type.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3630755
   *
   * @covers ::getProviderLogoutResponse
   */
  public function testLogoutWithStrictAuthmap(): void {
    // A mock keeps the interface signature, getAll(int $uid).
    $authmap = $this->createMock(AuthmapInterface::class);
    $authmap->expects($this->once())
      ->method('getAll')
      ->willReturn([]);
    $this->container->set('externalauth.authmap', $authmap);

    // A user loaded from storage has a numeric string ID, as in a request.
    $account = User::load($this->createUser()->id());
    $this->assertIsString($account->id());
    $this->setCurrentUser($account);

    $response = $this->getLogoutResponse();
    $this->assertSame(Url::fromUri('internal:/')->toString(), parse_url($response->getTargetUrl())['path']);
  }

  /**
   * Tests that the module leaves the logout alone when it has nothing to do.
   *
   * @covers ::getProviderLogoutResponse
   */
  public function testNoProviderLogout(): void {
    // Both settings disabled.
    $this->prepareLogout(FALSE, '', TRUE);
    $this->assertNull($this->getLogoutService()->getProviderLogoutResponse('/node/1'));

    // A local login of a user without a connected account.
    $this->prepareLogout(TRUE, '/bye', FALSE);
    $this->assertNull($this->getLogoutService()->getProviderLogoutResponse('/node/1'));
  }

  /**
   * Tests that the destination is sent to the provider in "state".
   *
   * @covers ::getProviderLogoutResponse
   */
  public function testDestinationInState(): void {
    $this->prepareLogout(TRUE, '/bye', TRUE);
    $query = $this->getEndSessionQuery('/node/1?a=b');
    $this->assertSame(Url::fromUri('internal:/bye')->setAbsolute()->toString(), $query['post_logout_redirect_uri']);
    $this->assertSame('/node/1?a=b', $this->container->get('Drupal\openid_connect\Service\LogoutStateToken')->getDestination($query['state']));

    // No destination, no state.
    $this->assertArrayNotHasKey('state', $this->getEndSessionQuery(NULL));

    // A destination off the site is not sent.
    $this->assertArrayNotHasKey('state', $this->getEndSessionQuery('https://example.com'));

    // A destination that is not valid UTF-8 is not sent, and does not break
    // the logout.
    $this->assertArrayNotHasKey('state', $this->getEndSessionQuery("/node/\xFF"));
  }

  /**
   * Tests that the destination is dropped when the provider cannot return.
   *
   * @covers ::getProviderLogoutResponse
   */
  public function testDestinationWithoutPostLogoutRedirect(): void {
    $this->prepareLogout(TRUE, '', TRUE);
    $query = $this->getEndSessionQuery('/node/1');
    $this->assertArrayNotHasKey('post_logout_redirect_uri', $query);
    $this->assertArrayNotHasKey('state', $query);
  }

  /**
   * Tests that a logout without the provider leaves "destination" to core.
   *
   * @covers ::getProviderLogoutResponse
   */
  public function testDestinationWithoutProvider(): void {
    $this->prepareLogout(FALSE, '/bye', TRUE);
    $response = $this->getLogoutService()->getProviderLogoutResponse('/node/1');
    $this->assertSame(Url::fromUri('internal:/bye')->toString(), $response->getTargetUrl());
  }

  /**
   * Tests the deprecated logout redirect method.
   *
   * @covers ::getLogoutRedirectResponse
   */
  public function testDeprecatedLogoutRedirectResponse(): void {
    // Collect deprecations with an error handler rather than
    // expectDeprecation(), which is deprecated in drupal:11.4.0. Its
    // replacement, expectUserDeprecationMessage(), needs PHPUnit 11, which
    // Drupal 10 does not use. Switch to it once every supported core version
    // runs PHPUnit 11, or remove this test with getLogoutRedirectResponse() in
    // openid_connect:4.0.0. Other deprecations, such as the yaml_parser_class
    // one Drupal 10 raises while rebuilding the container, go to the test
    // runner's handler, so they are still reported.
    $deprecations = [];
    $previous = NULL;
    $previous = set_error_handler(static function (int $level, string $message, string $file = '', int $line = 0) use (&$deprecations, &$previous): bool {
      if (!str_starts_with($message, LogoutService::class . '::')) {
        // Returning FALSE would skip the runner's handler and use PHP's own.
        // PHP falls back only on FALSE; Symfony's handler returns NULL once it
        // has handled the error.
        return $previous !== NULL && $previous($level, $message, $file, $line) !== FALSE;
      }
      $deprecations[] = $message;
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      // Without a provider logout, it falls back to the front page.
      $this->prepareLogout(FALSE, '', TRUE);
      // @phpstan-ignore method.deprecated
      $front = $this->getLogoutService()->getLogoutRedirectResponse();

      $this->prepareLogout(TRUE, '/bye', TRUE);
      // @phpstan-ignore method.deprecated
      $provider = $this->getLogoutService()->getLogoutRedirectResponse();
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame(Url::fromRoute('<front>')->toString(), $front->getTargetUrl());
    $this->assertInstanceOf(EndSessionRedirectResponse::class, $provider);
    $this->assertStringStartsWith(self::END_SESSION . '?', $provider->getTargetUrl());
    $this->assertSame(array_fill(0, 2, LogoutService::class . '::getLogoutRedirectResponse() is deprecated in openid_connect:3.0.0-alpha10 and is removed from openid_connect:4.0.0. Use ::getProviderLogoutResponse() instead. See https://www.drupal.org/node/3635640'), $deprecations);
  }

  /**
   * Returns the logout response, with core's front page redirect as fallback.
   */
  protected function getLogoutResponse(): RedirectResponse {
    return $this->getLogoutService()->getProviderLogoutResponse()
      ?? new RedirectResponse(Url::fromRoute('<front>')->toString());
  }

  /**
   * Sets up a logged in user and the logout settings.
   */
  protected function prepareLogout(bool $endSessionEnabled, string $redirectLogout, bool $isMapped): void {
    $this->config('openid_connect.settings')
      ->set('end_session_enabled', $endSessionEnabled)
      ->set('redirect_logout', $redirectLogout)
      ->save();
    $account = $this->createUser();
    $this->setCurrentUser($account);
    $session = $this->container->get('openid_connect.session');
    $session->retrieveIdToken(TRUE);
    $session->retrieveClientName(TRUE);
    if ($isMapped) {
      $this->container->get('externalauth.authmap')
        ->save($account, 'openid_connect.' . self::CLIENT_ID, 'remote-' . $account->id());
      $session->saveIdToken('test-id-token');
      $session->saveClientName(self::CLIENT_ID);
    }
  }

  /**
   * Returns the query of the end session redirect.
   */
  protected function getEndSessionQuery(?string $destination): array {
    $target = $this->getLogoutService()->getProviderLogoutResponse($destination)->getTargetUrl();
    $this->assertStringStartsWith(self::END_SESSION . '?', $target);
    parse_str(parse_url($target, PHP_URL_QUERY), $query);
    return $query;
  }

  /**
   * Returns the logout service.
   */
  protected function getLogoutService(): LogoutService {
    return $this->container->get(LogoutService::class);
  }

  /**
   * Data provider for testLogoutRedirect().
   */
  public static function providerLogoutRedirect(): array {
    return [
      'provider login' => [TRUE, TRUE, TRUE, TRUE, '', 'end_session', FALSE],
      'provider login with redirect' => [TRUE, TRUE, TRUE, TRUE, '/bye', 'end_session', FALSE],
      'local login' => [TRUE, FALSE, TRUE, TRUE, '', '/', FALSE],
      'local login with redirect' => [TRUE, FALSE, TRUE, TRUE, '/bye', '/bye', FALSE],
      'local login, no endpoint' => [TRUE, FALSE, FALSE, TRUE, '', '/', FALSE],
      'provider login, no endpoint' => [TRUE, TRUE, FALSE, TRUE, '', '/', TRUE],
      'end session disabled' => [FALSE, TRUE, TRUE, TRUE, '/bye', '/bye', FALSE],
      'end session and redirect disabled' => [FALSE, TRUE, TRUE, TRUE, '', '/', FALSE],
      // A user without a provider login or an OpenID Connect mapping. A
      // provider login without a mapping is covered by testSessionClient().
      'unmapped user' => [TRUE, FALSE, TRUE, FALSE, '/bye', '/', FALSE],
    ];
  }

}
