<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\Access\AccessInterface;

/**
 * Denies core's JSON password login when Force replace is selected.
 */
final class PasswordLoginAccessCheck implements AccessInterface {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Checks access to the password login route.
   */
  public function access(): AccessResultInterface {
    $config = $this->configFactory->get('openid_connect.settings');
    // Route requirements are ANDed, so neutral would deny the route.
    $result = AccessResult::allowed();
    if ($config->get('user_login_display') === 'force_replace') {
      $result = AccessResult::forbidden("Password login is disabled by the OpenID Connect 'Force replace' setting.");
    }
    return $result->addCacheableDependency($config);
  }

}
