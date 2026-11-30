<?php

namespace Drupal\Tests\glightbox\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests GLightbox attachment settings.
 *
 * @group glightbox
 */
#[RunTestsInSeparateProcesses]
class GLightboxAttachmentTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'file',
    'image',
    'glightbox',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['glightbox']);
  }

  /**
   * Tests that the configured ratio is nested in the Plyr configuration.
   *
   * @dataProvider ratioProvider
   */
  #[DataProvider('ratioProvider')]
  public function testRatio(string $ratio): void {
    $this->config('glightbox.settings')
      ->set('plyr.ratio', $ratio)
      ->save();

    $page = [];
    $this->container->get('glightbox.attachment')->attach($page);
    $settings = $page['#attached']['drupalSettings']['glightbox'];

    $this->assertArrayHasKey('config', $settings['plyr']);
    $this->assertSame($ratio, $settings['plyr']['config']['ratio']);
    $this->assertArrayNotHasKey('ratio', $settings['plyr']);
  }

  /**
   * Tests that the configured skin is passed to GLightbox.
   *
   * @dataProvider skinProvider
   */
  #[DataProvider('skinProvider')]
  public function testSkin(int $activate, string $skin, ?string $expected): void {
    $this->config('glightbox.settings')
      ->set('custom.activate', $activate)
      ->set('custom.skin', $skin)
      ->save();

    $page = [];
    $this->container->get('glightbox.attachment')->attach($page);
    $settings = $page['#attached']['drupalSettings']['glightbox'];

    if ($expected === NULL) {
      $this->assertArrayNotHasKey('skin', $settings);
    }
    else {
      $this->assertSame($expected, $settings['skin']);
    }
  }

  /**
   * Tests that attached settings are invalidated when the config changes.
   */
  public function testCacheTags(): void {
    $page = ['#cache' => ['tags' => ['node:1']]];
    $this->container->get('glightbox.attachment')->attach($page);

    $this->assertContains('node:1', $page['#cache']['tags']);
    $this->assertContains('config:glightbox.settings', $page['#cache']['tags']);
  }

  /**
   * Provides skin settings to test.
   */
  public static function skinProvider(): array {
    return [
      'custom skin' => [1, 'dark', 'dark'],
      'empty skin falls back to clean' => [1, '', 'clean'],
      'default options ignore skin' => [0, 'dark', NULL],
    ];
  }

  /**
   * Provides Plyr aspect ratios to test.
   */
  public static function ratioProvider(): array {
    return [
      'blank' => [''],
      'landscape' => ['4:3'],
      'portrait' => ['9:16'],
    ];
  }

}
