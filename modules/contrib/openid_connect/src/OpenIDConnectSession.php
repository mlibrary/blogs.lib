<?php

declare(strict_types=1);

namespace Drupal\openid_connect;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Routing\RedirectDestinationInterface;
use Drupal\Core\Routing\RequestContext;
use Drupal\Core\Url;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Session service of the OpenID Connect module.
 */
class OpenIDConnectSession implements OpenIDConnectSessionInterface {

  /**
   * The logger service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * Construct an instance of the OpenID Connect session service.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Routing\RedirectDestinationInterface $redirectDestination
   *   The redirect destination service.
   * @param \Symfony\Component\HttpFoundation\Session\SessionInterface $session
   *   The session object.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager service.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger_factory
   *   The logger service.
   * @param \Drupal\Core\Routing\RequestContext $requestContext
   *   The request context service.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected RedirectDestinationInterface $redirectDestination,
    protected SessionInterface $session,
    protected LanguageManagerInterface $languageManager,
    LoggerChannelFactoryInterface $logger_factory,
    protected RequestContext $requestContext,
  ) {
    $this->logger = $logger_factory->get('openid_connect');
  }

  /**
   * Get the destination redirect path and langcode from the session.
   *
   * This returns an array of the raw session variable that was saved during
   * the initiation of the OIDC flow. The redirect destination contained in the
   * session is raw and should be assumed unsafe for direct use,
   * as it _may_ be an external URL that is not trusted.
   *
   * @param bool $clear
   *   The value is cleared from the session, unless this is set to FALSE.
   *
   * @return array
   *   The destination path and langcode.
   */
  protected function retrieveDestination(bool $clear = TRUE) : array {
    $ret = [
      'destination' => $this->session->get('openid_connect_destination'),
      'langcode' => $this->session->get('openid_connect_langcode'),
    ];
    if ($clear) {
      $this->session->remove('openid_connect_destination');
      $this->session->remove('openid_connect_langcode');
    }
    return $ret;
  }

  /**
   * Get the redirect location for the current session.
   *
   * @return \Drupal\Core\Url
   *   The redirect location for the current session.
   */
  public function getRedirectLocation(): Url {
    $session = $this->retrieveDestination();
    $destination = $session['destination']
      ?: $this->configFactory->get('openid_connect.settings')
        ->get('redirect_login')
      ?: '';
    $langcode = $session['langcode'] ?:
      $this->languageManager->getCurrentLanguage()->getId();
    $language = $this->languageManager->getLanguage($langcode);

    if (!UrlHelper::isExternal($destination)) {
      // If the url is _not_ external, then we process it as an internal url.
      return Url::fromUri(
        'internal:/' . ltrim($destination, '/'),
        ['language' => $language]
      );
    }

    if ($this->isLocalUrl($destination, $language)) {
      // If the external version is local to our site, it is safe to use.
      return Url::fromUri($destination, ['language' => $language]);
    }

    // Log a warning about potential open relay.
    $this->logger->warning(
      'Potential open relay detected. External destination @destination is not local to this site.',
      [
        '@destination' => $destination,
      ]);

    // Pulling a default from config's redirect_login might
    // result in an external URL. Falling back to the home page.
    // The redirect_login was possibly pulled in saveDestination and/or earlier
    // when the local $destination variable was set.
    return Url::fromUri('internal:/<front>', ['language' => $language]);
  }

  /**
   * Checks if an absolute URL points to this site.
   *
   * With domain-based language negotiation, the saved destination can use the
   * domain of the language instead of the host of the current request.
   *
   * @param string $url
   *   The absolute URL to check.
   * @param \Drupal\Core\Language\LanguageInterface|null $language
   *   The language the destination was saved with.
   *
   * @return bool
   *   TRUE if the URL is on the current host or the language domain.
   */
  protected function isLocalUrl(string $url, ?LanguageInterface $language): bool {
    // The URL is only compared, so its cache metadata is not needed. Generating
    // it with toString(TRUE) keeps the metadata out of the render context.
    $base_urls = [
      $this->requestContext->getCompleteBaseUrl(),
      Url::fromRoute('<front>', [], [
        'absolute' => TRUE,
        'language' => $language,
      ])->toString(TRUE)->getGeneratedUrl(),
    ];
    foreach ($base_urls as $base_url) {
      try {
        if (UrlHelper::externalIsLocal($url, $base_url)) {
          return TRUE;
        }
      }
      catch (\InvalidArgumentException) {
        // The URL has no host, for example "mailto:". It is not local.
        return FALSE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function saveDestination(): void {
    // If the current request includes a 'destination' query parameter we'll use
    // that in the redirection. Otherwise use the current request path and
    // query.
    $destination = ltrim($this->redirectDestination->get(), '/');
    $langcode = $this->languageManager->getCurrentLanguage()->getId();

    // Don't redirect to user/login. In this case redirect to the user profile.
    if (str_starts_with($destination, ltrim(Url::fromRoute('user.login')->toString(), '/'))) {
      $redirect_login = $this->configFactory->get('openid_connect.settings')->get('redirect_login');
      $destination = $redirect_login ?: 'user';
    }

    $this->session->set('openid_connect_destination', $destination);
    $this->session->set('openid_connect_langcode', $langcode);
  }

  /**
   * {@inheritDoc}
   */
  public function saveTargetLinkUri(string $target_link_uri): void {
    try {
      $uri = Url::fromUserInput($target_link_uri);
    }
    catch (\InvalidArgumentException) {
      // Invalid url, return.
      return;
    }

    // Make sure the uri is not external.
    if (!$uri->isExternal()) {
      // Save the path if it is safe.
      $this->session->set('openid_connect_destination', ltrim($target_link_uri, '/'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveOp(bool $clear = TRUE): array {
    $ret = [
      'op' => $this->session->get('openid_connect_op'),
      'uid' => $this->session->get('openid_connect_uid'),
    ];
    if ($clear) {
      $this->session->remove('openid_connect_op');
      $this->session->remove('openid_connect_uid');
    }

    return $ret;
  }

  /**
   * {@inheritdoc}
   */
  public function saveOp(string $op, ?int $uid = NULL): void {
    $this->session->set('openid_connect_op', $op);
    if (isset($uid)) {
      $this->session->set('openid_connect_uid', $uid);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveIdToken(bool $clear = FALSE) : ?string {
    $ret = $this->session->get('openid_connect_id');
    if ($clear) {
      $this->session->remove('openid_connect_id');
    }
    return $ret;
  }

  /**
   * {@inheritdoc}
   */
  public function saveIdToken(string $token): void {
    $this->session->set('openid_connect_id', $token);
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveAccessToken(bool $clear = FALSE) : ?string {
    $ret = $this->session->get('openid_connect_access');
    if ($clear) {
      $this->session->remove('openid_connect_access');
    }
    return $ret;
  }

  /**
   * {@inheritdoc}
   */
  public function saveAccessToken(string $token): void {
    $this->session->set('openid_connect_access', $token);
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveRefreshToken(bool $clear = FALSE) : ?string {
    $ret = $this->session->get('openid_connect_refresh');
    if ($clear) {
      $this->session->remove('openid_connect_refresh');
    }
    return $ret;
  }

  /**
   * {@inheritdoc}
   */
  public function saveRefreshToken(string $token): void {
    $this->session->set('openid_connect_refresh', $token);
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveExpireToken(bool $clear = FALSE) : ?int {
    $ret = $this->session->get('openid_connect_expire');
    if ($clear) {
      $this->session->remove('openid_connect_expire');
    }
    return $ret;
  }

  /**
   * {@inheritdoc}
   */
  public function saveExpireToken(int $timestamp): void {
    $this->session->set('openid_connect_expire', $timestamp);
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveStateToken(bool $clear = TRUE) : ?string {
    $ret = $this->session->get('openid_connect_state');
    if ($clear) {
      $this->session->remove('openid_connect_state');
    }
    return $ret;
  }

  /**
   * {@inheritdoc}
   */
  public function saveStateToken(string $token): void {
    $this->session->set('openid_connect_state', $token);
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveClientName(bool $clear = FALSE) : ?string {
    $ret = $this->session->get('openid_connect_client_name');
    if ($clear) {
      $this->session->remove('openid_connect_client_name');
    }
    return $ret;
  }

  /**
   * {@inheritdoc}
   */
  public function saveClientName(string $client_name): void {
    $this->session->set('openid_connect_client_name', $client_name);
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveNonce(bool $clear = TRUE): ?string {
    $ret = $this->session->get('openid_connect_nonce');
    if ($clear) {
      $this->session->remove('openid_connect_nonce');
    }
    return $ret;
  }

  /**
   * {@inheritdoc}
   */
  public function saveNonce(string $nonce): void {
    $this->session->set('openid_connect_nonce', $nonce);
  }

}
