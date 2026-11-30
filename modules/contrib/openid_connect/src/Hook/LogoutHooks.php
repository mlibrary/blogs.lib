<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\openid_connect\Service\LogoutService;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Hook implementations for logging out of the provider.
 */
final class LogoutHooks {

  /**
   * The request attribute that holds the logout redirect.
   *
   * @see \Drupal\openid_connect\EventSubscriber\LogoutSubscriber::onResponse()
   */
  public const RESPONSE_ATTRIBUTE = '_openid_connect_logout_response';

  /**
   * The core routes that log the user out.
   *
   * Core also calls user_logout() elsewhere, for example for a one-time login
   * link. Those redirects must stay as they are.
   */
  public const ROUTES = ['user.logout', 'user.logout.confirm'];

  /**
   * Constructs the logout hooks.
   */
  public function __construct(
    protected readonly LogoutService $logoutService,
    protected readonly RouteMatchInterface $routeMatch,
    protected readonly RequestStack $requestStack,
  ) {}

  /**
   * Implements hook_user_logout().
   *
   * The hook runs before the session is destroyed, so the ID token of the
   * session is still available.
   */
  #[Hook('user_logout')]
  public function userLogout(AccountInterface $account): void {
    if (!in_array($this->routeMatch->getRouteName(), self::ROUTES, TRUE)) {
      return;
    }
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL) {
      return;
    }
    $destination = $request->query->get('destination');
    $response = $this->logoutService->getProviderLogoutResponse(is_string($destination) ? $destination : NULL);
    if ($response !== NULL) {
      $request->attributes->set(self::RESPONSE_ATTRIBUTE, $response);
    }
  }

}
