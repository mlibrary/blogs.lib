<?php

declare(strict_types=1);

namespace Drupal\openid_connect\Plugin;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\Plugin\PluginWithFormsTrait;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\openid_connect\IdTokenVerificationPolicy;
use Drupal\openid_connect\OpenIDConnectAutoDiscover;
use Drupal\openid_connect\OpenIDConnectStateTokenInterface;
use Firebase\JWT\JWT;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base class for OpenID Connect client plugins.
 */
abstract class OpenIDConnectClientBase extends PluginBase implements OpenIDConnectClientInterface, OpenIDConnectIdTokenClientInterface, ContainerFactoryPluginInterface {

  /**
   * The id_token signing algorithms the configuration UI can offer.
   *
   * The form offers only those the installed firebase/php-jwt supports.
   *
   * "none" and HMAC (HS*) are deliberately excluded: the former would accept
   * unsigned tokens, the latter enables the RS256/HS256 key-confusion attack.
   */
  protected const ID_TOKEN_SIGNING_ALGORITHMS = [
    'RS256', 'RS384', 'RS512',
    'ES256', 'ES384', 'ES512',
    'PS256', 'PS384', 'PS512',
  ];
  use StringTranslationTrait;
  use PluginWithFormsTrait;

  /**
   * The parent entity identifier.
   *
   * @var string
   */
  protected string $parentEntityId = '';

  /**
   * The provider slug.
   */
  protected string $providerSlug = '';

  /**
   * The constructor.
   *
   * @param array $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin identifier.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack used to access request globals.
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client to fetch the feed data with.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory used for logging.
   * @param \Drupal\Component\Datetime\TimeInterface $dateTime
   *   The datetime.time service.
   * @param \Drupal\Core\PageCache\ResponsePolicy\KillSwitch $pageCacheKillSwitch
   *   Policy evaluating to static::DENY when the kill switch was triggered.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\openid_connect\OpenIDConnectStateTokenInterface $stateToken
   *   The OpenID state token service.
   * @param \Drupal\openid_connect\OpenIDConnectAutoDiscover $autoDiscover
   *   The OpenID well-known discovery service.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    $plugin_definition,
    protected RequestStack $requestStack,
    protected ClientInterface $httpClient,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected TimeInterface $dateTime,
    protected KillSwitch $pageCacheKillSwitch,
    protected LanguageManagerInterface $languageManager,
    protected OpenIDConnectStateTokenInterface $stateToken,
    protected OpenIDConnectAutoDiscover $autoDiscover,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);

    $this->setProviderSlug($configuration['provider_slug'] ?? '');
    $this->setConfiguration($configuration);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('request_stack'),
      $container->get('http_client'),
      $container->get('logger.factory'),
      $container->get('datetime.time'),
      $container->get('page_cache_kill_switch'),
      $container->get('language_manager'),
      $container->get('openid_connect.state_token'),
      $container->get('openid_connect.autodiscover')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getLabel() : string {
    // The label is optional in the plugin attribute and annotation.
    // Default to the plugin id if not set.
    return (string) ($this->pluginDefinition['label'] ?? $this->getPluginId());
  }

  /**
   * {@inheritdoc}
   */
  public function getConfiguration(): array {
    return $this->configuration;
  }

  /**
   * {@inheritdoc}
   */
  public function setConfiguration(array $configuration): void {
    $current_configuration = $this->configuration ?: $this->defaultConfiguration();

    $this->configuration = array_merge($current_configuration, $configuration);
  }

  /**
   * Unsets some elements of the configuration.
   *
   * @param array $keys
   *   Array of keys to unset.
   */
  protected function unsetConfigurationKeys(array $keys): void {
    foreach ($keys as $key) {
      if (isset($this->configuration[$key])) {
        unset($this->configuration[$key]);
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'client_id' => '',
      'client_secret' => '',
      'provider_slug' => '',
      'iss_allowed_domains' => '',
      'prompt' => ['login'],
      // The fallback for a configuration that does not carry the key MUST be
      // the non-blocking "warn": a config import can always (re)introduce a
      // pre-verification export (the post update runs before the import under
      // "drush deploy", so its changes do not survive it), and falling back to
      // "strict" there would deny every login of a not-yet-configured client.
      // New clients are still secure by default: the form preselects "strict"
      // for new entities, which is then explicitly persisted.
      // @see \Drupal\openid_connect\Plugin\OpenIDConnectClientBase::buildConfigurationForm()
      // @see openid_connect_post_update_add_id_token_verification_settings()
      'verify_id_token' => IdTokenVerificationPolicy::Warn->value,
      'issuer' => '',
      'jwks_uri' => '',
      'id_token_signing_algorithms' => ['RS256'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function supportsIdTokenValidation(): bool {
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function getIdTokenVerificationPolicy(): IdTokenVerificationPolicy {
    $value = strtolower(trim((string) ($this->configuration['verify_id_token'] ?? IdTokenVerificationPolicy::Warn->value)));
    $policy = IdTokenVerificationPolicy::tryFrom($value);
    if ($policy === NULL) {
      // Never silently weaken verification into an unintended mode: an unknown
      // value falls back to the visible-but-non-blocking "warn".
      $this->loggerFactory->get('openid_connect')->warning('Unknown id_token verification policy "@policy" for @plugin; falling back to "warn".', [
        '@policy' => $value,
        '@plugin' => $this->pluginId,
      ]);
      $policy = IdTokenVerificationPolicy::Warn;
    }
    return $policy;
  }

  /**
   * {@inheritdoc}
   */
  public function getIssuer(): ?string {
    $issuer = trim((string) ($this->configuration['issuer'] ?? ''));
    return $issuer !== '' ? $issuer : $this->getDefaultIssuer($this->configuration);
  }

  /**
   * {@inheritdoc}
   */
  public function getJwksUri(): ?string {
    $jwks_uri = trim((string) ($this->configuration['jwks_uri'] ?? ''));
    return $jwks_uri !== '' ? $jwks_uri : $this->getDefaultJwksUri($this->configuration);
  }

  /**
   * Returns the issuer the provider publishes, used when none is entered.
   *
   * Override this in clients for providers with a fixed issuer. The value is
   * not stored, so a change here also applies to existing clients.
   *
   * @param array $configuration
   *   The client configuration, or the submitted values of the client form.
   *
   * @return string|null
   *   The provider's issuer, or NULL when it is not known.
   */
  protected function getDefaultIssuer(array $configuration): ?string {
    return NULL;
  }

  /**
   * Returns the JWKS URI the provider publishes, used when none is entered.
   *
   * Override this in clients for providers with a fixed JWKS URI. The value
   * is not stored, so a change here also applies to existing clients.
   *
   * @param array $configuration
   *   The client configuration, or the submitted values of the client form.
   *
   * @return string|null
   *   The provider's JWKS URI, or NULL when it is not known.
   */
  protected function getDefaultJwksUri(array $configuration): ?string {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getAllowedSigningAlgorithms(): array {
    $algorithms = (array) ($this->configuration['id_token_signing_algorithms'] ?? []);
    // The form hides HS* and "none", but configuration can be imported or set
    // directly.
    $algorithms = array_values(array_intersect(array_filter($algorithms, is_string(...)), self::ID_TOKEN_SIGNING_ALGORITHMS));
    // Fall back to RS256 rather than an empty list, which would reject every
    // token at the allow-list stage.
    return $algorithms ?: ['RS256'];
  }

  /**
   * Returns the signing algorithms offered in the configuration form.
   *
   * @return string[]
   *   The algorithms that firebase/php-jwt can verify, keyed by name. All
   *   algorithms when the library is not installed.
   */
  protected function getSigningAlgorithmOptions(): array {
    $algorithms = self::ID_TOKEN_SIGNING_ALGORITHMS;
    // Library support differs between versions. For example, firebase/php-jwt
    // 7.2 does not support PS384, PS512 or ES512.
    if (class_exists(JWT::class)) {
      $algorithms = array_values(array_intersect($algorithms, array_keys(JWT::$supported_algs)));
    }
    return array_combine($algorithms, $algorithms);
  }

  /**
   * {@inheritdoc}
   */
  public function setParentEntityId(string $entity_id): void {
    $this->parentEntityId = $entity_id;
  }

  /**
   * {@inheritdoc}
   */
  public function getParentEntityId() : string {
    return $this->parentEntityId;
  }

  /**
   * {@inheritdoc}
   */
  public function setProviderSlug(string $provider_slug = ''): void {
    $this->providerSlug = $provider_slug;
  }

  /**
   * {@inheritdoc}
   */
  public function getProviderSlug(): string {
    return $this->providerSlug;
  }

  /**
   * {@inheritdoc}
   */
  public function calculateDependencies(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $form, FormStateInterface $form_state): array {
    $form['client_id'] = [
      '#title' => $this->t('Client ID'),
      '#type' => 'textfield',
      '#default_value' => $this->configuration['client_id'],
      '#required' => TRUE,
    ];
    $form['client_secret'] = [
      '#title' => $this->t('Client secret'),
      '#type' => 'textarea',
      '#default_value' => $this->configuration['client_secret'],
      '#required' => TRUE,
    ];
    $form['provider_slug'] = [
      '#title' => $this->t('Provider slug'),
      '#type' => 'textfield',
      '#default_value' => $this->configuration['provider_slug'],
      '#required' => FALSE,
    ];
    $form['provider_slug']['#ajax'] = [
      'callback' => '::changeRedirectUrl',
      'event' => 'focusout',
      'disable-refocus' => TRUE,
      'wrapper' => 'redirect-url-value',
    ];
    $form['iss_allowed_domains'] = [
      '#title' => $this->t('Allowed domains'),
      '#description' => $this->t('Enter one domain per line that are allowed to initiate SSO using ISS.'),
      '#type' => 'textarea',
      '#default_value' => $this->configuration['iss_allowed_domains'],
    ];
    $form['prompt'] = [
      '#title' => $this->t('Prompt'),
      '#type' => 'checkboxes',
      '#options' => [
        'none' => $this->t('None'),
        'login' => $this->t('Login'),
        'consent' => $this->t('Consent'),
        'select_account' => $this->t('Select account'),
      ],
      '#default_value' => $this->configuration['prompt'] ?? [],
      '#description' => $this->t('<strong><em>Please note:</em> This option has security implications.</strong><br />While valid, not selecting a prompt could lead to security issues and is discouraged in most use cases.'),
    ];

    // ID token validation. Only offered for clients that return a signed
    // id_token.
    if ($this->supportsIdTokenValidation()) {
      // The fields render inside the details element but keep flat #parents,
      // so they are stored flat. #group cannot do this: select, url and
      // checkboxes elements do not process groups. The client form nests this
      // subform under "settings", as the #states selectors assume too.
      $hidden_when_disabled = [
        'invisible' => [
          ':input[name="settings[verify_id_token]"]' => ['value' => IdTokenVerificationPolicy::Disabled->value],
        ],
      ];
      $form['id_token_validation'] = [
        '#type' => 'details',
        '#title' => $this->t('ID token validation'),
        '#open' => TRUE,
        // Last, after the fields that client plugins add to this form.
        '#weight' => 100,
        '#description' => $this->t('Verify the id_token signature and standard claims before its identity is trusted.'),
      ];
      // Preselect "strict" when the client is being created: saving the form
      // persists it explicitly, so a new client is secure by default while a
      // configuration missing the key still falls back to "warn" at runtime
      // (see defaultConfiguration() for why that distinction matters).
      $form_object = $form_state->getFormObject();
      $is_new = $form_object instanceof EntityFormInterface && $form_object->getEntity()->isNew();
      $form['id_token_validation']['verify_id_token'] = [
        '#title' => $this->t('Verification policy'),
        '#type' => 'select',
        '#options' => IdTokenVerificationPolicy::options(),
        '#default_value' => ($is_new ? IdTokenVerificationPolicy::Strict : $this->getIdTokenVerificationPolicy())->value,
        '#description' => $this->t('<strong>Note:</strong> "Warn" and "Disabled" do not protect against forged id_tokens.'),
        '#parents' => ['settings', 'verify_id_token'],
      ];
      // Show the provider values as placeholders. A #default_value would store
      // them on the next save, and they would no longer follow the provider.
      $default_issuer = $this->getDefaultIssuer($this->configuration);
      $default_jwks_uri = $this->getDefaultJwksUri($this->configuration);
      $form['id_token_validation']['issuer'] = [
        '#title' => $this->t('Issuer'),
        '#type' => 'url',
        '#default_value' => $this->configuration['issuer'] ?? '',
        '#description' => $default_issuer !== NULL
          ? $this->t('Leave empty to use %default.', ['%default' => $default_issuer])
          : $this->t('The issuer URL of the provider, e.g. https://accounts.example.com. The "iss" claim of the id_token must match it exactly. Required for strict verification.'),
        '#placeholder' => $default_issuer,
        '#parents' => ['settings', 'issuer'],
        '#states' => $hidden_when_disabled,
      ];
      $form['id_token_validation']['jwks_uri'] = [
        '#title' => $this->t('JWKS URI'),
        '#type' => 'url',
        '#default_value' => $this->configuration['jwks_uri'] ?? '',
        '#description' => $default_jwks_uri !== NULL
          ? $this->t('Leave empty to use %default.', ['%default' => $default_jwks_uri])
          : $this->t("The URL of the provider's JSON Web Key Set. Required for strict verification."),
        '#placeholder' => $default_jwks_uri,
        '#parents' => ['settings', 'jwks_uri'],
        '#states' => $hidden_when_disabled,
      ];
      $form['id_token_validation']['id_token_signing_algorithms'] = [
        '#title' => $this->t('Allowed signing algorithms'),
        '#type' => 'checkboxes',
        '#options' => $this->getSigningAlgorithmOptions(),
        '#default_value' => $this->getAllowedSigningAlgorithms(),
        '#description' => $this->t('Signing algorithms accepted from this provider. "none" and HMAC (HS*) are intentionally not offered.'),
        '#parents' => ['settings', 'id_token_signing_algorithms'],
        '#states' => $hidden_when_disabled,
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getClientScopes(): ?array {
    return ['openid', 'email'];
  }

  /**
   * {@inheritdoc}
   */
  public function validateConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $configuration = $form_state->getValues();

    // Validate that 'none' prompt is not selected with other values.
    if (isset($configuration['prompt']) && is_array($configuration['prompt'])) {
      $prompt_values = array_filter($configuration['prompt']);
      if (isset($prompt_values['none']) && count($prompt_values) > 1) {
        $form_state->setErrorByName('prompt', $this->t('The "None" option cannot be selected with other values.'));
      }
    }

    // ID token validation settings.
    if ($this->supportsIdTokenValidation()) {
      $issuer = trim((string) ($configuration['issuer'] ?? ''));
      $jwks_uri = trim((string) ($configuration['jwks_uri'] ?? ''));

      // Require https so the issuer identity and the key material cannot be
      // spoofed by a man in the middle, which would defeat the verification.
      $labels = ['issuer' => $this->t('Issuer'), 'jwks_uri' => $this->t('JWKS URI')];
      foreach (['issuer' => $issuer, 'jwks_uri' => $jwks_uri] as $key => $value) {
        if ($value !== '' && stripos($value, 'https://') !== 0) {
          $form_state->setErrorByName($key, $this->t('The %field must be an https:// URL.', ['%field' => $labels[$key]]));
        }
      }

      // Strict verification cannot work without both an issuer and a JWKS URI.
      // An empty field falls back to the provider value, as in getIssuer() and
      // getJwksUri().
      if (IdTokenVerificationPolicy::tryFrom((string) ($configuration['verify_id_token'] ?? '')) === IdTokenVerificationPolicy::Strict) {
        if ($issuer === '' && $this->getDefaultIssuer($configuration) === NULL) {
          $form_state->setErrorByName('issuer', $this->t('Strict id_token verification requires an issuer.'));
        }
        if ($jwks_uri === '' && $this->getDefaultJwksUri($configuration) === NULL) {
          $form_state->setErrorByName('jwks_uri', $this->t('Strict id_token verification requires a JWKS URI.'));
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitConfigurationForm(array &$form, FormStateInterface $form_state): void {
    $prompt = $form_state->getValue('prompt');
    if (is_array($prompt)) {
      $this->setConfiguration(['prompt' => array_values(array_filter($prompt))]);
    }

    // Store the checked signing algorithms as a clean list (like prompt).
    $algorithms = $form_state->getValue('id_token_signing_algorithms');
    if (is_array($algorithms)) {
      $this->setConfiguration(['id_token_signing_algorithms' => array_values(array_filter($algorithms))]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function authorize(string $scope = 'openid email', array $additional_params = []): Response {
    $redirect_uri = $this->getRedirectUrl()->toString(TRUE);
    $url_options = $this->getUrlOptions($scope, $redirect_uri);

    if (!empty($additional_params)) {
      // The id_token is checked against the stored nonce, so send only that.
      if (isset($url_options['query']['nonce'])) {
        unset($additional_params['nonce']);
      }
      $url_options['query'] = array_merge($url_options['query'], $additional_params);
    }

    $endpoints = $this->getEndpoints();
    // Clear _GET['destination'] because we need to override it.
    $this->requestStack->getCurrentRequest()->query->remove('destination');
    $authorization_endpoint = Url::fromUri($endpoints['authorization'], $url_options)->toString(TRUE);

    $this->loggerFactory->get('openid_connect_' . $this->pluginId)->debug('Send authorize request to @url', ['@url' => $authorization_endpoint->getGeneratedUrl()]);
    $response = new TrustedRedirectResponse($authorization_endpoint->getGeneratedUrl());
    // We can't cache the response, since this will prevent the state to be
    // added to the session. The kill switch will prevent the page getting
    // cached for anonymous users when page cache is active.
    $this->pageCacheKillSwitch->trigger();

    return $response;
  }

  /**
   * Helper function for URL options.
   *
   * @param string $scope
   *   A string of scopes.
   * @param \Drupal\Core\GeneratedUrl $redirect_uri
   *   URI to redirect for authorization.
   *
   * @return array
   *   Array with URL options.
   */
  protected function getUrlOptions(string $scope, GeneratedUrl $redirect_uri): array {
    $return = [
      'query' => [
        'client_id' => $this->configuration['client_id'],
        'response_type' => 'code',
        'scope' => $scope,
        'redirect_uri' => $redirect_uri->getGeneratedUrl(),
        'state' => $this->stateToken->generateToken(),
      ],
    ];

    // The prompt is optional. Only include it if settings are available.
    if (
      isset($this->configuration['prompt']) &&
      count($this->configuration['prompt']) > 0
    ) {
      $return['query']['prompt'] = implode(' ', $this->configuration['prompt']);
    }

    // Binds the id_token to this browser session (OpenID Connect Core 1.0,
    // section 3.1.2.1). OAuth 2.0 only clients return no id_token.
    if ($this->supportsIdTokenValidation()) {
      $return['query']['nonce'] = $this->stateToken->generateNonce();
    }
    return $return;
  }

  /**
   * Helper function for request options.
   *
   * @param string $authorization_code
   *   Authorization code received as a result of the the authorization request.
   * @param string $redirect_uri
   *   URI to redirect for authorization.
   *
   * @return array
   *   Array with request options.
   */
  protected function getRequestOptions(string $authorization_code, string $redirect_uri): array {
    return [
      'form_params' => [
        'code' => $authorization_code,
        'client_id' => $this->configuration['client_id'],
        'client_secret' => $this->configuration['client_secret'],
        'redirect_uri' => $redirect_uri,
        'grant_type' => 'authorization_code',
      ],
      'headers' => [
        'Accept' => 'application/json',
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveTokens(string $authorization_code): ?array {
    // Exchange `code` for access token and ID token.
    $redirect_uri = $this->getRedirectUrl()->toString();
    $endpoints = $this->getEndpoints();
    $request_options = $this->getRequestOptions($authorization_code, $redirect_uri);

    $client = $this->httpClient;
    try {
      $response = $client->post($endpoints['token'], $request_options);
      $response_data = Json::decode((string) $response->getBody());

      // Expected result.
      if (is_array($response_data)) {
        $tokens = [];
        if (isset($response_data['id_token'])) {
          $tokens['id_token'] = $response_data['id_token'];
        }
        if (isset($response_data['access_token'])) {
          $tokens['access_token'] = $response_data['access_token'];
        }
        if (array_key_exists('expires_in', $response_data)) {
          $tokens['expire'] = $this->dateTime->getRequestTime() + $response_data['expires_in'];
        }
        if (array_key_exists('refresh_token', $response_data)) {
          $tokens['refresh_token'] = $response_data['refresh_token'];
        }
        return $tokens;
      }
    }
    catch (\Exception $e) {
      $error_message = $e->getMessage();
      if ($e instanceof RequestException && $e->hasResponse()) {
        $error_message .= ' Response: ' . $e->getResponse()->getBody()->getContents();
      }

      $this->loggerFactory->get('openid_connect_' . $this->pluginId)
        ->error('Could not retrieve tokens. Details: @error_message', ['@error_message' => $error_message]);
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function retrieveUserInfo(string $access_token): ?array {
    $request_options = [
      'headers' => [
        'Authorization' => 'Bearer ' . $access_token,
        'Accept' => 'application/json',
      ],
    ];
    $endpoints = $this->getEndpoints();

    try {
      $response = $this->httpClient->get($endpoints['userinfo'], $request_options);
      $userinfo = Json::decode((string) $response->getBody());

      return (is_array($userinfo)) ? $userinfo : NULL;
    }
    catch (\Exception $e) {
      $error = $e->getMessage();

      if ($e instanceof RequestException && $e->hasResponse()) {
        $response_body = $e->getResponse()->getBody()->getContents();
        $error .= ' Response: ' . $response_body;
      }

      $this->loggerFactory->get('openid_connect_' . $this->pluginId)
        ->error('Could not retrieve user profile information. Details: @error_message',
          ['@error_message' => $error]);
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function usesUserInfo(): bool {
    return !empty($this->getEndpoints()['userinfo']);
  }

  /**
   * Returns the redirect URL.
   *
   * @param array $route_parameters
   *   See \Drupal\Core\Url::fromRoute() for details.
   * @param array $options
   *   See \Drupal\Core\Url::fromRoute() for details.
   *
   * @return \Drupal\Core\Url
   *   A new Url object for a routed (internal to Drupal) URL.
   *
   * @see \Drupal\Core\Url::fromRoute()
   */
  protected function getRedirectUrl(array $route_parameters = [], array $options = []): Url {
    // Slug could be an empty string.
    $slug = $this->getProviderSlug();
    $route_parameters += ['openid_connect_client' => $slug ?: $this->getParentEntityId()];
    $options += [
      'absolute' => TRUE,
      'language' => $this->languageManager->getLanguage(LanguageInterface::LANGCODE_NOT_APPLICABLE),
    ];
    return Url::fromRoute('openid_connect.redirect_controller_redirect', $route_parameters, $options);
  }

}
