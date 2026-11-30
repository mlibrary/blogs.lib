<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\openid_connect\Hook\LogoutHooks;
use Drupal\openid_connect\Service\LogoutService;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Tests the hook_user_logout() implementation.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3291799
 *
 * @coversDefaultClass \Drupal\openid_connect\Hook\LogoutHooks
 * @group openid_connect
 */
#[RunTestsInSeparateProcesses]
class LogoutHooksTest extends KernelTestBase {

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
   * The mocked logout service.
   */
  protected LogoutService&MockObject $logoutService;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->setCurrentUser($this->createUser());
    $this->logoutService = $this->createMock(LogoutService::class);
    $this->container->set(LogoutService::class, $this->logoutService);
  }

  /**
   * Pushes a request for a route onto the request stack.
   */
  protected function pushRequest(string $route_name, array $query = []): Request {
    $request = Request::create('/', 'GET', $query);
    $request->attributes->set('_route', $route_name);
    $request->attributes->set('_route_object', new Route('/'));
    $request->setSession($this->container->get('session'));
    $this->container->get('request_stack')->push($request);
    return $request;
  }

  /**
   * Tests that core's logout routes store the provider redirect.
   *
   * The service must run once. Twice means the #[LegacyHook] implementation
   * ran next to the attribute-based one.
   *
   * @covers ::userLogout
   * @dataProvider providerLogoutRoutes
   */
  public function testLogoutRoutes(string $route_name): void {
    $response = new TrustedRedirectResponse('https://idp.example.com/logout');
    $this->logoutService->expects($this->once())
      ->method('getProviderLogoutResponse')
      ->with(NULL)
      ->willReturn($response);

    $request = $this->pushRequest($route_name);
    user_logout();

    $this->assertSame($response, $request->attributes->get(LogoutHooks::RESPONSE_ATTRIBUTE));
  }

  /**
   * Data provider for testLogoutRoutes().
   */
  public static function providerLogoutRoutes(): array {
    return [
      'link' => ['user.logout'],
      'confirm form' => ['user.logout.confirm'],
    ];
  }

  /**
   * Tests that the destination of the request is passed to the service.
   *
   * @covers ::userLogout
   */
  public function testDestination(): void {
    $this->logoutService->expects($this->once())
      ->method('getProviderLogoutResponse')
      ->with('/node/1?a=b')
      ->willReturn(NULL);

    $request = $this->pushRequest('user.logout', ['destination' => '/node/1?a=b']);
    user_logout();

    $this->assertFalse($request->attributes->has(LogoutHooks::RESPONSE_ATTRIBUTE));
  }

  /**
   * Tests that other routes that log the user out are left alone.
   *
   * @covers ::userLogout
   * @dataProvider providerOtherRoutes
   */
  public function testOtherRoutes(string $route_name): void {
    $this->logoutService->expects($this->never())
      ->method('getProviderLogoutResponse');

    $request = $this->pushRequest($route_name);
    user_logout();

    $this->assertFalse($request->attributes->has(LogoutHooks::RESPONSE_ATTRIBUTE));
  }

  /**
   * Data provider for testOtherRoutes().
   */
  public static function providerOtherRoutes(): array {
    return [
      'one-time login link' => ['user.reset'],
      'REST logout' => ['user.logout.http'],
      'any page in maintenance mode' => ['entity.user.canonical'],
    ];
  }

}
