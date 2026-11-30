<?php

declare(strict_types=1);

namespace Drupal\openid_connect_test_logout_path\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Symfony\Component\Routing\RouteCollection;

/**
 * Moves the core logout routes, as a site might do.
 */
class RouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection): void {
    $collection->get('user.logout')?->setPath('/logout');
    $collection->get('user.logout.confirm')?->setPath('/logout/confirm');
  }

}
