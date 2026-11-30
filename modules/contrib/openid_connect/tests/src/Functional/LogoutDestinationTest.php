<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Functional;

use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;

/**
 * Tests the "destination" query parameter on logout.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3291799
 *
 * @group openid_connect
 */
class LogoutDestinationTest extends BrowserTestBase {

  use OpenIdClientTestTrait;

  const CLIENT_ID = 'test';

  /**
   * The post logout path. No route serves it.
   */
  const POST_LOGOUT_PATH = '/path/to/redirect';

  /**
   * The destination used by the tests, without the base path.
   */
  const DESTINATION = '/user/password';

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
   * The end session endpoint of the test client.
   */
  protected string $endSession;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $client = $this->createTestClient(self::CLIENT_ID, 'Test OIDC Client');
    $this->endSession = $client->getPlugin()->getEndpoints()['end_session'];
    $this->placeBlock('system_menu_block:account');
    $this->toggleEndSessionSetting(TRUE);
    $this->setRedirectLogoutUrl(self::POST_LOGOUT_PATH);
  }

  /**
   * Tests the destination round trip through the provider via the link.
   */
  public function testProviderLogoutLink(): void {
    $account = $this->loginProviderUser();
    $this->logOutWithoutFollowing($this->getLogoutHref(), $this->getDestination());
    $query = $this->assertProviderRedirect();
    $this->assertFalse($this->drupalUserIsLoggedIn($account));

    $this->assertSame($this->baseUrl . self::POST_LOGOUT_PATH, $query['post_logout_redirect_uri']);
    $this->assertArrayHasKey('state', $query);

    // The provider sends the user back with "state".
    $this->followRedirects(TRUE);
    $this->drupalGet($query['post_logout_redirect_uri'], ['query' => ['state' => $query['state']]]);
    $this->assertSession()->addressEquals(self::DESTINATION);
  }

  /**
   * Tests that the "state" can be reused until it expires.
   *
   * Reuse is harmless: the destination is local and the token expires.
   */
  public function testStateReuse(): void {
    $this->loginProviderUser();
    $this->logOutWithoutFollowing($this->getLogoutHref(), $this->getDestination());
    $query = $this->assertProviderRedirect();
    $this->followRedirects(TRUE);

    foreach ([1, 2] as $attempt) {
      $this->drupalGet($query['post_logout_redirect_uri'], ['query' => ['state' => $query['state']]]);
      $this->assertSession()->addressEquals(self::DESTINATION);
    }
  }

  /**
   * Tests the destination round trip through the confirmation form.
   */
  public function testProviderLogoutConfirmForm(): void {
    $account = $this->loginProviderUser();
    $this->drupalGet('/user/logout/confirm', ['query' => ['destination' => $this->getDestination()]]);
    $this->followRedirects(FALSE);
    $this->submitForm([], 'Log out');
    $query = $this->assertProviderRedirect();
    $this->assertFalse($this->drupalUserIsLoggedIn($account));

    $this->followRedirects(TRUE);
    $this->drupalGet($query['post_logout_redirect_uri'], ['query' => ['state' => $query['state']]]);
    $this->assertSession()->addressEquals(self::DESTINATION);
  }

  /**
   * Tests that the provider logout wins when the provider cannot return.
   */
  public function testProviderLogoutWithoutPostLogoutRedirect(): void {
    $this->setRedirectLogoutUrl('');
    $this->loginProviderUser();
    $this->logOutWithoutFollowing($this->getLogoutHref(), $this->getDestination());
    $query = $this->assertProviderRedirect();
    $this->assertArrayNotHasKey('post_logout_redirect_uri', $query);
    $this->assertArrayNotHasKey('state', $query);
  }

  /**
   * Tests that an invalid "state" does not redirect.
   */
  public function testInvalidState(): void {
    $this->drupalGet('/user/login', ['query' => ['state' => 'abc.def']]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->addressEquals('/user/login');
  }

  /**
   * Tests that core applies the destination when the provider is not used.
   *
   * @dataProvider providerLocalLogout
   */
  public function testLocalLogout(bool $endSessionEnabled, bool $isMapped, bool $hasIdToken): void {
    $this->toggleEndSessionSetting($endSessionEnabled);
    $account = $this->createUser();
    if ($isMapped) {
      $this->container->get('externalauth.authmap')
        ->save($account, 'openid_connect.' . self::CLIENT_ID, $this->randomMachineName());
    }
    if ($hasIdToken) {
      \Drupal::state()->set('openid_connect_test_hooks.seed_id_token', 'test-id-token');
    }
    $this->drupalLogin($account);

    $this->drupalGet($this->getAbsoluteUrl($this->getLogoutHref() . '&destination=' . urlencode($this->getDestination())));
    $this->assertSession()->addressEquals(self::DESTINATION);
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
  }

  /**
   * Data provider for testLocalLogout().
   */
  public static function providerLocalLogout(): array {
    return [
      'user without a connected account' => [TRUE, FALSE, TRUE],
      'connected user who logged in with a password' => [TRUE, TRUE, FALSE],
      'end session disabled' => [FALSE, TRUE, TRUE],
    ];
  }

  /**
   * Returns the destination as core builds it, with the base path.
   *
   * Core treats a destination that starts with "/" as relative to the host,
   * so it must hold the base path when the site is in a subdirectory.
   */
  protected function getDestination(): string {
    return Url::fromUserInput(self::DESTINATION)->toString();
  }

  /**
   * Logs in a user as if through the provider.
   */
  protected function loginProviderUser(): UserInterface {
    $account = $this->createUser();
    $this->container->get('externalauth.authmap')
      ->save($account, 'openid_connect.' . self::CLIENT_ID, $this->randomMachineName());
    \Drupal::state()->set('openid_connect_test_hooks.seed_id_token', 'test-id-token');
    $this->drupalLogin($account);
    return $account;
  }

  /**
   * Returns the href of the "Log out" link, with its CSRF token.
   */
  protected function getLogoutHref(): string {
    $this->drupalGet('user');
    $link = $this->getSession()->getPage()->findLink('Log out');
    $this->assertNotNull($link);
    return $link->getAttribute('href');
  }

  /**
   * Requests a logout link and stops at the first redirect.
   */
  protected function logOutWithoutFollowing(string $href, string $destination): void {
    $this->followRedirects(FALSE);
    $this->drupalGet($this->getAbsoluteUrl($href . '&destination=' . urlencode($destination)));
  }

  /**
   * Asserts a redirect to the end session endpoint and returns its query.
   */
  protected function assertProviderRedirect(): array {
    $this->assertSession()->statusCodeEquals(302);
    $location = $this->getSession()->getResponseHeader('Location');
    $this->assertStringStartsWith($this->endSession . '?', $location);
    parse_str(parse_url($location, PHP_URL_QUERY), $query);
    $this->assertSame('test-id-token', $query['id_token_hint']);
    return $query;
  }

  /**
   * Turns following of redirects on or off.
   */
  protected function followRedirects(bool $follow): void {
    $this->getSession()->getDriver()->getClient()->followRedirects($follow);
    // Redirect responses also hold a meta refresh tag.
    $this->maximumMetaRefreshCount = $follow ? NULL : 0;
  }

}
