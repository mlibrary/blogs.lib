<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\externalauth\AuthmapInterface;
use Drupal\openid_connect\Controller\OpenIDConnectRedirectController;
use Drupal\openid_connect\OpenIDConnect;
use Drupal\openid_connect\OpenIDConnectClaims;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\openid_connect\OpenIDConnectSessionInterface;
use Drupal\openid_connect\OpenIDConnectStateTokenInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the OpenID Connect redirect controller.
 *
 * @coversDefaultClass \Drupal\openid_connect\Controller\OpenIDConnectRedirectController
 * @group openid_connect
 */
class OpenIDConnectRedirectControllerTest extends UnitTestCase {

  /**
   * Tests the generic login error is only shown for non-blocked failures.
   *
   * @param bool $success
   *   The completeAuthorization() result.
   * @param bool|null $blocked
   *   The wasAuthorizationAccountBlocked() result, or NULL if it must not be
   *   called.
   * @param bool $expectError
   *   Whether the generic login error is expected.
   *
   * @covers ::authenticate
   * @dataProvider dataProviderForAuthenticateLogin
   */
  public function testAuthenticateLogin(bool $success, ?bool $blocked, bool $expectError): void {
    $tokens = ['access_token' => $this->randomMachineName()];

    $plugin = $this->createMock(OpenIDConnectClientInterface::class);
    $plugin->method('getProviderSlug')
      ->willReturn('test_provider');
    $plugin->expects($this->once())
      ->method('retrieveTokens')
      ->with('abc')
      ->willReturn($tokens);

    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $clientEntity->method('getPlugin')
      ->willReturn($plugin);

    $openIdConnect = $this->createMock(OpenIDConnect::class);
    $openIdConnect->expects($this->once())
      ->method('completeAuthorization')
      ->with($clientEntity, $tokens)
      ->willReturn($success);
    if ($blocked === NULL) {
      $openIdConnect->expects($this->never())
        ->method('wasAuthorizationAccountBlocked');
    }
    else {
      $openIdConnect->expects($this->once())
        ->method('wasAuthorizationAccountBlocked')
        ->willReturn($blocked);
    }

    $requestStack = new RequestStack();
    $requestStack->push(new Request(['code' => 'abc']));

    $session = $this->createLoginSession();

    $messenger = $this->createMock(MessengerInterface::class);
    if ($expectError) {
      $messenger->expects($this->once())
        ->method('addError')
        ->with('Logging in with test_provider could not be completed due to an error.');
    }
    else {
      $messenger->expects($this->never())
        ->method('addError');
    }

    $controller = $this->createController($requestStack, $openIdConnect, $session);
    $controller->setMessenger($messenger);

    $response = $controller->authenticate($clientEntity);

    $this->assertInstanceOf(TrustedRedirectResponse::class, $response);
    $this->assertSame('/user', $response->getTargetUrl());
    $this->assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());
  }

  /**
   * Data provider for testAuthenticateLogin().
   *
   * @return array[]
   *   Test parameters to pass to testAuthenticateLogin().
   */
  public static function dataProviderForAuthenticateLogin(): array {
    return [
      'Successful login' => [TRUE, NULL, FALSE],
      'Failed login on a blocked account' => [FALSE, TRUE, FALSE],
      'Failed login for another reason' => [FALSE, FALSE, TRUE],
    ];
  }

  /**
   * Tests that the callback parameters are read from the query or POST body.
   *
   * Providers send the authorization response in the POST body when the
   * client uses response_mode=form_post.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The callback request.
   * @param string $expectedCode
   *   The authorization code expected to be exchanged for tokens.
   *
   * @covers ::authenticate
   * @dataProvider dataProviderForCallbackParameters
   */
  public function testAuthenticateCallbackParameters(Request $request, string $expectedCode): void {
    $plugin = $this->createMock(OpenIDConnectClientInterface::class);
    $plugin->expects($this->once())
      ->method('retrieveTokens')
      ->with($expectedCode)
      ->willReturn(NULL);

    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $clientEntity->method('getPlugin')
      ->willReturn($plugin);

    $requestStack = new RequestStack();
    $requestStack->push($request);

    $controller = $this->createController($requestStack, $this->createMock(OpenIDConnect::class), $this->createLoginSession());
    $controller->setMessenger($this->createMock(MessengerInterface::class));

    $controller->authenticate($clientEntity);
  }

  /**
   * Data provider for testAuthenticateCallbackParameters().
   *
   * @return array[]
   *   Test parameters to pass to testAuthenticateCallbackParameters().
   */
  public static function dataProviderForCallbackParameters(): array {
    return [
      'Query string' => [Request::create('/callback', 'GET', ['code' => 'from_query']), 'from_query'],
      'POST body' => [Request::create('/callback', 'POST', ['code' => 'from_body']), 'from_body'],
      'Query string takes precedence over the POST body' => [
        Request::create('/callback?code=from_query', 'POST', ['code' => 'from_body']),
        'from_query',
      ],
    ];
  }

  /**
   * Tests that provider errors sent in the POST body are handled.
   *
   * @param string $error
   *   The error code returned by the provider.
   * @param bool $expectWarning
   *   Whether the cancellation warning, rather than an error, is expected.
   *
   * @covers ::authenticate
   * @dataProvider dataProviderForProviderErrors
   */
  public function testAuthenticateProviderError(string $error, bool $expectWarning): void {
    $plugin = $this->createMock(OpenIDConnectClientInterface::class);
    $plugin->method('getProviderSlug')
      ->willReturn('test_provider');
    $plugin->expects($this->never())
      ->method('retrieveTokens');

    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $clientEntity->method('getPlugin')
      ->willReturn($plugin);
    $clientEntity->method('getPluginId')
      ->willReturn('generic');

    $requestStack = new RequestStack();
    $requestStack->push(Request::create('/callback', 'POST', [
      'error' => $error,
      'error_description' => 'Details from the provider.',
    ]));

    $logger = $this->createMock(LoggerInterface::class);
    $messenger = $this->createMock(MessengerInterface::class);
    if ($expectWarning) {
      $messenger->expects($this->once())
        ->method('addWarning')
        ->with('Logging in with test_provider has been canceled.');
      $messenger->expects($this->never())
        ->method('addError');
      $logger->expects($this->never())
        ->method('error');
    }
    else {
      $messenger->expects($this->never())
        ->method('addWarning');
      $messenger->expects($this->once())
        ->method('addError')
        ->with('Could not authenticate with test_provider.');
      $logger->expects($this->once())
        ->method('error')
        ->with('Authorization failed: @error. Details: @details', [
          '@error' => $error,
          '@details' => 'Details from the provider.',
        ]);
    }
    $loggerFactory = $this->createMock(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')
      ->with('openid_connect_generic')
      ->willReturn($logger);

    $controller = $this->createController($requestStack, $this->createMock(OpenIDConnect::class), $this->createLoginSession());
    $controller->setMessenger($messenger);
    $controller->setLoggerFactory($loggerFactory);

    $controller->authenticate($clientEntity);
  }

  /**
   * Data provider for testAuthenticateProviderError().
   *
   * @return array[]
   *   Test parameters to pass to testAuthenticateProviderError().
   */
  public static function dataProviderForProviderErrors(): array {
    return [
      'Cancelled by the user' => ['consent_required', TRUE],
      'Other provider error' => ['invalid_scope', FALSE],
    ];
  }

  /**
   * Tests that the state token is read from the query or POST body.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The callback request.
   * @param bool $allowed
   *   Whether access is expected to be allowed.
   *
   * @covers ::accessAuthenticate
   * @dataProvider dataProviderForAccessAuthenticate
   */
  public function testAccessAuthenticate(Request $request, bool $allowed): void {
    $stateToken = $this->createMock(OpenIDConnectStateTokenInterface::class);
    $stateToken->method('confirm')
      ->willReturnCallback(fn (string $token): bool => $token === 'valid');

    $requestStack = new RequestStack();
    $requestStack->push($request);

    $controller = $this->createController($requestStack, $this->createMock(OpenIDConnect::class), $this->createMock(OpenIDConnectSessionInterface::class), $stateToken);

    $this->assertSame($allowed, $controller->accessAuthenticate()->isAllowed());
  }

  /**
   * Data provider for testAccessAuthenticate().
   *
   * @return array[]
   *   Test parameters to pass to testAccessAuthenticate().
   */
  public static function dataProviderForAccessAuthenticate(): array {
    return [
      'Valid state in the query string' => [Request::create('/callback', 'GET', ['state' => 'valid']), TRUE],
      'Valid state in the POST body' => [Request::create('/callback', 'POST', ['state' => 'valid']), TRUE],
      'Invalid state' => [Request::create('/callback', 'POST', ['state' => 'forged']), FALSE],
      'Missing state' => [Request::create('/callback', 'POST'), FALSE],
    ];
  }

  /**
   * Creates the controller under test.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack holding the callback request.
   * @param \Drupal\openid_connect\OpenIDConnect $openIdConnect
   *   The OpenID Connect service.
   * @param \Drupal\openid_connect\OpenIDConnectSessionInterface $session
   *   The OpenID Connect session service.
   * @param \Drupal\openid_connect\OpenIDConnectStateTokenInterface|null $stateToken
   *   (optional) The state token service.
   *
   * @return \Drupal\openid_connect\Controller\OpenIDConnectRedirectController
   *   The controller.
   */
  protected function createController(RequestStack $requestStack, OpenIDConnect $openIdConnect, OpenIDConnectSessionInterface $session, ?OpenIDConnectStateTokenInterface $stateToken = NULL): OpenIDConnectRedirectController {
    $controller = new OpenIDConnectRedirectController(
      $openIdConnect,
      $stateToken ?? $this->createMock(OpenIDConnectStateTokenInterface::class),
      $requestStack,
      $session,
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(AuthmapInterface::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(ModuleHandlerInterface::class),
      $this->createMock(LanguageManagerInterface::class),
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(OpenIDConnectClaims::class),
    );
    $controller->setStringTranslation($this->getStringTranslationStub());
    return $controller;
  }

  /**
   * Creates a session mock for a login operation that redirects to /user.
   *
   * @return \Drupal\openid_connect\OpenIDConnectSessionInterface&\PHPUnit\Framework\MockObject\MockObject
   *   The session mock.
   */
  protected function createLoginSession(): OpenIDConnectSessionInterface&MockObject {
    $session = $this->createMock(OpenIDConnectSessionInterface::class);
    $session->method('retrieveOp')
      ->willReturn(['op' => 'login']);
    $redirectUrl = $this->createMock(Url::class);
    $redirectUrl->method('toString')
      ->with(TRUE)
      ->willReturn((new GeneratedUrl())->setGeneratedUrl('/user'));
    $session->method('getRedirectLocation')
      ->willReturn($redirectUrl);
    return $session;
  }

}
