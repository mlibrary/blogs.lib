<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelTrait;
use Drupal\Core\Messenger\MessengerTrait;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\externalauth\AuthmapInterface;
use Drupal\openid_connect\OpenIDConnect;
use Drupal\openid_connect\OpenIDConnectClaims;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\openid_connect\OpenIDConnectSessionInterface;
use Drupal\openid_connect\OpenIDConnectStateTokenInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Redirect controller.
 */
class OpenIDConnectRedirectController implements ContainerInjectionInterface, AccessInterface {

  use LoggerChannelTrait;
  use MessengerTrait;
  use StringTranslationTrait;

  /**
   * The constructor.
   */
  public function __construct(
    protected OpenIDConnect $openIDConnect,
    protected OpenIDConnectStateTokenInterface $stateToken,
    protected RequestStack $requestStack,
    protected OpenIDConnectSessionInterface $session,
    protected ConfigFactoryInterface $configFactory,
    protected AuthmapInterface $authmap,
    protected AccountProxyInterface $currentUser,
    protected ModuleHandlerInterface $moduleHandler,
    protected LanguageManagerInterface $languageManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected OpenIDConnectClaims $claims,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): OpenIDConnectRedirectController {
    return new static(
      $container->get('openid_connect.openid_connect'),
      $container->get('openid_connect.state_token'),
      $container->get('request_stack'),
      $container->get('openid_connect.session'),
      $container->get('config.factory'),
      $container->get('externalauth.authmap'),
      $container->get('current_user'),
      $container->get('module_handler'),
      $container->get('language_manager'),
      $container->get('entity_type.manager'),
      $container->get('openid_connect.claims'),
    );
  }

  /**
   * Access callback: Initiate page.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $openid_connect_client
   *   The client.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Whether the acting user is allowed to initiate the authorization.
   */
  public function accessInitiate(OpenIDConnectClientEntityInterface $openid_connect_client): AccessResultInterface {
    // Only the anonymous user should be able to access redirects.
    if ($this->currentUser->isAuthenticated()) {
      return AccessResult::forbidden();
    }

    $query = $this->requestStack->getCurrentRequest()->query;

    // If the iss query parameter exists, the user is attempting SSO directly
    // from the IDP.
    $iss = $query->get('iss');
    if (!empty($iss)) {
      // If the iss domain is not in the allowed list, return forbidden.
      if (!$this->isValidRedirect($openid_connect_client, $iss)) {
        return AccessResult::forbidden()->addCacheableDependency($openid_connect_client);
      }

      return AccessResult::allowed()->addCacheableDependency($openid_connect_client);
    }

    // Default to forbidden.
    return AccessResult::forbidden()->addCacheableDependency($openid_connect_client);
  }

  /**
   * Access callback: Redirect page.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Whether the state token matches the previously created one that is stored
   *   in the session.
   */
  public function accessAuthenticate(): AccessResultInterface {
    // Confirm anti-forgery state token. This round-trip verification helps to
    // ensure that the user, not a malicious script, is making the request.
    $request = $this->requestStack->getCurrentRequest();
    $client = $request->attributes->get('openid_connect_client');
    $state_token = $this->getCallbackParameter($request, 'state');
    if ($state_token && $this->stateToken->confirm($state_token)) {
      return AccessResult::allowed()->addCacheableDependency($client);
    }

    // Default to forbidden.
    return AccessResult::forbidden()->addCacheableDependency($client);
  }

  /**
   * Redirect.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $openid_connect_client
   *   The client.
   *
   * @return \Symfony\Component\HttpFoundation\RedirectResponse
   *   The redirect response starting the authentication request.
   *
   * @throws \Exception
   */
  public function authenticate(OpenIDConnectClientEntityInterface $openid_connect_client): RedirectResponse {
    $request = $this->requestStack->getCurrentRequest();

    // Delete the state token, since it's already been confirmed.
    $this->session->retrieveStateToken();

    // Get parameters from the session, and then clean up.
    $params = $this->session->retrieveOp();
    $op = $params['op'] ?? 'login';
    $uid = $params['uid'] ?? NULL;

    $error = $this->getCallbackParameter($request, 'error');
    $code = $this->getCallbackParameter($request, 'code');

    $plugin = $openid_connect_client->getPlugin();
    if (!$error && (!($plugin instanceof OpenIDConnectClientInterface) || !$code)) {
      // In case we don't have an error, but the client could not be loaded or
      // there is no state token specified, the URI is probably being visited
      // outside of the login flow.
      throw new NotFoundHttpException();
    }

    // Slug could potentially be an empty string.
    $slug = $plugin->getProviderSlug();
    $provider_param = ['@provider' => $slug ?: $plugin->getParentEntityId()];

    if ($error) {
      if (in_array($error, [
        'interaction_required',
        'login_required',
        'account_selection_required',
        'consent_required',
      ])) {
        // If we have an one of the above errors, that means the user hasn't
        // granted the authorization for the claims.
        $this->messenger()->addWarning($this->t('Logging in with @provider has been canceled.', $provider_param));
      }
      else {
        // Any other error should be logged. E.g. invalid scope.
        $variables = [
          '@error' => $error,
          '@details' => $this->getCallbackParameter($request, 'error_description') ?: $this->t('Unknown error.'),
        ];
        $message = 'Authorization failed: @error. Details: @details';
        $this->getLogger('openid_connect_' . $openid_connect_client->getPluginId())->error($message, $variables);
        $this->messenger()->addError($this->t('Could not authenticate with @provider.', $provider_param));
      }
    }
    else {
      // Process the login or connect operations.
      $tokens = $plugin->retrieveTokens($code);
      if ($tokens) {
        if ($op === 'login') {
          $success = $this->openIDConnect->completeAuthorization($openid_connect_client, $tokens);

          // A blocked or pending approval account has already been given a
          // specific message by completeAuthorization().
          if (!$success && !$this->openIDConnect->wasAuthorizationAccountBlocked()) {
            $this->messenger()->addError($this->t('Logging in with @provider could not be completed due to an error.', $provider_param));
          }
        }
        elseif (($op === 'connect') && ($uid === (int) $this->currentUser->id())) {
          $success = $this->openIDConnect->connectCurrentUser($openid_connect_client, $tokens);
          if ($success) {
            $this->messenger()->addMessage($this->t('Account successfully connected with @provider.', $provider_param));
          }
          else {
            $this->messenger()->addError($this->t('Connecting with @provider could not be completed due to an error.', $provider_param));
          }
        }
      }
      else {
        $this->messenger()->addError($this->t('Failed to get authentication tokens for @provider. Check logs for further details.', $provider_param));
      }
    }

    // The location can be on a language domain, which core's default
    // LocalRedirectResponse rejects with HTTP 400. getRedirectLocation() only
    // returns locations it has validated.
    $location = $this->session->getRedirectLocation()->toString(TRUE);
    $response = new TrustedRedirectResponse($location->getGeneratedUrl());
    $response->addCacheableDependency($location);
    // The location comes from the session, so the response is not cacheable.
    $response->getCacheableMetadata()->setCacheMaxAge(0);
    return $response;
  }

  /**
   * Initiate an SSO from the IDP.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $openid_connect_client
   *   The client.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   A redirect response back to the IDP.
   */
  public function initiate(OpenIDConnectClientEntityInterface $openid_connect_client): Response {
    // Handle the ISS query parameter.
    $query = $this->requestStack->getCurrentRequest()->query;
    $iss = $query->get('iss');

    $additional_parameters = [];

    // ISS is required.
    if (empty($iss)) {
      throw new AccessDeniedHttpException();
    }

    // If the iss domain is not in the allowed list, return access denied.
    if (!$this->isValidRedirect($openid_connect_client, $iss)) {
      throw new AccessDeniedHttpException();
    }

    // Handle the login_hint parameter.
    $login_hint = $query->get('login_hint');
    if (!empty($login_hint)) {
      $additional_parameters['login_hint'] = $login_hint;
    }

    // Handle the target_link_uri parameter.
    if (!empty($query->get('target_link_uri'))) {
      $this->session->saveTargetLinkUri($query->get('target_link_uri'));
    }

    $scopes = $this->claims->getScopes($openid_connect_client->getPlugin());
    return $openid_connect_client->getPlugin()->authorize($scopes, $additional_parameters);
  }

  /**
   * Validate if the domain that initiated the SSO is valid.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   The client that was requested.
   * @param string $iss
   *   The iss url parameter the requested SSO.
   *
   * @return bool
   *   True if the domain is in the allowed list.
   */
  private function isValidRedirect(OpenIDConnectClientEntityInterface $client, string $iss): bool {
    $settings = $client->get('settings');
    if (empty($settings['iss_allowed_domains'])) {
      return FALSE;
    }

    // Get the domains that are allowed.
    $allowed_domains = explode("\r\n", $settings['iss_allowed_domains']);

    $url = parse_url($iss);

    if (empty($url['host'])) {
      return FALSE;
    }

    if (in_array($url['host'], $allowed_domains)) {
      return TRUE;
    }

    return FALSE;
  }

  /**
   * Returns a parameter of the provider's authorization response.
   *
   * Replaces Request::get(), which is deprecated in Symfony 7.4. Providers
   * send the parameters in the query string, or in the POST body when the
   * client uses response_mode=form_post.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The callback request.
   * @param string $key
   *   The parameter name.
   *
   * @return string|int|float|bool|null
   *   The parameter value, or NULL when the request does not carry it.
   */
  protected function getCallbackParameter(Request $request, string $key): string|int|float|bool|null {
    return $request->query->get($key) ?? $request->request->get($key);
  }

}
