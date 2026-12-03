<?php

namespace Drupal\viewsreference\EventSubscriber;

use Drupal\views\Controller\ViewAjaxController;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Moves Views Reference settings out of the request query string.
 *
 * Keeps them out of the browser URL, pager, table sort and destination links.
 * On other routes, settings from old URLs are dropped; the field provides them.
 *
 * @see \Drupal\views\Controller\ViewAjaxController::ajaxView()
 *
 * @internal
 */
class ViewsReferenceAjaxRequestSubscriber implements EventSubscriberInterface {

  /**
   * The request attribute holding the Views Reference settings.
   */
  public const REQUEST_ATTRIBUTE = '_viewsreference';

  /**
   * Moves the settings from the query to a request attribute.
   *
   * On routes other than views AJAX, the settings are removed and ignored.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The request event.
   */
  public function onRequest(RequestEvent $event): void {
    $request = $event->getRequest();
    if (!$this->isViewsAjaxRequest($request)) {
      $request->query->remove('viewsreference');
      return;
    }

    $settings = [];
    foreach ([$request->query, $request->request] as $parameters) {
      if (!$parameters->has('viewsreference')) {
        continue;
      }
      $value = $parameters->all()['viewsreference'];
      if (is_array($value)) {
        $settings += $value;
      }
      $parameters->remove('viewsreference');
    }

    if ($settings) {
      $request->attributes->set(self::REQUEST_ATTRIBUTE, $settings);
    }
  }

  /**
   * Checks whether the request is handled by the views AJAX controller.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return bool
   *   TRUE for the views AJAX route or a route using a subclass of its
   *   controller.
   */
  protected function isViewsAjaxRequest(Request $request): bool {
    if ($request->attributes->get('_route') === 'views.ajax') {
      return TRUE;
    }
    $controller = $request->attributes->get('_controller');
    if (!is_string($controller) || !str_contains($controller, '::')) {
      return FALSE;
    }
    return is_a(ltrim(strstr($controller, '::', TRUE), '\\'), ViewAjaxController::class, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After the router listener (32) sets the route.
    return [
      KernelEvents::REQUEST => ['onRequest', 30],
    ];
  }

}
