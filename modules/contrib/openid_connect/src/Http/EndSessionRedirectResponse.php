<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Http;

use Drupal\Core\Routing\TrustedRedirectResponse;

/**
 * A redirect to the end session endpoint of a provider.
 *
 * The provider can share the origin of the site, so the target URL alone does
 * not show that the redirect ends the provider session.
 *
 * @see \Drupal\openid_connect\EventSubscriber\LogoutSubscriber::onResponse()
 */
final class EndSessionRedirectResponse extends TrustedRedirectResponse {

}
