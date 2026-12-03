<?php

declare(strict_types=1);

namespace Drupal\Tests\og\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\Tests\BrowserTestBase;
use Drupal\og\Og;
use Drupal\og\OgGroupAudienceHelperInterface;
use Drupal\user\UserInterface;

/**
 * Tests that OG field handler selection is preserved on save.
 *
 * @group og
 */
class OgFieldHandlerSelectionTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node',
    'field',
    'field_ui',
    'og',
    'og_test_selection',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The admin user.
   */
  protected UserInterface $adminUser;

  /**
   * The OG audience field name.
   */
  protected string $fieldName = OgGroupAudienceHelperInterface::DEFAULT_FIELD;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Create group content type.
    $this->createContentType([
      'type' => 'group_content',
      'name' => 'Group content',
    ]);

    // Create group type.
    $this->createContentType([
      'type' => 'group',
      'name' => 'Group',
    ]);

    Og::groupTypeManager()->addGroup('node', 'group');

    // Create OG audience field for group_content type.
    $settings = [
      'field_storage_config' => [
        'settings' => [
          'target_type' => 'node',
        ],
      ],
    ];
    Og::createField(OgGroupAudienceHelperInterface::DEFAULT_FIELD, 'node', 'group_content', $settings);

    // Create an admin user with field UI permissions.
    $this->adminUser = $this->drupalCreateUser([
      'administer node fields',
      'administer node form display',
      'administer node display',
    ]);
  }

  /**
   * Tests that og:default handler selection is preserved through save.
   */
  public function testOgDefaultHandlerPreserved(): void {
    $this->drupalLogin($this->adminUser);

    // Visit the field edit page.
    $this->drupalGet("admin/structure/types/manage/group_content/fields/node.group_content.{$this->fieldName}");

    // Verify og:default is selected by default.
    $this->assertSession()->fieldValueEquals('settings[handler]', 'og:default');

    // Save the form without changing anything.
    $this->submitForm([], 'Save settings');

    // Reload the field config and verify handler is still og:default.
    $field = FieldConfig::load("node.group_content.{$this->fieldName}");
    $this->assertSame('og:default', $field->getSetting('handler'));

    // Visit the field edit page again.
    $this->drupalGet("admin/structure/types/manage/group_content/fields/node.group_content.{$this->fieldName}");

    // Verify og:default is still selected in the form.
    $this->assertSession()->fieldValueEquals('settings[handler]', 'og:default');
  }

  /**
   * Tests changing handler from og:default to og:test_selection.
   */
  public function testHandlerSelectionChange(): void {
    $this->drupalLogin($this->adminUser);

    // Visit the field edit page.
    $this->drupalGet("admin/structure/types/manage/group_content/fields/node.group_content.{$this->fieldName}");

    // Verify og:default is selected initially.
    $this->assertSession()->fieldValueEquals('settings[handler]', 'og:default');

    // Change handler to og:test_selection and save.
    $this->submitForm([
      'settings[handler]' => 'og:test_selection',
    ], 'Save settings');

    // Reload the field config and verify handler changed to og:test_selection.
    $field = FieldConfig::load("node.group_content.{$this->fieldName}");
    $this->assertSame('og:test_selection', $field->getSetting('handler'));

    // Visit the field edit page again to verify persistence.
    $this->drupalGet("admin/structure/types/manage/group_content/fields/node.group_content.{$this->fieldName}");
    $this->assertSession()->fieldValueEquals('settings[handler]', 'og:test_selection');

    // Save again without changing to verify it stays og:test_selection.
    $this->submitForm([], 'Save settings');

    $field = FieldConfig::load("node.group_content.{$this->fieldName}");
    $this->assertSame('og:test_selection', $field->getSetting('handler'));
  }

  /**
   * Tests that all OG handlers are available in the dropdown.
   */
  public function testAllOgHandlersAvailable(): void {
    $this->drupalLogin($this->adminUser);

    // Visit the field edit page.
    $this->drupalGet("admin/structure/types/manage/group_content/fields/node.group_content.{$this->fieldName}");

    // Verify both og:default and og:test_selection are in the dropdown.
    $this->assertSession()->optionExists('settings[handler]', 'og:default');
    $this->assertSession()->optionExists('settings[handler]', 'og:test_selection');
  }

}
