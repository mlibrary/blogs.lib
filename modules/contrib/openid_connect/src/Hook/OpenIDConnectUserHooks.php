<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Session\AccountInterface;
use Drupal\externalauth\AuthmapInterface;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;

/**
 * User hook implementations for OpenID Connect.
 */
class OpenIDConnectUserHooks {

  public function __construct(
    private readonly AuthmapInterface $authmap,
    private readonly UserDataInterface $userData,
  ) {}

  /**
   * Implements hook_user_cancel().
   */
  #[Hook('user_cancel')]
  public function userCancel(array $edit, UserInterface $account, string $method): void {
    $this->authmap->delete((int) $account->id());
  }

  /**
   * Implements hook_user_format_name_alter().
   */
  #[Hook('user_format_name_alter')]
  public function userFormatNameAlter(string &$name, AccountInterface $account): void {
    // Don't alter anonymous users or objects that do not have any user ID. This
    // prevents the user data check below from getting all user data.
    $accountId = $account->id();
    if (empty($account->id())) {
      return;
    }

    // Ensure that usernames are not displayed if they are email addresses, or
    // if they are generated names starting with 'oidc_'.
    $oidc_name = $this->userData->get('openid_connect', $accountId, 'oidc_name');
    if (!empty($oidc_name) && (!str_starts_with($name, 'oidc_')) && (str_contains($name, '@'))) {
      $name = $oidc_name;
    }
  }

}
