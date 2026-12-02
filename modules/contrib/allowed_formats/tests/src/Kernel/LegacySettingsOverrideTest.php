<?php

declare(strict_types=1);

namespace Drupal\Tests\allowed_formats\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that legacy settings don't override core's allowed formats on save.
 */
#[Group("allowed_formats")]
#[RunTestsInSeparateProcesses]
class LegacySettingsOverrideTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'allowed_formats',
    'entity_test',
    'field',
    'filter',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    foreach (['restricted_html', 'full_html'] as $format) {
      FilterFormat::create(['format' => $format, 'name' => $format])->save();
    }

    FieldStorageConfig::create([
      'entity_type' => 'entity_test',
      'field_name' => 'field_text',
      'type' => 'text_long',
    ])->save();
    FieldConfig::create([
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
      'field_name' => 'field_text',
      'settings' => [
        'allowed_formats' => ['restricted_html'],
      ],
    ])->save();
  }

  /**
   * Tests that saving a field config preserves core's allowed formats.
   *
   * @param array $legacy_allowed_formats
   *   Leftover legacy allowed formats, stored as third-party settings.
   */
  #[DataProvider('providerLegacySettings')]
  public function testLegacySettingsDoNotOverrideCore(array $legacy_allowed_formats): void {
    $field_config = FieldConfig::loadByName('entity_test', 'entity_test', 'field_text');
    $this->assertSame(['restricted_html'], $field_config->getSetting('allowed_formats'));

    // Simulate leftover legacy data from 1.x/2.x and a routine field save.
    $field_config
      ->setThirdPartySetting('allowed_formats', 'allowed_formats', $legacy_allowed_formats)
      ->save();

    $field_config = FieldConfig::loadByName('entity_test', 'entity_test', 'field_text');
    // The restriction configured by the site builder in core must be kept.
    $this->assertSame(['restricted_html'], $field_config->getSetting('allowed_formats'));
    // The legacy setting should be removed.
    $this->assertArrayNotHasKey('allowed_formats', $field_config->get('third_party_settings') ?? []);
  }

  /**
   * Provides test cases for ::testLegacySettingsDoNotOverrideCore().
   *
   * @return array[]
   *   Test cases.
   */
  public static function providerLegacySettings(): array {
    return [
      'empty legacy value removes all restrictions' => [[]],
      'checkbox-style empty legacy value' => [['restricted_html' => '0', 'full_html' => '0']],
      'broader legacy value replaces restriction' => [['restricted_html', 'full_html']],
      'different legacy value replaces restriction' => [['full_html']],
    ];
  }

}
