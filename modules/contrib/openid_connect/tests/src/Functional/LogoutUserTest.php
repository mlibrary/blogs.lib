<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Functional;

use Drupal\Core\Url;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\user\OneTimeAuthentication;
use Drupal\user\UserInterface;

/**
 * Test the login form openid_connect alterations.
 *
 * @group openid_connect
 */
class LogoutUserTest extends OpenIdConnectTestBase {

  use OpenIdClientTestTrait;

  const CLIENT_ID = 'test';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'openid_connect',
    'openid_connect_test_hooks',
    'externalauth',
    'user',
    'block',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The logout url.
   *
   * @var \Drupal\Core\Url
   */
  protected Url $logoutUrl;

  /**
   * The string representation of the logout url.
   *
   * @var string
   */
  protected string $logoutUrlPlain;

  /**
   * The confirmation url.
   *
   * @var \Drupal\Core\Url
   */
  protected Url $logoutConfirmUrl;

  /**
   * The test client.
   *
   * @var \Drupal\openid_connect\OpenIDConnectClientEntityInterface
   */
  protected OpenIDConnectClientEntityInterface $openIdConnectClient;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->openIdConnectClient = $this->createTestClient(self::CLIENT_ID, 'Test OIDC Client');
    $this->placeBlock('system_menu_block:account');
    $this->placeBlock('system_messages_block');
    $this->logoutUrlPlain = '/user/logout';
    $this->logoutUrl = Url::fromRoute('user.logout');
    $this->logoutConfirmUrl = Url::fromRoute('user.logout.confirm');
  }

  /**
   * Confirm CSRF token is required to log out.
   */
  public function testCsrfOnLogout(): void {
    $this->toggleEndSessionSetting(FALSE);
    $account = $this->createUser();
    $this->drupalLogin($account);

    // Test missing csrf token does not log the user out.
    // Assert that the user is shown the confirmation form instead.
    $this->drupalGet($this->logoutUrlPlain);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->addressEquals($this->logoutConfirmUrl);
    // Confirm the cancel link does not logout the user.
    $this->clickLink('Cancel');
    $this->assertTrue($this->drupalUserIsLoggedIn($account));

    // Test invalid csrf token does not log the user out.
    // Also confirm the confirmation form is shown instead.
    $this->drupalGet($this->logoutUrl, ['query' => ['token' => '123']]);
    $this->assertTrue($this->drupalUserIsLoggedIn($account));
    $this->assertSession()->statusCodeEquals(200);
    // Assert the confirmation form is shown.
    $this->assertSession()->addressEquals($this->logoutConfirmUrl);
    // Test the confirmation form.
    $this->submitForm([], 'Log out');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));

    // Test with a valid logout link.
    $this->drupalResetSession();
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
  }

  /**
   * Test the OpenID Redirect settings with the logout confirmation forms.
   */
  public function testOpenIdRedirectOnLogout(): void {
    // Enable end session logout redirect.
    $this->toggleEndSessionSetting(TRUE);
    // Get the endpoint of the client for assertions.
    $endpoints = $this->openIdConnectClient->getPlugin()->getEndpoints();
    $account = $this->createUser();
    // Link the account to the external auth table.
    $authmap = \Drupal::service('externalauth.authmap');
    $authmap->save($account, sprintf('openid_connect.%s', self::CLIENT_ID), $this->randomMachineName());
    // Simulate a login through the provider.
    \Drupal::state()->set('openid_connect_test_hooks.seed_id_token', 'test-id-token');
    \Drupal::state()->set('openid_connect_test_hooks.seed_client_name', self::CLIENT_ID);

    // Confirm a valid logout redirects to the end session endpoint.
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertEndSessionRedirect($endpoints['end_session'], 'test-id-token');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->drupalResetSession();

    // Confirm the logout confirmation form
    // redirects to the end session endpoint.
    $this->drupalLogin($account);
    $this->drupalGet($this->logoutUrlPlain);
    $this->assertSession()->statusCodeEquals(200);
    // Assert the confirmation form is shown.
    $this->assertSession()->addressEquals($this->logoutConfirmUrl);
    // Test the confirmation form.
    $this->submitForm([], 'Log out');
    $this->assertEndSessionRedirect($endpoints['end_session'], 'test-id-token');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->drupalResetSession();

    // Confirm the post logout redirect is passed to the provider.
    $this->setRedirectLogoutUrl('/path/to/redirect');
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertEndSessionRedirect($endpoints['end_session'], 'test-id-token', '/path/to/redirect');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->drupalResetSession();
    \Drupal::state()->delete('openid_connect_test_hooks.seed_id_token');

    // Confirm the regular logout redirect is working.
    $this->toggleEndSessionSetting(FALSE);
    $this->setRedirectLogoutUrl('/path/to/redirect');
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertSession()->addressEquals('/path/to/redirect');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->drupalResetSession();

    // Confirm the end session without an endpoint goes to the redirect url.
    $client = $this->getTestClient(self::CLIENT_ID);
    $this->assertNotNull($client);
    $plugin = $client->getPlugin();
    $clientConfig = $plugin->getConfiguration();
    $clientConfig['end_session_endpoint'] = '';
    $plugin->setConfiguration($clientConfig);
    $client->save();
    $this->toggleEndSessionSetting(TRUE);
    $this->setRedirectLogoutUrl('/path/to/different/redirect');

    $this->drupalLogin($account);
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertSession()->addressEquals('/path/to/different/redirect');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->drupalResetSession();

    // Confirm empty redirects go to the home page.
    $this->toggleEndSessionSetting(FALSE);
    // Set the redirect to an empty string.
    $this->setRedirectLogoutUrl('');
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertSession()->addressEquals(Url::fromRoute('<front>'));
  }

  /**
   * Test a local login of a mapped user does not end the provider session.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3566112
   */
  public function testLocalLoginDoesNotRedirectToProvider(): void {
    $this->toggleEndSessionSetting(TRUE);
    $account = $this->createUser();
    $authmap = \Drupal::service('externalauth.authmap');
    $authmap->save($account, sprintf('openid_connect.%s', self::CLIENT_ID), $this->randomMachineName());

    // Without a redirect, the logout link goes to the home page.
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertSession()->addressEquals(Url::fromRoute('<front>'));
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->drupalResetSession();

    // The logout redirect setting still applies.
    $this->setRedirectLogoutUrl('/path/to/redirect');
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertSession()->addressEquals('/path/to/redirect');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->drupalResetSession();

    // The confirmation form behaves the same.
    $this->drupalLogin($account);
    $this->drupalGet($this->logoutUrlPlain);
    $this->assertSession()->addressEquals($this->logoutConfirmUrl);
    $this->submitForm([], 'Log out');
    $this->assertSession()->addressEquals('/path/to/redirect');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
  }

  /**
   * Test that logged out visitors of the logout pages go to the front page.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3291799
   */
  public function testStaleLogoutLinks(): void {
    $this->toggleEndSessionSetting(TRUE);
    $account = $this->createProviderUser();
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $href = $this->getSession()->getPage()->findLink('Log out')->getAttribute('href');
    $this->drupalGet($this->getAbsoluteUrl($href));
    $this->assertFalse($this->drupalUserIsLoggedIn($account));

    // A second tab or the back button.
    foreach ([$this->getAbsoluteUrl($href), $this->logoutUrlPlain, $this->logoutConfirmUrl] as $url) {
      $this->drupalGet($url);
      $this->assertSession()->addressEquals(Url::fromRoute('<front>'));
      $this->assertSession()->statusCodeEquals(200);
    }
  }

  /**
   * Test that the provider logout wins over "destination".
   *
   * A provider can share the origin of the site.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3291799
   */
  public function testProviderLogoutWinsOverDestination(): void {
    $this->toggleEndSessionSetting(TRUE);
    $account = $this->createProviderUser();
    $client = $this->getTestClient(self::CLIENT_ID);
    $plugin = $client->getPlugin();

    foreach (['http://localhost/endsession', $this->baseUrl . '/idp/end-session'] as $endpoint) {
      $configuration = $plugin->getConfiguration();
      $configuration['end_session_endpoint'] = $endpoint;
      $plugin->setConfiguration($configuration);
      $client->save();

      $this->drupalLogin($account);
      $this->drupalGet('user');
      $href = $this->getSession()->getPage()->findLink('Log out')->getAttribute('href');
      $this->getSession()->getDriver()->getClient()->followRedirects(FALSE);
      // Redirect responses also hold a meta refresh tag.
      $this->maximumMetaRefreshCount = 0;
      $this->drupalGet($this->getAbsoluteUrl($href . '&destination=/user/password'));
      $this->assertSession()->statusCodeEquals(302);
      $this->assertStringStartsWith($endpoint . '?', $this->getSession()->getResponseHeader('Location'));
      $this->assertFalse($this->drupalUserIsLoggedIn($account));
      $this->getSession()->getDriver()->getClient()->followRedirects(TRUE);
      $this->maximumMetaRefreshCount = NULL;
      $this->drupalResetSession();
    }
  }

  /**
   * Test that a one-time login link does not end the provider session.
   *
   * Core logs out the current user before it handles the link.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3291799
   */
  public function testOneTimeLoginDoesNotRedirectToProvider(): void {
    $this->toggleEndSessionSetting(TRUE);
    $account = $this->createProviderUser();
    $this->drupalLogin($account);

    // The link hash includes the last login time.
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $storage->resetCache([$account->id()]);
    $account = $storage->load($account->id());
    $url = class_exists(OneTimeAuthentication::class)
      ? \Drupal::service(OneTimeAuthentication::class)->generateOneTimeLoginUrl($account)
      // Drupal 11.3 and older.
      // @phpstan-ignore function.deprecated
      : user_pass_reset_url($account);
    $this->drupalGet($url);
    $this->assertStringStartsWith($this->baseUrl . '/user/reset/' . $account->id(), $this->getUrl());
    $this->assertSession()->buttonExists('Log in');
  }

  /**
   * Test that the maintenance mode logout does not end the provider session.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3291799
   */
  public function testMaintenanceModeDoesNotRedirectToProvider(): void {
    $this->toggleEndSessionSetting(TRUE);
    $account = $this->createProviderUser();
    $this->drupalLogin($account);

    \Drupal::state()->set('system.maintenance_mode', TRUE);
    $this->drupalGet('user');
    $this->assertStringStartsWith($this->baseUrl . '/user', $this->getUrl());
    $this->assertSession()->statusCodeEquals(503);
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
  }

  /**
   * Creates a user who logs in as if through the provider.
   */
  protected function createProviderUser(): UserInterface {
    $account = $this->createUser();
    \Drupal::service('externalauth.authmap')
      ->save($account, sprintf('openid_connect.%s', self::CLIENT_ID), $this->randomMachineName());
    \Drupal::state()->set('openid_connect_test_hooks.seed_id_token', 'test-id-token');
    return $account;
  }

  /**
   * Assert the browser was redirected to the provider end session endpoint.
   *
   * @param string $endpoint
   *   The expected end session endpoint.
   * @param string $idToken
   *   The expected id_token_hint value.
   * @param string|null $postLogoutPath
   *   The expected path of post_logout_redirect_uri, relative to the site,
   *   or NULL if not expected.
   */
  protected function assertEndSessionRedirect(string $endpoint, string $idToken, ?string $postLogoutPath = NULL): void {
    $url = parse_url($this->getUrl());
    $expected = parse_url($endpoint);
    $this->assertSame($expected['scheme'] . '://' . $expected['host'] . $expected['path'], $url['scheme'] . '://' . $url['host'] . $url['path']);
    parse_str($url['query'] ?? '', $query);
    $this->assertSame($idToken, $query['id_token_hint'] ?? NULL);
    if ($postLogoutPath === NULL) {
      $this->assertArrayNotHasKey('post_logout_redirect_uri', $query);
    }
    else {
      $this->assertSame($this->baseUrl . $postLogoutPath, $query['post_logout_redirect_uri'] ?? NULL);
    }
  }

  /**
   * Test logout of a user connected to multiple clients.
   *
   * The client recorded in the session at login selects the end session
   * endpoint, also after the user disconnected it or all clients. Without a
   * recorded client, no provider session is ended.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3518675
   */
  public function testLogoutWithMultipleClients(): void {
    $this->toggleEndSessionSetting(TRUE);
    $state = \Drupal::state();

    $endpoints_a = $this->createTestClient('client_a', 'Client A')->getPlugin()->getEndpoints();
    $endpoints_b = $this->createTestClient('client_b', 'Client B')->getPlugin()->getEndpoints();
    $this->assertNotEquals($endpoints_a['end_session'], $endpoints_b['end_session']);

    $account = $this->createUser();
    $authmap = \Drupal::service('externalauth.authmap');
    $authmap->save($account, 'openid_connect.client_a', $this->randomMachineName());
    $authmap->save($account, 'openid_connect.client_b', $this->randomMachineName());
    $state->set('openid_connect_test_hooks.seed_id_token', 'test-id-token');

    foreach (['client_a' => $endpoints_a, 'client_b' => $endpoints_b] as $client_id => $endpoints) {
      $state->set('openid_connect_test_hooks.seed_client_name', $client_id);
      $this->drupalLogin($account);
      $this->drupalGet('user');
      $this->getSession()->getPage()->clickLink('Log out');
      $this->assertEndSessionRedirect($endpoints['end_session'], 'test-id-token');
      $this->assertFalse($this->drupalUserIsLoggedIn($account));
      $this->drupalResetSession();
    }

    // The session client ends its provider session, also after the user
    // disconnected it.
    $state->set('openid_connect_test_hooks.seed_client_name', 'client_a');
    $this->drupalLogin($account);
    $authmap->delete((int) $account->id(), 'openid_connect.client_a');
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertEndSessionRedirect($endpoints_a['end_session'], 'test-id-token');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->drupalResetSession();

    // The same applies after the user disconnected all clients.
    $state->set('openid_connect_test_hooks.seed_client_name', 'client_b');
    $this->drupalLogin($account);
    $authmap->delete((int) $account->id());
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertEndSessionRedirect($endpoints_b['end_session'], 'test-id-token');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->drupalResetSession();
    $authmap->save($account, 'openid_connect.client_a', $this->randomMachineName());
    $authmap->save($account, 'openid_connect.client_b', $this->randomMachineName());

    // Without a recorded client, the client used for the login is unknown.
    // Core's logout response applies, not the logout redirect.
    $state->delete('openid_connect_test_hooks.seed_client_name');
    $this->setRedirectLogoutUrl('/path/to/redirect');
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $this->getSession()->getPage()->clickLink('Log out');
    $this->assertSession()->addressEquals('/');
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
  }

}
