<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Routing\RoutingEvents;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\Routing\PasswordLoginRouteSubscriber;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests that the module leaves core's logout routes alone.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3291799
 *
 * @group openid_connect
 */
#[RunTestsInSeparateProcesses]
class LogoutRoutesTest extends KernelTestBase {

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
    $this->installEntitySchema('user');
    $this->installConfig(['openid_connect', 'system', 'user']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Tests that the route subscriber that altered user.logout is gone.
   */
  public function testRouteSubscriberRemoved(): void {
    $this->assertFalse(class_exists('Drupal\openid_connect\Routing\RouteSubscriber'));

    // The password login subscriber only alters user.login.http.
    $allowed = [PasswordLoginRouteSubscriber::class];
    $listeners = $this->container->get('event_dispatcher')->getListeners(RoutingEvents::ALTER);
    foreach ($listeners as $listener) {
      $class = is_array($listener) && is_object($listener[0]) ? get_class($listener[0]) : '';
      if (!in_array($class, $allowed, TRUE)) {
        $this->assertStringStartsNotWith('Drupal\openid_connect\\', $class);
      }
    }
  }

  /**
   * Tests that core's logout routes keep core's controller and form.
   */
  public function testCoreRoutesUnaltered(): void {
    $route_provider = $this->container->get('router.route_provider');

    $logout = $route_provider->getRouteByName('user.logout');
    $this->assertSame('Drupal\user\Controller\UserController::logout', ltrim($logout->getDefault('_controller'), '\\'));
    $this->assertSame('user.logout.confirm', $logout->getOption('_csrf_confirm_form_route'));

    $confirm = $route_provider->getRouteByName('user.logout.confirm');
    $this->assertSame('Drupal\user\Form\UserLogoutConfirm', ltrim($confirm->getDefault('_form'), '\\'));

    $this->assertEmpty($route_provider->getRoutesByNames(['openid_connect.logout', 'openid_connect.logout.confirm']));
  }

  /**
   * Tests that no module route shadows core's logout paths.
   */
  public function testCoreRoutesMatchFirst(): void {
    $route_provider = $this->container->get('router.route_provider');
    foreach (['/user/logout' => 'user.logout', '/user/logout/confirm' => 'user.logout.confirm'] as $path => $route_name) {
      $names = array_keys($route_provider->getRouteCollectionForRequest(Request::create($path))->all());
      $this->assertSame($route_name, $names[0], $path);
      foreach ($names as $name) {
        $this->assertStringStartsNotWith('openid_connect.', $name, $path);
      }
    }
  }

  /**
   * Tests that anonymous visitors of the logout pages go to the front page.
   *
   * @see \Drupal\user\EventSubscriber\AccessDeniedSubscriber::on403()
   */
  public function testAnonymousLogoutRedirect(): void {
    $front = Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString();
    foreach (['/user/logout', '/user/logout/confirm'] as $path) {
      $response = $this->container->get('http_kernel')->handle(Request::create($path));
      $this->assertSame(302, $response->getStatusCode(), $path);
      $this->assertSame($front, $response->headers->get('Location'), $path);
    }
  }

}
