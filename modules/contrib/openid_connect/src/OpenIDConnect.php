<?php

declare(strict_types=1);

namespace Drupal\openid_connect;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\EmailValidatorInterface;
use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Image\ImageFactory;
use Drupal\Core\Image\ImageInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\externalauth\AuthmapInterface;
use Drupal\externalauth\Exception\ExternalAuthRegisterException;
use Drupal\externalauth\ExternalAuthInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\openid_connect\Exception\IdTokenValidationException;
use Drupal\openid_connect\Oidc\Response\TokenResponse;
use Drupal\openid_connect\Plugin\OpenIDConnectIdTokenClientInterface;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;
use GuzzleHttp\ClientInterface;
use Symfony\Component\Mime\MimeTypes;

/**
 * Main service of the OpenID Connect module.
 */
class OpenIDConnect {
  use StringTranslationTrait;

  /**
   * The User entity storage.
   *
   * @var \Drupal\Core\Entity\EntityStorageInterface
   */
  protected EntityStorageInterface $userStorage;

  /**
   * The OpenID Connect logger channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected LoggerChannelInterface $logger;

  /**
   * Whether the last completeAuthorization() call failed on a blocked account.
   *
   * @var bool
   */
  protected bool $authorizationAccountBlocked = FALSE;

  /**
   * Construct an instance of the OpenID Connect service.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\externalauth\AuthmapInterface $authmap
   *   The external authmap service.
   * @param \Drupal\externalauth\ExternalAuthInterface $externalAuth
   *   The external auth service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity manager.
   * @param \Drupal\Core\Entity\EntityFieldManagerInterface $entityFieldManager
   *   The entity field manager.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   Account proxy for the currently logged-in user.
   * @param \Drupal\user\UserDataInterface $userData
   *   The user data service.
   * @param \Drupal\Component\Utility\EmailValidatorInterface $emailValidator
   *   The email validator service.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $logger
   *   A logger channel factory instance.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system service.
   * @param \Drupal\openid_connect\OpenIDConnectSessionInterface $session
   *   The OpenID Connect session service.
   * @param \Drupal\file\FileRepositoryInterface $fileRepository
   *   The file.repository service.
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client.
   * @param \Drupal\Core\Image\ImageFactory $imageFactory
   *   The image factory service.
   * @param \Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface|null $idTokenValidator
   *   The id_token validator. Omitting it is deprecated.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected AuthmapInterface $authmap,
    protected ExternalAuthInterface $externalAuth,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected AccountProxyInterface $currentUser,
    protected UserDataInterface $userData,
    protected EmailValidatorInterface $emailValidator,
    protected MessengerInterface $messenger,
    protected ModuleHandlerInterface $moduleHandler,
    LoggerChannelFactoryInterface $logger,
    private readonly FileSystemInterface $fileSystem,
    protected OpenIDConnectSessionInterface $session,
    protected FileRepositoryInterface $fileRepository,
    protected ClientInterface $httpClient,
    protected ImageFactory $imageFactory,
    protected ?OpenIDConnectIdTokenValidatorInterface $idTokenValidator = NULL,
  ) {
    // Keep the storage handle as a property. Calling getStorage() at each call
    // site instead would require removing the protected $userStorage property,
    // which is a BC break for subclasses of this non-final service. Revisit in
    // a major release.
    // @phpstan-ignore drupal.entityStoragePropertyAssignment
    $this->userStorage = $entityTypeManager->getStorage('user');
    $this->logger = $logger->get('openid_connect');
  }

  /**
   * Returns the id_token validator, resolving it lazily when not injected.
   *
   * The container fallback keeps subclasses and custom instantiations that do
   * not pass the new constructor argument working during the deprecation
   * period.
   *
   * @return \Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface
   *   The id_token validator.
   */
  protected function idTokenValidator(): OpenIDConnectIdTokenValidatorInterface {
    if (!isset($this->idTokenValidator)) {
      @trigger_error('Calling ' . __CLASS__ . '::__construct() without the $idTokenValidator argument is deprecated in openid_connect:3.1.0 and will be required in openid_connect:4.0.0. See https://www.drupal.org/node/3616046', E_USER_DEPRECATED);
      // @phpstan-ignore globalDrupalDependencyInjection.useDependencyInjection (BC fallback for the deprecated constructor signature only)
      $this->idTokenValidator = \Drupal::service('openid_connect.id_token_validator'); // phpcs:ignore DrupalPractice.Objects.GlobalDrupal.GlobalDrupal
    }
    return $this->idTokenValidator;
  }

  /**
   * Return user properties that can be ignored when mapping user profile info.
   *
   * @param array $context
   *   Optional: Array with context information, if this function is called
   *   within the context of user authorization.
   *   Defaults to an empty array.
   *
   * @return array
   *   User properties to ignore.
   */
  public function userPropertiesIgnore(array $context = []): array {
    $properties_ignore = [
      'uid',
      'uuid',
      'langcode',
      'preferred_langcode',
      'preferred_admin_langcode',
      'name',
      'pass',
      'mail',
      'status',
      'created',
      'changed',
      'access',
      'login',
      'init',
      'roles',
      'default_langcode',
    ];
    $this->moduleHandler->alter('openid_connect_user_properties_ignore', $properties_ignore, $context);

    $properties_ignore = array_unique($properties_ignore);
    return array_combine($properties_ignore, $properties_ignore);
  }

  /**
   * Fill the context array.
   *
   * @param \Drupal\openid_connect\Oidc\Response\TokenResponse $response
   *   The client and the tokens it returned.
   *
   * @return array|false
   *   Context array or FALSE if an error was raised.
   */
  protected function buildContext(TokenResponse $response): array|false {
    $plugin = $response->client->getPlugin();

    // Verify the id_token signature and standard claims BEFORE any of its
    // claims are trusted, notably "sub", which maps the Drupal account.
    // @see https://www.drupal.org/node/3616046
    $policy = $this->getIdTokenVerificationPolicy($response->client);
    $verification = $this->validateIdToken($response, $policy);
    if ($verification === FALSE) {
      return FALSE;
    }
    $verified_claims = is_array($verification) ? $verification : NULL;
    $id_token_verified = $verified_claims !== NULL;

    // Fall back to an unverified decode only when no validated claims are
    // available: verification disabled, skipped or tolerated in "warn" mode.
    $user_data = $verified_claims
      ?? (isset($response->tokens['id_token']) ? (is_string($response->tokens['id_token']) ? $this->parseToken($response->tokens['id_token']) : $response->tokens['id_token']) : NULL);
    $access_data = isset($response->tokens['access_token']) ? (is_string($response->tokens['access_token']) ? $this->parseToken($response->tokens['access_token']) : $response->tokens['access_token']) : NULL;
    if ($plugin->usesUserInfo()) {
      $userinfo = $plugin->retrieveUserInfo((string) $response->tokens['access_token']) ?? [];

      // OIDC Core 5.3.2: when the userinfo "sub" differs from the id_token
      // "sub", the userinfo response must not be used. Check this before any
      // hook sees the response. A response without "sub" is accepted, because
      // some plugins return other user data, such as a Microsoft Graph API
      // profile.
      if (isset($user_data['sub'], $userinfo['sub']) && !$this->subjectsMatch($user_data['sub'], $userinfo['sub'])) {
        $this->logger->error('Login denied for @provider: the userinfo "sub" does not match the id_token "sub".', ['@provider' => $response->getProviderId()]);
        return FALSE;
      }
    }
    elseif (is_array($user_data)) {
      $userinfo = $user_data;
    }
    elseif (is_array($access_data)) {
      $userinfo = $access_data;
    }
    else {
      $userinfo = [];
    }
    $provider = $response->getProviderId();

    $context = [
      'tokens' => $response->tokens,
      'plugin_id' => $provider,
      'user_data' => $user_data,
      'id_token_verified' => $id_token_verified,
      'id_token_policy' => $policy,
    ];
    $this->moduleHandler->alter('openid_connect_userinfo', $userinfo, $context);

    // Whether we have no usable user information.
    if ((empty($user_data) || !is_array($user_data)) && empty($userinfo)) {
      $this->logger->error('No user information provided by @provider', ['@provider' => $provider]);
      return FALSE;
    }

    if ($userinfo && empty($userinfo['email'])) {
      $this->logger->error('No email address provided by @provider', ['@provider' => $provider]);
      return FALSE;
    }

    if (isset($user_data) && isset($user_data['sub'])) {
      // Set sub to FALSE, when it exists in both $user_data and $userinfo,
      // and they differ.
      $sub = (!isset($userinfo['sub']) || $this->subjectsMatch($user_data['sub'], $userinfo['sub'])) ? $user_data['sub'] : FALSE;
    }
    else {
      // No sub in $user_data, set it from $userinfo if it exists.
      $sub = $userinfo['sub'] ?? FALSE;
    }

    if (empty($sub)) {
      $this->logger->error('No "sub" found from @provider', ['@provider' => $provider]);
      return FALSE;
    }

    /** @var \Drupal\user\UserInterface|bool $account */
    $account = $this->externalAuth->load((string) $sub, 'openid_connect.' . $provider);
    $context = [
      'tokens' => $response->tokens,
      'plugin_id' => $provider,
      'user_data' => $user_data,
      'userinfo' => $userinfo,
      'sub' => $sub,
      'account' => $account,
      'id_token_verified' => $id_token_verified,
      'id_token_policy' => $policy,
    ];

    $results = $this->moduleHandler
      ->invokeAll('openid_connect_pre_authorize', [$account, $context]);
    if (is_array($results)) {
      // Deny access if any module returns FALSE.
      if (in_array(FALSE, $results, TRUE)) {
        $this->logger->error('Login denied for @email via pre-authorize hook.', ['@email' => $userinfo['email']]);
        return FALSE;
      }

      // If any module returns an account, set local $account to that.
      foreach ($results as $result) {
        if ($result instanceof UserInterface) {
          $context['account'] = $result;
          break;
        }
      }
    }

    return $context;
  }

  /**
   * Whether two "sub" claim values are identical.
   *
   * @param mixed $id_token_sub
   *   The "sub" claim of the id_token.
   * @param mixed $userinfo_sub
   *   The "sub" claim of the userinfo response.
   *
   * @return bool
   *   TRUE when both are strings or integers with the same string value. A
   *   loose comparison would match different values, such as "1e3" and
   *   "1000".
   */
  protected function subjectsMatch(mixed $id_token_sub, mixed $userinfo_sub): bool {
    foreach ([$id_token_sub, $userinfo_sub] as $value) {
      if (!is_string($value) && !is_int($value)) {
        return FALSE;
      }
    }
    return (string) $id_token_sub === (string) $userinfo_sub;
  }

  /**
   * Returns the id_token verification policy of a client.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   The client.
   *
   * @return \Drupal\openid_connect\IdTokenVerificationPolicy|null
   *   The policy, or NULL for a client that does not expose or support
   *   id_token verification, such as a plain OAuth 2.0 provider.
   */
  protected function getIdTokenVerificationPolicy(OpenIDConnectClientEntityInterface $client): ?IdTokenVerificationPolicy {
    $plugin = $client->getPlugin();
    if (!($plugin instanceof OpenIDConnectIdTokenClientInterface) || !$plugin->supportsIdTokenValidation()) {
      return NULL;
    }
    return $plugin->getIdTokenVerificationPolicy();
  }

  /**
   * Verifies the id_token of a token response before its claims are trusted.
   *
   * Verification only runs for clients that expose the id_token capability
   * (\Drupal\openid_connect\Plugin\OpenIDConnectIdTokenClientInterface) and
   * support it; other clients, and clients whose policy is "disabled", are
   * skipped. The outcome of a failure is driven by the per-client policy:
   *   - "strict": deny the login;
   *   - "warn": log a warning and let the login proceed (rollout safety).
   *
   * When verification is enabled but cannot run at all (firebase/php-jwt not
   * installed, or issuer / jwks_uri / client_id not configured), we fail
   * closed in strict mode and fail open otherwise. These misconfigurations
   * are also reported by openid_connect_requirements() on the status report.
   *
   * @param \Drupal\openid_connect\Oidc\Response\TokenResponse $response
   *   The client and the tokens it returned.
   * @param \Drupal\openid_connect\IdTokenVerificationPolicy|null $policy
   *   The client's policy, as returned by getIdTokenVerificationPolicy().
   *
   * @return array|bool
   *   The validated claims (array) when verification ran and succeeded, so
   *   the caller can reuse them instead of decoding the token again; TRUE
   *   when the login may proceed but no validated claims are available;
   *   FALSE when the login must be denied.
   */
  protected function validateIdToken(TokenResponse $response, ?IdTokenVerificationPolicy $policy): array|bool {
    // The nonce is single use, even when the policy skips the check.
    $nonce = $this->session->retrieveNonce();
    if ($policy === NULL || $policy === IdTokenVerificationPolicy::Disabled) {
      return TRUE;
    }
    $strict = $policy === IdTokenVerificationPolicy::Strict;
    /** @var \Drupal\openid_connect\Plugin\OpenIDConnectIdTokenClientInterface $plugin */
    $plugin = $response->client->getPlugin();

    $id_token = $response->getRawIdToken();
    if ($id_token === NULL) {
      if ($strict) {
        // Never fall back to the unverified access_token payload for the
        // "sub" that maps the account.
        $this->logger->error('Login denied for @client: strict id_token verification is enabled but the token response carried no raw id_token.', ['@client' => $response->getProviderId()]);
        return FALSE;
      }
      return TRUE;
    }

    // Sites installed from a tarball may enable verification without the
    // library being available: never fatal, fail closed in strict mode.
    if (!$this->idTokenValidator()->isAvailable()) {
      $this->logger->error('The firebase/php-jwt library is required to verify id_tokens but is not installed; @action for @client.', [
        '@action' => $strict ? 'denying login' : 'skipping verification',
        '@client' => $response->getProviderId(),
      ]);
      return !$strict;
    }

    $jwks_uri = $plugin->getJwksUri();
    $issuer = $plugin->getIssuer();
    $audience = (string) ($plugin->getConfiguration()['client_id'] ?? '');

    if ($jwks_uri === NULL || $issuer === NULL || $audience === '') {
      if ($strict) {
        $this->logger->error('Login denied for @client: strict id_token verification is enabled but issuer, jwks_uri or client_id is not configured.', ['@client' => $response->getProviderId()]);
        return FALSE;
      }
      // Not logged on every login: the status report lists these clients.
      return TRUE;
    }

    try {
      return $this->idTokenValidator()->validate(
        $id_token,
        $jwks_uri,
        $issuer,
        $audience,
        $plugin->getAllowedSigningAlgorithms(),
        $nonce
      );
    }
    catch (IdTokenValidationException $e) {
      if ($strict) {
        $this->logger->error('Login denied for @client: id_token validation failed: @message', [
          '@client' => $response->getProviderId(),
          '@message' => $e->getMessage(),
        ]);
        return FALSE;
      }
      $this->logger->warning('id_token validation failed for @client (login allowed, policy is "warn"): @message', [
        '@client' => $response->getProviderId(),
        '@message' => $e->getMessage(),
      ]);
      return TRUE;
    }
  }

  /**
   * Complete the authorization after tokens have been retrieved.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   The client.
   * @param array $tokens
   *   The tokens as returned by OpenIDConnectClientInterface::retrieveTokens().
   *
   * @return bool
   *   TRUE on success, FALSE on failure.
   *
   * @throws \Exception
   */
  public function completeAuthorization(OpenIDConnectClientEntityInterface $client, array $tokens): bool {
    $this->authorizationAccountBlocked = FALSE;

    if ($this->currentUser->isAuthenticated()) {
      throw new \RuntimeException('User already logged in');
    }

    $context = $this->buildContext(new TokenResponse($client, $tokens));
    if ($context === FALSE) {
      return FALSE;
    }

    $account = $context['account'];
    $context['is_new'] = FALSE;
    if ($account instanceof UserInterface) {
      // An existing account was found. Save user claims.
      if ($this->configFactory->get('openid_connect.settings')->get('always_save_userinfo')) {
        $this->saveUserinfo($account, $context);
      }
    }
    else {
      // Check whether the email address is valid.
      $email = $context['userinfo']['email'] ?? '';
      if (!$this->emailValidator->isValid($email)) {
        $this->messenger->addError($this->t('The email address is not valid: @email', [
          '@email' => $email,
        ]));
        return FALSE;
      }

      // Check whether there is an email address conflict.
      $accounts = $this->userStorage->loadByProperties([
        'mail' => $email,
      ]);
      if ($accounts) {
        // Several matches are ambiguous, so link none of them.
        $matching_accounts = $this->filterAccountsByEmail($accounts, $email);
        $account = count($matching_accounts) === 1 ? reset($matching_accounts) : FALSE;
        $connect_existing_users = $this->configFactory->get('openid_connect.settings')->get('connect_existing_users');
        if ($connect_existing_users && $account) {
          // Connect existing user account with this sub.
          if (!$this->linkAccount($account, (string) $context['sub'], $client)) {
            return FALSE;
          }
        }
        else {
          $this->messenger->addError($this->t('The email address is already taken: @email', ['@email' => $email]));
          return FALSE;
        }
      }

      // Check Drupal user register settings before saving.
      $register = $this->configFactory->get('user.settings')->get('register');
      // Respect possible override from OpenID-Connect settings.
      $register_override = $this->configFactory->get('openid_connect.settings')->get('override_registration_settings');
      if ($register === UserInterface::REGISTER_ADMINISTRATORS_ONLY && $register_override) {
        $register = UserInterface::REGISTER_VISITORS;
      }

      if (empty($account)) {
        if ($register === UserInterface::REGISTER_ADMINISTRATORS_ONLY) {
          // Deny user registration.
          $this->messenger->addError($this->t('Only administrators can register new accounts.'));
          return FALSE;
        }

        // Create a new account. It stays blocked until an administrator
        // approves it, if the register settings require approval.
        $needs_approval = $register === UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL;
        try {
          $account = $this->createUser((string) $context['sub'], $context['userinfo'], $client->id(), $needs_approval ? 0 : 1);
        }
        catch (\RuntimeException) {
          $this->messenger->addError($this->t('Account registration failed. The email address may already be in use or is invalid.'));
          return FALSE;
        }
        catch (ExternalAuthRegisterException $e) {
          $this->logger->error('Could not register an account for @email with @client: @message', [
            '@email' => $email,
            '@client' => $client->id(),
            '@message' => $e->getMessage(),
          ]);
          return FALSE;
        }
        if ($needs_approval) {
          $this->messenger->addMessage($this->t('Thank you for applying for an account. Your account is currently pending approval by the site administrator.'));
        }
        $context['is_new'] = TRUE;
      }

      // Store the newly created account.
      $this->saveUserinfo($account, $context);
    }

    // Whether the user should not be logged in due to pending administrator
    // approval.
    if ($account->isBlocked()) {
      if (empty($context['is_new'])) {
        $this->messenger->addError($this->t('The username %name has not been activated or is blocked.', [
          '%name' => $account->getAccountName(),
        ]));
      }
      $this->authorizationAccountBlocked = TRUE;
      return FALSE;
    }

    $this->externalAuth->userLoginFinalize($account, (string) $context['sub'], 'openid_connect.' . $client->id());
    // Record the client used for this login. The logout service uses it to
    // find the provider session to end.
    $this->session->saveClientName($client->id());
    if (isset($tokens['id_token'])) {
      $this->session->saveIdToken($tokens['id_token']);
    }
    if (isset($tokens['access_token'])) {
      $this->session->saveAccessToken((string) $tokens['access_token']);
    }
    if (isset($tokens['refresh_token'])) {
      $this->session->saveRefreshToken((string) $tokens['refresh_token']);
    }
    if (isset($tokens['expire'])) {
      $this->session->saveExpireToken($tokens['expire']);
    }

    $this->moduleHandler
      ->invokeAll('openid_connect_post_authorize', [$account, $context]);

    return TRUE;
  }

  /**
   * Whether the last completeAuthorization() call failed on a blocked account.
   *
   * @return bool
   *   TRUE if the most recent completeAuthorization() call returned FALSE
   *   because the account is blocked (including new accounts pending
   *   administrator approval), FALSE otherwise.
   */
  public function wasAuthorizationAccountBlocked(): bool {
    return $this->authorizationAccountBlocked;
  }

  /**
   * Connect the current user's account to an external provider.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   The client.
   * @param array $tokens
   *   The tokens as returned by OpenIDConnectClientInterface::retrieveTokens().
   *
   * @return bool
   *   TRUE on success, FALSE on failure.
   *
   * @throws \Exception
   */
  public function connectCurrentUser(OpenIDConnectClientEntityInterface $client, array $tokens): bool {
    if (!$this->currentUser->isAuthenticated()) {
      throw new \RuntimeException('User not logged in');
    }

    $context = $this->buildContext(new TokenResponse($client, $tokens));
    if ($context === FALSE) {
      return FALSE;
    }

    $context['is_new'] = FALSE;
    $account = $context['account'];
    if (($account instanceof UserInterface) && $account->id() !== $this->currentUser->id()) {
      $this->messenger->addError($this->t('Another user is already connected to this @provider account.', ['@provider' => $client->id()]));
      return FALSE;
    }

    if (!($account instanceof UserInterface)) {
      /** @var \Drupal\user\UserInterface $account */
      $account = $this->userStorage->load($this->currentUser->id());
      if ($account) {
        if (!$this->linkAccount($account, (string) $context['sub'], $client)) {
          return FALSE;
        }
      }
    }

    if ($account) {
      $always_save_userinfo = $this->configFactory->get('openid_connect.settings')->get('always_save_userinfo');
      if ($always_save_userinfo) {
        $this->saveUserinfo($account, $context);
      }

      $this->moduleHandler->invokeAll('openid_connect_post_authorize',
        [$account, $context]);

      return TRUE;
    }

    return FALSE;
  }

  /**
   * Links an existing account to the subject identifier of a client.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account to link.
   * @param string $sub
   *   The subject identifier.
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   The client.
   *
   * @return bool
   *   TRUE on success. FALSE if externalauth rejects the authmap entry. The
   *   error is logged.
   */
  protected function linkAccount(UserInterface $account, string $sub, OpenIDConnectClientEntityInterface $client): bool {
    try {
      $this->externalAuth->linkExistingAccount($sub, 'openid_connect.' . $client->id(), $account);
    }
    catch (ExternalAuthRegisterException $e) {
      $this->logger->error('Could not connect user @uid to @client: @message', [
        '@uid' => $account->id(),
        '@client' => $client->id(),
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Find whether a user is allowed to change the own password.
   *
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Optional: Account to check the access for.
   *   Defaults to the currently logged-in user.
   *
   * @return bool
   *   TRUE if access is granted, FALSE otherwise.
   */
  public function hasSetPasswordAccess(?AccountInterface $account = NULL): bool {
    if (empty($account)) {
      $account = $this->currentUser;
    }

    if ($account->hasPermission('openid connect set own password')) {
      return TRUE;
    }

    $connected_accounts = $this->authmap->getAll((int) $account->id());

    return empty($connected_accounts);
  }

  /**
   * Create a user indicating sub-id and login provider.
   *
   * @param string $sub
   *   The subject identifier.
   * @param array $userinfo
   *   The user claims, containing at least 'email'.
   * @param string $client_name
   *   The machine name of the client.
   * @param int $status
   *   The initial user status.
   *
   * @return \Drupal\user\UserInterface
   *   The user object.
   *
   * @throws \RuntimeException
   *   When user validation fails (e.g., duplicate email address).
   * @throws \Drupal\externalauth\Exception\ExternalAuthRegisterException
   *   When externalauth rejects the authmap entry, for example an authname
   *   over 128 characters.
   */
  public function createUser(string $sub, array $userinfo, string $client_name, int $status = 1): UserInterface {
    $account_data = [
      'name' => $this->generateUsername($sub, $userinfo, $client_name),
      'mail' => $userinfo['email'],
      'init' => $userinfo['email'],
      'status' => $status,
    ];

    // Validate the account data before passing to externalauth.
    $tempAccount = $this->userStorage->create($account_data);
    // Validate only the fields we're setting.
    $fields_to_validate = ['name', 'mail'];
    $violations = [];

    foreach ($fields_to_validate as $field_name) {
      if ($tempAccount->hasField($field_name)) {
        $field_violations = $tempAccount->get($field_name)->validate();
        if ($field_violations->count() > 0) {
          foreach ($field_violations as $violation) {
            $violations[] = $violation;
          }
        }
      }
    }

    if (count($violations) > 0) {
      $violation_messages = [];
      foreach ($violations as $violation) {
        $violation_messages[] = $violation->getMessage();
      }
      $this->logger->error('Failed to create user account for @email: @violations', [
        '@email' => $userinfo['email'],
        '@violations' => implode(', ', $violation_messages),
      ]);
      throw new \RuntimeException('User validation failed: ' . implode(', ', $violation_messages));
    }

    return $this->externalAuth->register($sub, 'openid_connect.' . $client_name, $account_data);
  }

  /**
   * Generate a username for a new account.
   *
   * @param string $sub
   *   The subject identifier.
   * @param array $userinfo
   *   The user claims.
   * @param string $client_name
   *   The client identifier.
   *
   * @return string
   *   A unique username.
   */
  public function generateUsername(string $sub, array $userinfo, string $client_name): string {
    $name = 'oidc_' . $client_name . '_' . md5($sub);
    $candidates = ['preferred_username', 'name'];
    foreach ($candidates as $candidate) {
      if (!empty($userinfo[$candidate]) && is_scalar($userinfo[$candidate])) {
        $name = trim((string) $userinfo[$candidate]);
        break;
      }
    }

    // Ensure there are no duplicates.
    for ($original = $name, $i = 1; $this->usernameExists($name); $i++) {
      $name = $original . '_' . $i;
    }

    return $name;
  }

  /**
   * Check if a user name already exists.
   *
   * @param string $name
   *   A name to test.
   *
   * @return bool
   *   TRUE if a user exists with the given name, FALSE otherwise.
   */
  public function usernameExists(string $name): bool {
    $users = $this->userStorage->loadByProperties([
      'name' => $name,
    ]);

    return (bool) $users;
  }

  /**
   * Save user profile information into a user account.
   *
   * @param \Drupal\user\UserInterface $account
   *   An user account object.
   * @param array $context
   *   An associative array with context information:
   *   - tokens:         An array of tokens.
   *   - user_data:      An array of user and session data.
   *   - userinfo:       An array of user information.
   *   - plugin_id:      The ID of the client entity.
   *   - sub:            The remote user identifier.
   *   - id_token_verified: Whether the id_token was verified.
   *   - id_token_policy:   The client's id_token verification policy.
   *
   * @return bool
   *   Whether the user info was successfully saved.
   */
  public function saveUserinfo(UserInterface $account, array $context): bool {
    $userinfo = $context['userinfo'];
    $properties = $this->entityFieldManager->getFieldDefinitions('user', 'user');
    $properties_skip = $this->userPropertiesIgnore($context);
    foreach ($properties as $property_name => $property) {
      if (isset($properties_skip[$property_name])) {
        continue;
      }

      $userinfo_mappings = $this->configFactory->get('openid_connect.settings')->get('userinfo_mappings');
      if (isset($userinfo_mappings[$property_name])) {
        $claim = $userinfo_mappings[$property_name];

        if ($claim && isset($userinfo[$claim])) {
          $claim_value = $userinfo[$claim];
          $property_type = $property->getType();

          $claim_context = $context + [
            'claim' => $claim,
            'property_name' => $property_name,
            'property_type' => $property_type,
            'userinfo_mappings' => $userinfo_mappings,
          ];
          $this->moduleHandler->alter('openid_connect_userinfo_claim', $claim_value, $claim_context);

          // Set the user property, while ignoring exceptions from invalid
          // values.
          try {
            switch ($property_type) {
              case 'string':
              case 'string_long':
              case 'list_string':
              case 'datetime':
                $account->set($property_name, $claim_value);
                break;

              case 'boolean':
                $account->set($property_name, !empty($claim_value));
                break;

              case 'entity_reference':
                $account->set($property_name, ['target_id' => $claim_value]);
                break;

              case 'image':
                $uri_scheme = $account->$property_name->getSetting('uri_scheme') ?: 'public';
                $file = $this->getUserProfilePhoto($claim_value, $account, $uri_scheme);
                // If the file is not valid, skip processing this claim.
                if (is_null($file)) {
                  continue 2;
                }

                // Clean up the old file.
                $old_file = $account->$property_name->entity;
                if ($old_file instanceof FileInterface) {
                  $old_file->delete();
                }

                $account->set($property_name, ['target_id' => $file->id()]);
                break;

              case 'email':
                if ($property_name === 'mail') {
                  // The account email address is a very special user property,
                  // as it is one of the properties that requires to be unique
                  // for all Drupal users.
                  $account_by_mail = $this->userStorage->loadByProperties(['mail' => $claim_value]);
                  unset($account_by_mail[$account->id()]);
                  if (empty($account_by_mail)) {
                    $account->set('mail', $claim_value);
                  }
                  else {
                    $this->logger->warning('Could not save user info. Email address %email is already used in another account.',
                      ['%email' => $claim_value]);
                  }
                }
                else {
                  $account->set($property_name, $claim_value);
                }
                break;

              default:
                $this->logger->error('Could not save user info, property type not implemented: %property_type',
                  ['%property_type' => $property_type]
                );
                break;

            }
          }
          // Catch the error if the field does not exist.
          catch (\InvalidArgumentException $e) {
            $this->logger->error($e->getMessage());
          }
        }
      }
    }

    // Map groups to Drupal roles.
    $settings = $this->configFactory->get('openid_connect.settings');
    $role_mappings = $settings->get('role_mappings') ?? [];
    $user_groups = $userinfo['groups'] ?? [];

    // Ensure that both role mappings and user groups are available
    // before altering user roles.
    // @see https://www.drupal.org/project/openid_connect/issues/3497559
    $mapping_data_available = !empty($role_mappings) && !empty($user_groups);
    // Get the reset role mapping configuration. Default to TRUE for BC.
    $force_reset_role_mapping = $settings->get('force_reset_role_mappings') ?? TRUE;
    if ($force_reset_role_mapping || $mapping_data_available) {
      $this->setAccountRoles($account, $role_mappings, $user_groups);
    }

    // Save the display name additionally in the user account 'data', for
    // use in openid_connect_username_alter().
    if (isset($userinfo['name'])) {
      $this->userData->set('openid_connect', $account->id(), 'oidc_name', $userinfo['name']);
    }

    // Allow other modules to add additional user information.
    $this->moduleHandler->invokeAll('openid_connect_userinfo_save',
      [$account, $context]
    );

    try {
      $account->save();
      return TRUE;
    }
    catch (EntityStorageException) {
      return FALSE;
    }
  }

  /**
   * Set and revoke roles for a user account.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account to act upon.
   * @param array $role_mappings
   *   The role mappings defined in openid_connect.settings.
   * @param array $user_groups
   *   The groups array returned from the service provider.
   */
  private function setAccountRoles(
    UserInterface $account,
    array $role_mappings,
    array $user_groups,
  ): void {
    foreach ($role_mappings as $role => $mappings) {
      if (empty(array_intersect($mappings, $user_groups))) {
        // User doesn't have a mapped role. Remove it from their account.
        $account->removeRole($role);
      }
      else {
        // User has a mapped role. Add it to their account.
        $account->addRole($role);
      }
    }
  }

  /**
   * Filters accounts to those whose email matches, ignoring case.
   *
   * Database collation may also ignore accents, so loading accounts by email
   * can return accounts with a different email address. Simple case folding
   * avoids the contextual final sigma lowercasing added in PHP 8.3.
   *
   * @param \Drupal\user\UserInterface[] $accounts
   *   The accounts loaded by email, keyed by user ID.
   * @param string $email
   *   The email address to match.
   *
   * @return \Drupal\user\UserInterface[]
   *   The matching accounts, keyed by user ID.
   */
  protected function filterAccountsByEmail(array $accounts, string $email): array {
    return array_filter($accounts,
      static fn(UserInterface $candidate): bool => mb_convert_case((string) $candidate->getEmail(), MB_CASE_FOLD_SIMPLE, 'UTF-8') === mb_convert_case($email, MB_CASE_FOLD_SIMPLE, 'UTF-8'));
  }

  /**
   * Parse JWT token.
   *
   * WARNING: this only base64-decodes the payload. It does NOT verify the
   * token's signature or any of its claims, so its result must never be used
   * to make a trust decision. Use validateIdToken() for that. This method
   * remains legitimate for opaque or unverifiable tokens (e.g. the
   * access_token) and as the unverified fallback of non-strict policies.
   *
   * @param string $token
   *   The encoded ID token containing the user data.
   *
   * @return array|string
   *   The parsed JWT token or the original string.
   */
  protected function parseToken(string $token): array|string {
    $parts = explode('.', $token, 3);
    if (count($parts) === 3) {
      $decoded = Json::decode(base64_decode(str_replace(['-', '_'], ['+', '/'], $parts[1])));
      if (is_array($decoded)) {
        return $decoded;
      }
    }
    return $token;
  }

  /**
   * Retrieves and processes a user's profile photo from a given URL.
   *
   * @param string $profilePhotoUrl
   *   The URL of the profile photo to download and process.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user account associated with the profile photo.
   * @param string $scheme
   *   The file system scheme, as defined in the field settings.
   *
   * @return \Drupal\file\FileInterface|null
   *   A file entity representing the saved profile photo, or NULL if the
   *   process failed or the URL is invalid.
   */
  protected function getUserProfilePhoto(
    string $profilePhotoUrl,
    AccountInterface $account,
    string $scheme = 'public',
  ): ?FileInterface {
    // Validate URL scheme and host.
    UrlHelper::setAllowedProtocols(['https', 'http']);
    $imageUrl = UrlHelper::stripDangerousProtocols($profilePhotoUrl);
    if (!UrlHelper::isValid($imageUrl, TRUE)) {
      $this->logger->warning('Invalid or unsafe picture URL provided: @url', ['@url' => $profilePhotoUrl]);
      return NULL;
    }

    try {
      $response = $this->httpClient->request('GET', $imageUrl, [
        'timeout' => 10,
        'connect_timeout' => 5,
        'headers' => [
          'User-Agent' => 'Drupal OpenID Connect',
        ],
        'max_redirects' => 3,
        'allow_redirects' => [
          'protocols' => ['https', 'http'],
        ],
      ]);

      // Check the Content-Type header.
      $content_type = $response->getHeaderLine('Content-Type');
      if (!preg_match('/^image\//i', $content_type)) {
        $this->logger->warning('Picture URL did not return an image content type: @type', ['@type' => $content_type]);
        return NULL;
      }

      $data = $response->getBody()->getContents();

      // Create a temp file and write the downloaded bytes
      // to be able to validate the image is indeed an image.
      $tmp_uri = 'temporary://oidc-temp-' . bin2hex(random_bytes(8));
      $this->fileSystem->saveData($data, $tmp_uri, FileExists::Replace);

      // Ask Drupal to interpret it as an image.
      $image = $this->imageFactory->get($tmp_uri);

      if (!$image instanceof ImageInterface || !$image->isValid()) {
        $this->logger->warning('Picture URL content is not a valid image');
        // Cleanup temp file.
        $this->fileSystem->delete($tmp_uri);
        return NULL;
      }

      // Get the file extension from the image mime type.
      $extension = MimeTypes::getDefault()->getExtensions($image->getMimeType())[0] ?? 'png';
      // Clean up the temporary file.
      $this->fileSystem->delete($tmp_uri);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to fetch picture from @url: @message', [
        '@url' => $imageUrl,
        '@message' => $e->getMessage(),
      ]);

      return NULL;
    }

    return $this->fileRepository->writeData(
      $data,
      sprintf('%s://user-picture--%s.%s', $scheme, $account->uuid(), $extension)
    );
  }

}
