<?php

declare(strict_types=1);

namespace Drupal\openid_connect\EventSubscriber;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\openid_connect\Hook\LogoutHooks;
use Drupal\openid_connect\Http\EndSessionRedirectResponse;
use Drupal\openid_connect\Service\LogoutStateToken;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends the logout to the provider and handles the return from it.
 */
final class LogoutSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the logout subscriber.
   */
  public function __construct(
    protected readonly LogoutStateToken $stateToken,
    protected readonly KillSwitch $pageCacheKillSwitch,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // Before routing (32), so the post logout path needs no route, and
      // before the dynamic page cache (27) serves that page.
      KernelEvents::REQUEST => ['onRequest', 33],
      // Before FinishResponseSubscriber::onAllResponds() (16) adds headers,
      // and before RedirectResponseSubscriber (0) applies "destination".
      KernelEvents::RESPONSE => ['onResponse', 17],
    ];
  }

  /**
   * Redirects to the destination that the provider returned in "state".
   */
  public function onRequest(RequestEvent $event): void {
    $request = $event->getRequest();
    if (!$event->isMainRequest() || !$request->isMethodSafe()) {
      return;
    }
    $state = $request->query->get('state');
    if (!is_string($state) || $state === '') {
      return;
    }
    $destination = $this->stateToken->getDestination($state);
    if ($destination === NULL) {
      return;
    }
    // The token can be reused until it expires. The page cache must not keep
    // the redirect longer than that.
    $this->pageCacheKillSwitch->trigger();
    // RedirectResponseSubscriber applies the destination as core does.
    $request->query->set('destination', $destination);
    $event->setResponse(new RedirectResponse($this->getBaseUrl($request)));
  }

  /**
   * Replaces the redirect of core's logout routes.
   *
   * @see \Drupal\openid_connect\Hook\LogoutHooks::userLogout()
   */
  public function onResponse(ResponseEvent $event): void {
    $request = $event->getRequest();
    $response = $request->attributes->get(LogoutHooks::RESPONSE_ATTRIBUTE);
    if (!$event->isMainRequest() || !$response instanceof RedirectResponse || !$event->getResponse() instanceof RedirectResponse) {
      return;
    }
    $request->attributes->remove(LogoutHooks::RESPONSE_ATTRIBUTE);
    $target = $response->getTargetUrl();
    // An alter hook can replace the end session redirect, so redirects off
    // the site count as provider redirects too.
    if ($response instanceof EndSessionRedirectResponse || (UrlHelper::isExternal($target) && !UrlHelper::externalIsLocal($target, $this->getBaseUrl($request)))) {
      // The provider redirect must win over "destination". The destination
      // travels in "state" instead.
      $request->query->remove('destination');
    }
    $event->setResponse($response);
  }

  /**
   * Returns the absolute base URL of the site.
   */
  protected function getBaseUrl(Request $request): string {
    return $request->getSchemeAndHttpHost() . $request->getBasePath() . '/';
  }

}
