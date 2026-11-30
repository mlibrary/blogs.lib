<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Functional;

use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;

/**
 * Tests logout through core's routes with openid_connect_windows_aad.
 *
 * The module is a development dependency. These tests guard its logout alter
 * hook and its front-channel sign out route.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3291799
 *
 * @group openid_connect
 */
class WindowsAadLogoutTest extends BrowserTestBase {

  use OpenIdClientTestTrait;

  const CLIENT_ID = 'aad';

  const END_SESSION = 'https://login.microsoftonline.com/common/oauth2/v2.0/logout';

  /**
   * The post logout path.
   */
  const POST_LOGOUT_PATH = '/user/login';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'openid_connect',
    'openid_connect_test_hooks',
    'externalauth',
    'user',
    'block',
    'key',
    'openid_connect_windows_aad',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createWindowsAadClient(self::CLIENT_ID);
    $this->placeBlock('system_menu_block:account');
    $this->toggleEndSessionSetting(TRUE);
    $this->setRedirectLogoutUrl(self::POST_LOGOUT_PATH);
  }

  /**
   * Tests that the Windows AAD hook adds "logout_hint" to the provider logout.
   *
   * The hook only changes a TrustedRedirectResponse, and it appends to the end
   * session URL. The "state" must survive it.
   */
  public function testLogoutHint(): void {
    $account = $this->loginProviderUser([self::CLIENT_ID], self::CLIENT_ID);
    $this->drupalGet('/user/logout/confirm', ['query' => ['destination' => $this->getDestination('/user/password')]]);
    $this->followRedirects(FALSE);
    $this->submitForm([], 'Log out');

    $this->assertSession()->statusCodeEquals(302);
    $location = $this->getSession()->getResponseHeader('Location');
    $this->assertStringStartsWith(self::END_SESSION . '?', $location);
    parse_str(parse_url($location, PHP_URL_QUERY), $query);
    $this->assertSame($this->buildIdToken(), $query['id_token_hint']);
    $this->assertSame('aad-login-hint', $query['logout_hint']);
    $this->assertSame($this->buildUrl(self::POST_LOGOUT_PATH), $query['post_logout_redirect_uri']);
    $this->assertArrayHasKey('state', $query);
    $this->assertFalse($this->drupalUserIsLoggedIn($account));

    // The provider returns "state" to the post logout URI.
    $this->followRedirects(TRUE);
    $this->drupalGet($query['post_logout_redirect_uri'], ['query' => ['state' => $query['state']]]);
    $this->assertSession()->addressEquals('/user/password');
  }

  /**
   * Tests that the front-channel sign out is not sent to the provider.
   *
   * Entra ID calls the sign out URL after a logout in another application. It
   * expects an empty response, not a redirect back to its end session page.
   */
  public function testFrontChannelSignout(): void {
    $account = $this->loginProviderUser([self::CLIENT_ID], self::CLIENT_ID);
    $this->followRedirects(FALSE);
    $this->drupalGet('/openid-connect/windows_aad/signout');

    $this->assertSession()->statusCodeEquals(200);
    $this->assertNull($this->getSession()->getResponseHeader('Location'));
    $this->assertSame('', $this->getSession()->getPage()->getContent());
    // The module ended the session, so the request reached its sign out code.
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
  }

  /**
   * Tests a logout through core's route when the login client is unknown.
   *
   * The Windows AAD hook loads the client from $context['client'] without a
   * NULL check. The hook must not run, and core's logout response applies.
   *
   * @dataProvider providerUnknownClient
   */
  public function testUnknownClient(?string $destination, string $expected): void {
    $this->createWindowsAadClient('aad_other');
    $account = $this->loginProviderUser([self::CLIENT_ID, 'aad_other'], NULL);
    $this->drupalGet('user');
    $href = $this->getSession()->getPage()->findLink('Log out')->getAttribute('href');
    if ($destination !== NULL) {
      $href .= '&destination=' . urlencode($this->getDestination($destination));
    }

    $this->followRedirects(FALSE);
    $this->drupalGet($this->getAbsoluteUrl($href));
    $this->assertSession()->statusCodeEquals(302);
    $this->assertSame($this->buildUrl($expected), $this->getAbsoluteUrl($this->getSession()->getResponseHeader('Location')));
    $this->assertFalse($this->drupalUserIsLoggedIn($account));

    $this->followRedirects(TRUE);
    $this->drupalGet($this->buildUrl($expected));
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Data provider for testUnknownClient().
   */
  public static function providerUnknownClient(): array {
    return [
      // Core redirects to the front page, not to the logout redirect.
      'front page' => [NULL, '<front>'],
      // Core applies the destination.
      'destination' => ['/user/password', '/user/password'],
    ];
  }

  /**
   * Returns a destination as core builds it, with the base path.
   *
   * Core treats a destination that starts with "/" as relative to the host,
   * so it must hold the base path when the site is in a subdirectory.
   *
   * @param string $path
   *   The path, without the base path.
   */
  protected function getDestination(string $path): string {
    return Url::fromUserInput($path)->toString();
  }

  /**
   * Creates a Windows AAD client with an end session endpoint.
   */
  protected function createWindowsAadClient(string $id): void {
    \Drupal::entityTypeManager()->getStorage('openid_connect_client')->create([
      'id' => $id,
      'label' => $id,
      'plugin' => 'windows_aad',
      'settings' => [
        'client_id' => 'aad-client-id',
        'client_secret' => 'aad_client_secret',
        'authorization_endpoint_wa' => 'https://login.microsoftonline.com/common/oauth2/v2.0/authorize',
        'token_endpoint_wa' => 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
        'userinfo_endpoint_wa' => '',
        'end_session_endpoint' => self::END_SESSION,
        'userinfo_graph_api_wa' => 0,
        'subject_key' => 'sub',
      ],
    ])->save();
  }

  /**
   * Logs in a user as if through Windows AAD.
   *
   * @param string[] $mappedClients
   *   The client IDs the user is mapped to.
   * @param string|null $sessionClient
   *   The client recorded in the session, or NULL for none.
   */
  protected function loginProviderUser(array $mappedClients, ?string $sessionClient): UserInterface {
    $account = $this->createUser();
    foreach ($mappedClients as $client_id) {
      \Drupal::service('externalauth.authmap')
        ->save($account, 'openid_connect.' . $client_id, $this->randomMachineName());
    }
    $state = \Drupal::state();
    $state->set('openid_connect_test_hooks.seed_id_token', $this->buildIdToken());
    if ($sessionClient !== NULL) {
      $state->set('openid_connect_test_hooks.seed_client_name', $sessionClient);
    }
    $this->drupalLogin($account);
    return $account;
  }

  /**
   * Builds an ID token with a "login_hint" claim.
   *
   * The Windows AAD hook parses the token without checking the signature.
   */
  protected function buildIdToken(): string {
    $encode = static fn (array $data): string => rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');
    $claims = ['sub' => 'aad-user', 'login_hint' => 'aad-login-hint'];
    return $encode(['alg' => 'RS256', 'typ' => 'JWT']) . '.' . $encode($claims) . '.c2ln';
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
