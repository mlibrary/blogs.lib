<?php

declare(strict_types=1);

namespace Drupal\Tests\og\Kernel\Entity;

use Drupal\Core\Entity\EntityReferenceSelection\SelectionPluginManagerInterface;
use Drupal\Core\Field\FieldConfigInterface;
use Drupal\Core\Field\TypedData\FieldItemDataDefinition;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\entity_test\EntityTestHelper;
use Drupal\KernelTests\KernelTestBase;
use Drupal\og\Og;
use Drupal\og\OgGroupAudienceHelperInterface;
use Drupal\og\Plugin\Field\FieldType\OgStandardReferenceItem;

/**
 * Tests OgStandardReferenceItem class.
 *
 * @group Entity
 * @coversDefaultClass \Drupal\og\Plugin\Field\FieldType\OgStandardReferenceItem
 */
class OgStandardReferenceItemTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'user',
    'entity_test',
    'field',
    'og',
    'og_test_selection',
    'options',
    'system',
  ];

  /**
   * A list of bundles.
   *
   * @var string[]
   */
  protected array $bundles;

  /**
   * The machine name for a field.
   */
  protected string $fieldName;

  /**
   * A list of groups.
   *
   * @var \Drupal\entity_test\Entity\EntityTest[]
   */
  protected array $groups;

  /**
   * The OG audience field definition.
   */
  protected FieldConfigInterface $fieldDefinition;

  /**
   * Selection plugin manager.
   */
  protected SelectionPluginManagerInterface $selectionPluginManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Add membership and config schema.
    $this->installConfig(['og']);
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('og_membership');
    $this->installEntitySchema('user');
    $this->installSchema('system', 'sequences');
    $this->selectionPluginManager = $this->container->get('plugin.manager.entity_reference_selection');

    // Create several bundles for the entity_test entity type.
    for ($i = 0; $i <= 2; $i++) {
      $bundle = mb_strtolower($this->randomMachineName());
      if (class_exists(EntityTestHelper::class)) {
        EntityTestHelper::createBundle($bundle);
      }
      else {
        // @phpstan-ignore-next-line Fallback for older Drupal versions.
        entity_test_create_bundle($bundle);
      }
      $this->bundles[] = $bundle;
    }
    for ($i = 0; $i < 2; $i++) {
      $bundle = $this->bundles[$i];
      Og::groupTypeManager()->addGroup('entity_test', $bundle);
      $group = EntityTest::create([
        'type' => $bundle,
        'name' => $this->randomString(),
      ]);
      $group->save();
      $this->groups[] = $group;
    }
    $this->fieldName = strtolower($this->randomMachineName());

    $this->fieldDefinition = Og::CreateField(OgGroupAudienceHelperInterface::DEFAULT_FIELD, 'entity_test', $this->bundles[2], ['field_name' => $this->fieldName]);
  }

  /**
   * Testing referencing of non-user entity to groups.
   */
  public function testStandardReference(): void {
    $groups_query = function ($gid) {
      return $this->container->get('entity_type.manager')->getStorage('entity_test')
        ->getQuery()
        ->accessCheck()
        ->condition($this->fieldName, $gid)
        ->execute();
    };

    $entity = EntityTest::create([
      'type' => $this->bundles[2],
      'name' => $this->randomString(),
    ]);
    $entity->save();

    $this->assertEmpty($groups_query($this->groups[0]->id()));

    $entity = EntityTest::create([
      'type' => $this->bundles[2],
      'name' => $this->randomString(),
      $this->fieldName => [['target_id' => $this->groups[1]->id()]],
    ]);
    $entity->save();

    $this->assertEmpty($groups_query($this->groups[0]->id()));
    $this->assertEquals(array_keys($groups_query($this->groups[1]->id())), [$entity->id()]);
  }

  /**
   * Ensures the field settings form lists all OG selection handlers.
   */
  public function testFieldSettingsFormListsOgHandlers(): void {
    $this->fieldDefinition->setSetting('handler', 'og:test_selection');

    // Avoid saving here: core's field_config presave normalizes the handler.
    $this->assertSame('og:test_selection', $this->fieldDefinition->getSetting('handler'));

    // Ensure the custom selection plugin is registered for this target type.
    $selection_groups = $this->selectionPluginManager->getSelectionGroups($this->fieldDefinition->getSetting('target_type'));
    $this->assertArrayHasKey('og', $selection_groups);
    $this->assertArrayHasKey('og:test_selection', $selection_groups['og']);

    $form = $this->buildFieldSettingsForm($this->fieldDefinition);
    $options = $form['handler']['handler']['#options'];

    $this->assertArrayHasKey('og:default', $options);
    $this->assertArrayHasKey('og:test_selection', $options);
    $this->assertSame('og:test_selection', $form['handler']['handler']['#default_value']);
  }

  /**
   * Ensures the default handler falls back to og:default when invalid.
   */
  public function testFieldSettingsFormDefaultsToOgSelection(): void {
    $this->fieldDefinition->setSetting('handler', 'og:missing');
    $form = $this->buildFieldSettingsForm($this->fieldDefinition);

    $this->assertSame('og:default', $form['handler']['handler']['#default_value']);
    $this->assertSame('og:missing', $this->fieldDefinition->getSetting('handler'));
  }

  /**
   * Tests that multiple OG selection handlers are available in the form.
   */
  public function testMultipleOgHandlersAvailable(): void {
    $form = $this->buildFieldSettingsForm($this->fieldDefinition);
    $options = $form['handler']['handler']['#options'];

    // All OG handlers should be available.
    $this->assertArrayHasKey('og:default', $options);
    $this->assertArrayHasKey('og:test_selection', $options);

    // Verify labels.
    $this->assertSame('OG selection', $options['og:default']);
    $this->assertSame('OG test selection', $options['og:test_selection']);

    // Verify we have multiple options (not just one hardcoded).
    $this->assertGreaterThanOrEqual(2, count($options));
  }

  /**
   * Builds the field settings form for the OG audience field.
   */
  protected function buildFieldSettingsForm(FieldConfigInterface $field_definition): array {
    $definition = FieldItemDataDefinition::create($field_definition);
    $field_item = new OgStandardReferenceItem($definition, $this->fieldName, NULL, $this->selectionPluginManager);

    $form_state = $this->createFormState($field_definition);
    return $field_item->fieldSettingsForm([], $form_state);
  }

  /**
   * Creates a minimal form state for building the handler form.
   */
  protected function createFormState(FieldConfigInterface $field_definition): FormStateInterface {
    $form_state = new FormState();
    $form_state->setFormObject(new class ($field_definition) implements FormInterface {

      public function __construct(
        protected FieldConfigInterface $entity,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function getFormId(): string {
        return 'og_standard_reference_item_test_form';
      }

      /**
       * {@inheritdoc}
       */
      public function buildForm(array $form, FormStateInterface $form_state): array {
        return $form;
      }

      /**
       * {@inheritdoc}
       */
      public function validateForm(array &$form, FormStateInterface $form_state): void {}

      /**
       * {@inheritdoc}
       */
      public function submitForm(array &$form, FormStateInterface $form_state): void {}

      /**
       * Returns the field config being edited.
       */
      public function getEntity(): FieldConfigInterface {
        return $this->entity;
      }

    });

    return $form_state;
  }

}
