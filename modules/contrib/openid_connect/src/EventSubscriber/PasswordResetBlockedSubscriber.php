<?php

declare(strict_types=1);

namespace Drupal\openid_connect\EventSubscriber;

use Drupal\Core\Routing\RouteObjectInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Hides blocked password reset requests on the 'user.pass.http' route.
 *
 * The password reset email is cancelled in openid_connect_mail_alter() for
 * accounts without password access. The 'user.pass.http' route treats a
 * cancelled email as a failure and responds with 400, which would reveal that
 * the account exists and is connected. Respond with the same empty 200
 * response core uses for unknown and blocked accounts instead.
 */
final class PasswordResetBlockedSubscriber implements EventSubscriberInterface {

  /**
   * Request attribute set when a password reset email was blocked.
   */
  public const REQUEST_ATTRIBUTE = '_openid_connect_password_reset_blocked';

  /**
   * Replaces the 400 response for a blocked password reset email.
   *
   * @param \Symfony\Component\HttpKernel\Event\ExceptionEvent $event
   *   The exception event.
   */
  public function onException(ExceptionEvent $event): void {
    $request = $event->getRequest();
    if (!$event->getThrowable() instanceof BadRequestHttpException
      || $request->attributes->get(RouteObjectInterface::ROUTE_NAME) !== 'user.pass.http'
      || !$request->attributes->get(self::REQUEST_ATTRIBUTE)) {
      return;
    }

    $event->allowCustomResponseCode();
    $event->setResponse(new Response());
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Run before ExceptionLoggingSubscriber, so the request is not logged as a
    // client error.
    return [KernelEvents::EXCEPTION => ['onException', 60]];
  }

}
