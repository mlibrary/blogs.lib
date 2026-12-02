<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Adds the Force replace access check to core's JSON login route.
 */
final class PasswordLoginRouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    // Set the requirement if the route exists.
    $collection->get('user.login.http')?->setRequirement('_openid_connect_password_login', 'TRUE');
  }

}
