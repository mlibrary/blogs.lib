<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\externalauth\AuthmapInterface;
use Drupal\openid_connect\Http\EndSessionRedirectResponse;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\openid_connect\OpenIDConnectSessionInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Handle custom logouts with OpenID Connect.
 */
class LogoutService {

  use StringTranslationTrait;

  /**
   * Construct a logout service class.
   */
  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly AuthmapInterface $authmap,
    protected readonly AccountProxyInterface $currentUser,
    protected readonly ModuleHandlerInterface $moduleHandler,
    protected readonly LanguageManagerInterface $languageManager,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    protected readonly OpenIDConnectSessionInterface $session,
    protected readonly LoggerChannelFactoryInterface $loggerChannelFactory,
    protected readonly LogoutStateToken $stateToken,
  ) {
  }

  /**
   * Get the redirect response to be used when a member logs out.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse
   *   The redirect to the provider and/or the internal redirect.
   *
   * @deprecated in openid_connect:3.0.0-alpha10 and is removed from
   *   openid_connect:4.0.0. Use
   *   \Drupal\openid_connect\Service\LogoutService::getProviderLogoutResponse()
   *   instead. It returns NULL when core's logout response applies.
   *
   * @see https://www.drupal.org/node/3635640
   */
  public function getLogoutRedirectResponse(): RedirectResponse {
    @trigger_error(__METHOD__ . '() is deprecated in openid_connect:3.0.0-alpha10 and is removed from openid_connect:4.0.0. Use ::getProviderLogoutResponse() instead. See https://www.drupal.org/node/3635640', E_USER_DEPRECATED);
    return $this->getProviderLogoutResponse() ?? $this->getDefaultResponse();
  }

  /**
   * Get the logout redirect for a user connected to a provider.
   *
   * Call this before the session is destroyed: it needs the current user and
   * the ID token of the session.
   *
   * @param string|null $destination
   *   The "destination" query parameter of the logout request, if any. When
   *   the provider is asked to redirect back, the destination is sent along
   *   in the "state" parameter.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse|null
   *   The redirect, or NULL if the module does not change the logout.
   */
  public function getProviderLogoutResponse(?string $destination = NULL): ?RedirectResponse {
    if (
      !$this->isEndSessionEnabled() &&
      !$this->isLogoutRedirectEnabled()
    ) {
      return NULL;
    }

    // A provider login records its client and ID token in the session.
    // Sessions that started before the client was recorded hold only the ID
    // token. The session remains after the user disconnected the client.
    // Other users need an OpenID Connect mapping.
    if (
      $this->session->retrieveClientName() === NULL &&
      empty($this->session->retrieveIdToken()) &&
      !$this->hasMappedUsers()
    ) {
      return NULL;
    }

    // Get the openid connect client used for the login. This is NULL when it
    // is unknown: the client was deleted, or the session did not record it and
    // the user is not mapped to exactly one client. Leave the logout to core.
    // The alter hook does not run, because its implementations load the
    // client from the context.
    $provider = $this->getLoginProvider();
    if ($provider === NULL) {
      if ($this->isEndSessionEnabled() && !empty($this->session->retrieveIdToken())) {
        $this->loggerChannelFactory->get('openid_connect')->warning(
          'The client used for the login is unknown. Drupal session was expired, but the session at the identity provider remains.'
        );
      }
      return NULL;
    }

    $logoutRedirectUrl = $this->getLogoutRedirectUrl();
    // No ID token means the user logged in with a local password. There is
    // no provider session to end, and providers may reject the request
    // without an id_token_hint.
    $idToken = $this->session->retrieveIdToken();

    // Default the response to the home page.
    $response = new TrustedRedirectResponse($this->getDefaultResponse()->getTargetUrl());

    // If the logout redirect is enabled, set the default redirect.
    if ($this->isLogoutRedirectEnabled()) {
      $generatedUrl = $logoutRedirectUrl->toString(TRUE);
      $response->setTrustedTargetUrl($generatedUrl->getGeneratedUrl());
      $response->addCacheableDependency($generatedUrl);
    }

    // End the provider session only after a provider login.
    if ($this->isEndSessionEnabled() && !empty($idToken)) {
      if ($this->providerHasEndSessionEndpoint($provider)) {
        // This will override the redirect only, which is expected.
        $urlOptions = [
          'query' => ['id_token_hint' => $idToken],
        ];
        if ($logoutRedirectUrl) {
          $urlOptions['query']['post_logout_redirect_uri'] = $logoutRedirectUrl->setAbsolute()->toString(TRUE)->getGeneratedUrl();
          // The provider returns "state" to post_logout_redirect_uri.
          // @see \Drupal\openid_connect\EventSubscriber\LogoutSubscriber::onRequest()
          $state = $destination !== NULL ? $this->stateToken->create($destination) : NULL;
          if ($state !== NULL) {
            $urlOptions['query']['state'] = $state;
          }
        }
        $redirectUrl = Url::fromUri($this->getProviderEndSessionEndpoint($provider), $urlOptions)->toString(TRUE);
        $response = new EndSessionRedirectResponse($redirectUrl->getGeneratedUrl());
        $response->addCacheableDependency($redirectUrl);
      }
      else {
        // The provider has no end session endpoint. Log the misconfiguration.
        $this->loggerChannelFactory->get('openid_connect')->warning(
          sprintf('%s does not support log out. Drupal session was expired, but the session at the identity provider remains.', $provider->label())
        );
      }
    }

    // The redirect depends on the session, and the end session URL carries
    // the ID token. Never cache it, even if the logout route allows caching.
    $response->getCacheableMetadata()->setCacheMaxAge(0);

    $rsp = ['response' => &$response];
    $context = ['client' => $provider->id()];
    $this->moduleHandler->alter('openid_connect_redirect_logout', $rsp, $context);

    return $response;
  }

  /**
   * Default any redirects to the home page.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse
   *   A default redirect response.
   */
  protected function getDefaultResponse(): RedirectResponse {
    $language = $this->languageManager->getCurrentLanguage();
    $default_url = Url::fromRoute('<front>', [], ['language' => $language])->toString(TRUE);
    return new RedirectResponse($default_url->getGeneratedUrl());
  }

  /**
   * Check if the redirect logout setting is enabled.
   *
   * @return bool
   *   True if the redirect logout setting has a value.
   */
  protected function isLogoutRedirectEnabled(): bool {
    return !empty($this->configFactory->get('openid_connect.settings')->get('redirect_logout'));
  }

  /**
   * Get the redirect logout value as a Url.
   *
   * @return \Drupal\Core\Url|null
   *   The redirect logout value transformed as a Url object.
   */
  protected function getLogoutRedirectUrl(): ?Url {
    $redirectLogout = $this->configFactory->get('openid_connect.settings')->get('redirect_logout');
    if (empty($redirectLogout)) {
      return NULL;
    }

    return Url::fromUri(sprintf('internal:/%s', ltrim((string) $redirectLogout, '/')), ['language' => $this->languageManager->getCurrentLanguage()]);
  }

  /**
   * Check if the end session from provider setting is enabled.
   *
   * @return bool
   *   True if the end session configuration is enabled.
   */
  protected function isEndSessionEnabled(): bool {
    return $this->configFactory->get('openid_connect.settings')->get('end_session_enabled') ?? FALSE;
  }

  /**
   * Check if the provider has an end session endpoint defined.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $provider
   *   The open id provider to check for an end session endpoint.
   *
   * @return bool
   *   True if the provider has a value defined for the end session endpoint.
   */
  protected function providerHasEndSessionEndpoint(OpenIDConnectClientEntityInterface $provider): bool {
    // Pull the end_session endpoint from the endpoint array.
    ['end_session' => $end_session_endpoint] = $provider->getPlugin()->getEndpoints();
    return !empty($end_session_endpoint);
  }

  /**
   * Get the end session endpoint from the provider.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $provider
   *   The open id provider to retrieve an end session endpoint.
   *
   * @return string|null
   *   The endpoint if defined, otherwise null.
   */
  protected function getProviderEndSessionEndpoint(OpenIDConnectClientEntityInterface $provider): ?string {
    // Pull the end_session endpoint from the endpoints array.
    ['end_session' => $end_session_endpoint] = $provider->getPlugin()->getEndpoints();
    // Return the endpoint if available.
    return !empty($end_session_endpoint) ? $end_session_endpoint : NULL;
  }

  /**
   * Does openid connect have mapped data for the currently logged in user.
   *
   * @return bool
   *   True if the user has logged in with an openid connect client.
   */
  protected function hasMappedUsers(): bool {
    $test = $this->getMappedUsers();
    return !empty($test);
  }

  /**
   * Get all openid connect user mappings for the logged in user.
   *
   * @return array
   *   All openid connect user mappings for the logged in user.
   */
  protected function getMappedUsers(): array {
    // The authmap also holds mappings of other externalauth modules.
    return array_filter(
      $this->authmap->getAll((int) $this->currentUser->id()),
      static fn (string $provider): bool => str_starts_with($provider, 'openid_connect.'),
      ARRAY_FILTER_USE_KEY,
    );
  }

  /**
   * Get the provider that the user logged in with.
   *
   * The client is recorded in the session at login. Sessions without a
   * recorded client, such as sessions that started before the client was
   * recorded, use the mapped client only when the user is mapped to exactly
   * one client.
   *
   * @return \Drupal\openid_connect\OpenIDConnectClientEntityInterface|null
   *   The openid connect provider or null if not found.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  protected function getLoginProvider(): ?OpenIDConnectClientEntityInterface {
    $client_name = $this->session->retrieveClientName();
    if (empty($client_name)) {
      return $this->getAssumedLoginProvider();
    }

    // The session still holds the ID token of this client, also when the
    // user disconnected the account.
    return $this->entityTypeManager
      ->getStorage('openid_connect_client')
      ->load($client_name);
  }

  /**
   * Get the only mapped provider of the logged in user.
   *
   * This keeps the logout behavior for sessions that do not record the client
   * used for the login. With more than one mapped client, the client used for
   * the login is unknown, so no provider is returned.
   *
   * @return \Drupal\openid_connect\OpenIDConnectClientEntityInterface|null
   *   The only mapped openid connect provider, or null if there is none or
   *   more than one.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   *
   * @todo Remove in openid_connect:4.0.0. All sessions then record the client
   *   used for the login.
   */
  protected function getAssumedLoginProvider(): ?OpenIDConnectClientEntityInterface {
    $mapped_providers = array_keys($this->getMappedUsers());
    if (count($mapped_providers) !== 1) {
      return NULL;
    }

    // Remove the 'openid_connect.' prefix to get the client ID.
    $client_name = substr((string) $mapped_providers[0], strlen('openid_connect.'));
    return $this->entityTypeManager
      ->getStorage('openid_connect_client')
      ->load($client_name);
  }

}
