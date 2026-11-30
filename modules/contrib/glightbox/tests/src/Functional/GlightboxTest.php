<?php

declare(strict_types=1);

namespace Drupal\Tests\glightbox\Functional;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;

/**
 * Test glightbox.
 *
 * @group glightbox
 */
#[Group('glightbox')]
#[RunTestsInSeparateProcesses]
final class GlightboxTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['glightbox', 'glightbox_inline'];

  /**
   * Test installation and setup of module.
   */
  public function testGlightbox(): void {
    $admin_user = $this->drupalCreateUser(['administer site configuration']);
    $this->drupalLogin($admin_user);
    $this->drupalGet(Url::fromRoute('glightbox.admin_settings'));
    $this->assertSession()->pageTextContains('GLightbox settings');
  }

  /**
   * Tests saving the skin option on the settings form.
   */
  public function testSkinSetting(): void {
    $admin_user = $this->drupalCreateUser(['administer site configuration']);
    $this->drupalLogin($admin_user);
    $this->drupalGet(Url::fromRoute('glightbox.admin_settings'));
    $this->assertSession()->fieldValueEquals('glightbox_skin', 'clean');

    $this->submitForm(['glightbox_skin' => 'dark'], 'Save configuration');
    $this->assertSession()->fieldValueEquals('glightbox_skin', 'dark');
    $this->assertSame('dark', $this->config('glightbox.settings')->get('custom.skin'));

    $this->submitForm(['glightbox_skin' => 'dark skin'], 'Save configuration');
    $this->assertSession()->pageTextContains('The skin may only contain letters, numbers, hyphens and underscores.');
    $this->assertSame('dark', $this->config('glightbox.settings')->get('custom.skin'));

    $this->submitForm(['glightbox_skin' => ''], 'Save configuration');
    $this->assertSame('clean', $this->config('glightbox.settings')->get('custom.skin'));
  }

}
