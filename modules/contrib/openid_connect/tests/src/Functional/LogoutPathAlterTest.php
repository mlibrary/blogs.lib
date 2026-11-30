<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Functional;

use Drupal\Tests\BrowserTestBase;

/**
 * Tests provider logout when a site moves core's logout routes.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3291799
 *
 * @group openid_connect
 */
class LogoutPathAlterTest extends BrowserTestBase {

  use OpenIdClientTestTrait;

  const CLIENT_ID = 'test';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'openid_connect',
    'openid_connect_test_hooks',
    'openid_connect_test_logout_path',
    'externalauth',
    'user',
    'block',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests that the moved logout link and form end the provider session.
   */
  public function testMovedLogoutPath(): void {
    $client = $this->createTestClient(self::CLIENT_ID, 'Test OIDC Client');
    $end_session = $client->getPlugin()->getEndpoints()['end_session'];
    $this->placeBlock('system_menu_block:account');
    $this->toggleEndSessionSetting(TRUE);

    $account = $this->createUser();
    $this->container->get('externalauth.authmap')
      ->save($account, 'openid_connect.' . self::CLIENT_ID, $this->randomMachineName());
    \Drupal::state()->set('openid_connect_test_hooks.seed_id_token', 'test-id-token');

    // The link.
    $this->drupalLogin($account);
    $this->drupalGet('user');
    $href = $this->getSession()->getPage()->findLink('Log out')->getAttribute('href');
    $this->assertStringContainsString('/logout?', $href);
    $this->followRedirects(FALSE);
    $this->drupalGet($this->getAbsoluteUrl($href));
    $this->assertStringStartsWith($end_session . '?', $this->getSession()->getResponseHeader('Location'));
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->followRedirects(TRUE);
    $this->drupalResetSession();

    // The confirmation form.
    $this->drupalLogin($account);
    $this->drupalGet('/logout/confirm');
    $this->followRedirects(FALSE);
    $this->submitForm([], 'Log out');
    $this->assertStringStartsWith($end_session . '?', $this->getSession()->getResponseHeader('Location'));
    $this->assertFalse($this->drupalUserIsLoggedIn($account));
    $this->followRedirects(TRUE);
    $this->drupalResetSession();

    // The old path is gone.
    $this->drupalLogin($account);
    $this->drupalGet('/user/logout');
    $this->assertSession()->statusCodeEquals(404);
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
