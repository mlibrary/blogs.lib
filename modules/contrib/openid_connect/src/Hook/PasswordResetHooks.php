<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\openid_connect\EventSubscriber\PasswordResetBlockedSubscriber;
use Drupal\openid_connect\OpenIDConnect;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Hook implementations for password resets of connected accounts.
 */
final class PasswordResetHooks {

  public function __construct(
    private readonly OpenIDConnect $openIdConnect,
    private readonly RequestStack $requestStack,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * Implements hook_mail_alter().
   *
   * Every password reset request ends in this email, whichever route it came
   * from (the form, the 'user.pass.http' route, or any other), so this is where
   * resets are blocked for accounts without password access. The response stays
   * the same as for any other account, so it does not reveal which accounts
   * exist or are connected.
   *
   * @see \Drupal\openid_connect\EventSubscriber\PasswordResetBlockedSubscriber
   */
  #[Hook('mail_alter')]
  public function mailAlter(array &$message): void {
    if ($message['id'] !== 'user_password_reset' || empty($message['params']['account'])) {
      return;
    }

    $account = $message['params']['account'];
    if ($this->openIdConnect->hasSetPasswordAccess($account)) {
      return;
    }

    $message['send'] = FALSE;
    $this->requestStack->getCurrentRequest()?->attributes->set(PasswordResetBlockedSubscriber::REQUEST_ATTRIBUTE, TRUE);
    $this->loggerFactory->get('openid_connect')->notice('Prevented sending password reset instructions to %name, which is connected to an external authentication system.', [
      '%name' => $account->getAccountName(),
    ]);
  }

}
