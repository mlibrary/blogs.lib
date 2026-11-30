<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Functional;

use Drupal\Tests\BrowserTestBase;

/**
 * Tests the OpenID Connect settings form.
 *
 * @group openid_connect
 */
class AdminSettingsFormTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'openid_connect',
    'externalauth',
    'file',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests the OpenID Connect settings form.
   */
  public function testSettingsForm(): void {
    // Assert the route is protected.
    $this->drupalGet('/admin/config/people/openid-connect/settings');
    $this->assertSession()->statusCodeEquals(403);

    $account = $this->createUser(['administer openid connect clients']);
    $this->drupalLogin($account);

    // Confirm the client overview is accessible.
    $this->drupalGet('/admin/config/people/openid-connect/settings');
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Tests saving the settings form when no custom roles exist.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3558612
   */
  public function testSubmitWithoutCustomRoles(): void {
    // Log in as the root user so no custom role is created, leaving the role
    // mappings fieldset without any elements.
    $this->drupalLogin($this->rootUser);
    $roles = $this->container->get('entity_type.manager')
      ->getStorage('user_role')
      ->loadMultiple();
    $this->assertSame(['anonymous', 'authenticated'], array_keys($roles));

    $this->drupalGet('/admin/config/people/openid-connect/settings');
    $this->assertSession()->fieldNotExists('role_mappings[administrator]');
    $this->submitForm(['redirect_login' => '/user'], 'Save configuration');
    $this->assertSession()->statusMessageContains('The configuration options have been saved.', 'status');

    $config = $this->config('openid_connect.settings');
    $this->assertSame('/user', $config->get('redirect_login'));
    $this->assertSame([], $config->get('role_mappings'));
  }

  /**
   * Tests saving role mappings through the settings form.
   */
  public function testSubmitWithRoleMappings(): void {
    $role = $this->drupalCreateRole([], 'editor');
    $this->drupalLogin($this->rootUser);

    $this->drupalGet('/admin/config/people/openid-connect/settings');
    $this->submitForm([
      "role_mappings[$role]" => 'editors "content editor"',
    ], 'Save configuration');
    $this->assertSession()->statusMessageContains('The configuration options have been saved.', 'status');

    $this->assertSame(
      [$role => ['editors', 'content editor']],
      $this->config('openid_connect.settings')->get('role_mappings'),
    );
  }

}
