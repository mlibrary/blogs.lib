<?php

/**
 * @file
 * Documentation for OpenID Connect module APIs.
 */

/* @noinspection PhpUnnecessaryFullyQualifiedNameInspection */
/* @noinspection PhpUnused */

use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\externalauth\Exception\ExternalAuthRegisterException;
use Drupal\user\UserInterface;

/**
 * Modify the list of claims.
 *
 * @param array $claims
 *   A array of claims.
 *
 * @ingroup openid_connect_api
 */
function hook_openid_connect_claims_alter(array &$claims) {
  $claims['custom_claim'] = [
    'scope' => 'profile',
    'title' => 'Custom Claim',
    'type' => 'string',
    'description' => 'A custom claim from provider',
  ];
}

/**
 * Alter the OpenID Connect client plugins information.
 *
 * This hook is called after all OpenID Connect client plugins were
 * discovered.
 *
 * Popular use cases for this hook are programmatically adding plugin
 * definitions or overriding methods of existing plugins by changing their
 * plugin class to a custom class.
 *
 * @param array $client_info
 *   An array of client information.
 *
 * @ingroup openid_connect_api
 */
function hook_openid_connect_client_info_alter(array &$client_info) {
  $client_info['generic'] = [
    'id' => 'generic',
    'label' => [
      'string' => 'Generic',
      'translatableMarkup' => NULL,
      'options' => [],
      'stringTranslation' => NULL,
      'arguments' => [],
    ],
    'class' => 'Drupal\openid_connect\Plugin\OpenIDConnectClient\Generic',
    'provider' => 'openid_connect',
  ];
}

/**
 * Alter the user properties to be ignored for mapping.
 *
 * This hook is called before OpenID Connect maps the user information from the
 * identity provider with the Drupal user account.
 *
 * A popular use for this hook is to prevent properties from being mapped for
 * certain identity providers, or to allow mapping a property that is ignored
 * by default, such as the username ('name').
 *
 * The hook is invoked in two places. To map a claim to a property that is
 * ignored by default, remove the property from the list in both:
 * - The settings form, with an empty $context. Only properties that are not
 *   ignored get a field in the "User claims mapping" section.
 * - Saving user information after authorization, with the full $context. A
 *   property that is not ignored is updated if a claim is mapped to it. This
 *   happens for new accounts, for existing accounts connected by email on
 *   their first login, and on every login when "Save user claims on every
 *   login" is enabled.
 *
 * Mapped values are copied to the account without further validation. For
 * example, a username that is already used by another account makes saving
 * the account fail, so none of the mapped properties are stored. The email
 * address ('mail') is the exception: an address that is already used by
 * another account is skipped and a warning is logged, and the other mapped
 * properties are still stored.
 *
 * @param array $properties_to_skip
 *   A list of the names of the user properties to skip, for example
 *   ['uid', 'uuid', 'name', ...]. The array is not keyed by property name,
 *   so remove a property by its value, for example with array_diff(), and add
 *   one by appending it.
 * @param array $context
 *   An empty array for the OpenID Connect settings form, or an associative
 *   array with context information, if the hook is invoked during user
 *   authorization:
 *   - tokens:         An array of tokens.
 *   - user_data:      An array of user and session data from the ID token.
 *   - userinfo:       An array of user information from the userinfo endpoint.
 *   - plugin_id:      The ID of the OpenID Connect client entity, for example
 *     'my_client'. This is not the ID of the client plugin.
 *   - sub:            The remote user identifier.
 *   - id_token_verified: Whether the id_token was verified. See
 *     hook_openid_connect_pre_authorize().
 *   - id_token_policy:   The client's id_token verification policy.
 *
 * @ingroup openid_connect_api
 */
function hook_openid_connect_user_properties_ignore_alter(array &$properties_to_skip, array $context) {
  // Allow a claim to be mapped to the username, but only update it for users
  // of the 'my_client' client. The settings form passes an empty $context.
  if (empty($context) || ($context['plugin_id'] ?? NULL) === 'my_client') {
    $properties_to_skip = array_diff($properties_to_skip, ['name']);
  }

  // Never map a claim to a custom field.
  $properties_to_skip[] = 'field_internal_notes';
}

/**
 * Alter the user information provided by the identity provider.
 *
 * This hook is called after the user information has been fetched from the
 * identity provider's userinfo endpoint, and before authorization or
 * connecting a user takes place.
 *
 * Popular use cases for this hook are providing additional user information,
 * or 'translating' information from a format used by the identity provider
 * to a format that can be used by the OpenID Connect claim mapping.
 *
 * @param array $userinfo
 *   Array of returned user information from the identity provider.
 * @param array $context
 *   An associative array with context information:
 *   - tokens:      An array of tokens.
 *   - user_data:   An array of user and session information from the ID token.
 *   - plugin_id:   The ID of the client entity.
 *   - id_token_verified: Whether the id_token was verified. See
 *     hook_openid_connect_pre_authorize().
 *   - id_token_policy:   The client's id_token verification policy.
 *
 * @ingroup openid_connect_api
 */
function hook_openid_connect_userinfo_alter(array &$userinfo, array $context) {
  // Add some custom information.
  if ($context['plugin_id'] == 'generic') {
    $userinfo['my_info'] = [
      'full_name' => $userinfo['first_name'] . ' ' . $userinfo['last_name'],
      'remarks' => 'Information provided by generic client plugin.',
    ];
  }
}

/**
 * OpenID Connect pre authorize hook.
 *
 * This hook runs before a user is authorized and before any claim mappings
 * take place. It runs when a user logs in, and when the logged-in user
 * connects their account on the Connected accounts page.
 *
 * Popular use cases for this hook are overriding the user account that shall
 * be authorized, or checking certain constraints before authorization and
 * distinctively allowing/denying authorization for the given account.
 *
 * $account is not the current user. It is the account mapped to the remote
 * "sub" for this client, or FALSE when no account is mapped. The module looks
 * for an account with the same email address only after this hook ran, so
 * such an account is not passed here.
 *
 * When an implementation returns FALSE, the login is denied, whatever other
 * implementations return. Otherwise, the first account returned is used
 * instead of $account. A login with that account skips the email match and
 * the registration of a new account. It is still denied if the account is
 * blocked. When the current user connects their account, an account other
 * than the current user is rejected.
 *
 * A returned account is logged in, but it is not linked to the remote "sub".
 * Without a link, later logins do not find the account unless this hook
 * returns it again, and the account is not listed as a connected account.
 * Logout does not need the link: the session records the client used for
 * the login. To link it, call the externalauth service from
 * hook_openid_connect_post_authorize(). Do not link from this hook: another
 * implementation can still deny the login, and blocked accounts are rejected
 * after this hook runs. See hook_openid_connect_post_authorize() for when
 * that hook runs, and for an example.
 *
 * The context tells whether the id_token was verified. With the Strict
 * policy, a login with an id_token that fails verification is denied before
 * any hook runs, so $context['id_token_verified'] is always TRUE. With the
 * Warn policy it is FALSE when verification failed. With the Disabled
 * policy it is always FALSE. When it is FALSE, the claims in "user_data" and
 * "sub" were not verified. Anyone who can change the token response can
 * forge them. Act on unverified claims only for providers you trust, as with
 * the "Automatically connect existing users" setting.
 *
 * Plain OAuth 2.0 clients, such as GitHub, have no id_token, so their policy
 * is NULL. Their user information comes from the provider's API.
 *
 * @param \Drupal\user\UserInterface|false $account
 *   The account mapped to the remote "sub" for this client, or FALSE if no
 *   account is mapped.
 * @param array $context
 *   An associative array with context information:
 *   - tokens:         An array of tokens.
 *   - user_data:      An array of user and session data.
 *   - userinfo:       An array of user information.
 *   - plugin_id:      The ID of the client entity.
 *   - sub:            The remote user identifier.
 *   - account:        The same value as $account.
 *   - id_token_verified: TRUE when the id_token signature and claims were
 *     verified, FALSE otherwise.
 *   - id_token_policy:   The client's id_token verification policy, a
 *     \Drupal\openid_connect\IdTokenVerificationPolicy case, or NULL for a
 *     client without id_token.
 *
 * @return \Drupal\user\UserInterface|bool
 *   An account to authorize instead of $account, FALSE to deny the login, or
 *   TRUE to allow it with $account. TRUE does not override a FALSE returned
 *   by another implementation.
 *
 * @ingroup openid_connect_api
 */
function hook_openid_connect_pre_authorize($account, array $context) {
  // Deny logins with an id_token that was not verified.
  if (empty($context['id_token_verified']) && isset($context['id_token_policy'])) {
    return FALSE;
  }

  // Allow access only for users with the role 'elevated'.
  if (($account && $account->hasRole('elevated')) || (
    $context['plugin_id'] == 'generic'
    && isset($context['userinfo']['roles'])
    && in_array('elevated', $context['userinfo']['roles'])
  )) {
    return TRUE;
  }

  // Deny all other users.
  return FALSE;
}

/**
 * OpenID Connect post authorize hook.
 *
 * This hook runs after a user has been authorized and claims have been mapped
 * to the user's account.
 *
 * A popular use case for this hook is saving tokens and additional identity
 * provider related information to the user's Drupal session (private temp
 * store).
 *
 * This hook runs in two cases:
 * - After a login succeeded. It does not run when a login is denied, or when
 *   the account is blocked.
 * - After the logged-in user connected their account on the Connected
 *   accounts page. No login takes place, and the module does not check
 *   whether the account is blocked. When hook_openid_connect_pre_authorize()
 *   returns the current user, the module does not link the account.
 *
 * Another use case is linking an account returned by
 * hook_openid_connect_pre_authorize() to the remote "sub", as the example
 * below does. A link stays until it is removed, so link only accounts selected
 * from claims that identify their owner. A verified id_token shows that the
 * claims come from the provider. It does not show that the provider verified
 * the email address.
 *
 * Check for existing mappings first: linkExistingAccount() replaces a mapping
 * of the account to another "sub" for the same provider. The checks are not
 * atomic: a concurrent request can create a mapping between the checks and
 * the link, and the link then replaces it or fails on the unique "sub" key.
 * The module's own linking has the same limit.
 *
 * OIDC Core allows a "sub" of up to 255 characters. The authmap stores up to
 * 128, so linkExistingAccount() throws an exception for a longer "sub". The
 * login is already complete when this hook runs, so catch the exception.
 *
 * @param \Drupal\user\UserInterface $account
 *   User account object of the authorized user.
 * @param array $context
 *   An associative array with context information:
 *   - tokens:         An array of tokens.
 *   - user_data:      An array of user and session data.
 *   - userinfo:       An array of user information.
 *   - plugin_id:      The ID of the client entity.
 *   - sub:            The remote user identifier.
 *   - is_new:         Whether the account was created during authorization.
 *   - id_token_verified: Whether the id_token was verified. See
 *     hook_openid_connect_pre_authorize().
 *   - id_token_policy:   The client's id_token verification policy.
 *
 * @ingroup openid_connect_api
 */
function hook_openid_connect_post_authorize(UserInterface $account, array $context) {
  // Link only active accounts selected from verified claims. A client without
  // an id_token, such as GitHub, has no policy.
  if ($account->isBlocked()
    || (empty($context['id_token_verified']) && isset($context['id_token_policy']))) {
    return;
  }

  // "plugin_id" holds the ID of the client entity. Some clients, such as
  // GitHub, provide a numeric "sub".
  $provider = 'openid_connect.' . $context['plugin_id'];
  $sub = (string) $context['sub'];
  /** @var \Drupal\externalauth\AuthmapInterface $authmap */
  $authmap = \Drupal::service('externalauth.authmap');

  // Never replace a mapping. The "sub" may belong to another account, or this
  // account may be linked to another "sub". Accounts that were loaded by their
  // "sub", created, or connected by email are already mapped.
  if ($authmap->getUid($sub, $provider) !== FALSE
    || $authmap->get((int) $account->id(), $provider) !== FALSE) {
    return;
  }

  try {
    \Drupal::service('externalauth.externalauth')
      ->linkExistingAccount($sub, $provider, $account);
  }
  catch (ExternalAuthRegisterException $e) {
    \Drupal::logger('my_module')->error('Could not link user @uid: @message', [
      '@uid' => $account->id(),
      '@message' => $e->getMessage(),
    ]);
  }
}

/**
 * Userinfo claim alter hook.
 *
 * This hook runs for every IdP provided userinfo claim mapped to a user
 * property, just before the OpenID Connect module maps its value to the
 * user property.
 *
 * A popular use for this hook is preprocessing claim values from a certain
 * IdP to match the property type of the target user property.
 *
 * @param mixed $claim_value
 *   The claim value.
 * @param array $context
 *   An context array containing:
 *   - claim:            The current claim.
 *   - property_name:    The property the claim is mapped to.
 *   - property_type:    The property type the claim is mapped to.
 *   - userinfo_mapping: The complete userinfo mapping.
 *   - tokens:           Array of original tokens.
 *   - user_data:        Array of user and session data from the ID token.
 *   - userinfo:         Array of user information from the userinfo endpoint.
 *   - plugin_id:        The ID of the client entity.
 *   - sub:              The remote user identifier.
 *   - is_new:           Whether the account was created during authorization.
 *   - id_token_verified: Whether the id_token was verified. See
 *     hook_openid_connect_pre_authorize().
 *   - id_token_policy:   The client's id_token verification policy.
 */
function hook_openid_connect_userinfo_claim_alter(&$claim_value, array $context) {
  // Alter only, when the claim comes from the 'generic' identity provider and
  // the property is 'telephone'.
  if (
    $context['plugin_id'] != 'generic'
    || $context['property_name'] != 'telephone'
  ) {
    return;
  }

  // Replace international number indicator with double zero.
  $claim_value = str_replace('+', '00', $claim_value);
}

/**
 * Save userinfo hook.
 *
 * This hook runs after the claim mappings have been applied by the OpenID
 * Connect module, but before the account will be saved.
 *
 * A popular use case for this hook is mapping additional information like
 * user roles or other complex claims provided by the identity provider, that
 * the OpenID Connect module has no mapping mechanisms for.
 *
 * @param \Drupal\user\UserInterface $account
 *   A user account object.
 * @param array $context
 *   An associative array with context information:
 *   - tokens:         Array of original tokens.
 *   - user_data:      Array of user and session data from the ID token.
 *   - userinfo:       Array of user information from the userinfo endpoint.
 *   - plugin_id:      The ID of the client entity.
 *   - sub:            The remote user identifier.
 *   - is_new:         Whether the account was created during authorization.
 *   - id_token_verified: Whether the id_token was verified. See
 *     hook_openid_connect_pre_authorize().
 *   - id_token_policy:   The client's id_token verification policy.
 *
 * @ingroup openid_connect_api
 */
function hook_openid_connect_userinfo_save(UserInterface $account, array $context) {
  // Update only when the required information is available.
  if (
    $context['plugin_id'] != 'generic'
    || empty($context['userinfo']['my_info'])
  ) {
    return;
  }

  // Note: For brevity, this example does not validate field
  // types, nor does it implement error handling.
  $my_info = $context['userinfo']['my_info'];
  foreach ($my_info as $key => $value) {
    $account->set('field_' . $key, $value);
  }
}

/**
 * Alter the redirect response on logout.
 *
 * @param array $response
 *   The response to alter and client ID.
 * @param array $context
 *   An associative array with context information:
 *   - client:   The client identifier.
 */
function hook_openid_connect_redirect_logout_alter(array &$response, array $context) {
  if (isset($response['response']) && isset($context['client'])) {
    if ($response['response'] instanceof TrustedRedirectResponse) {
      $response['response']->setTrustedTargetUrl($response['response']->getTargetUrl() . '&client=' . $context['client']);
    }
  }
}
