<?php

declare(strict_types=1);

namespace Drupal\Tests\og\Kernel\Entity;

use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\og\Og;
use Drupal\og\OgGroupAudienceHelperInterface;
use Drupal\KernelTests\KernelTestBase;

/**
 * Tests programmatic updates to og_audience field.
 *
 * @group og
 */
class OgAudienceProgrammaticUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'node',
    'og',
    'options',
    'system',
    'user',
  ];

  /**
   * First group node.
   */
  protected NodeInterface $groupOne;

  /**
   * Second group node.
   */
  protected NodeInterface $groupTwo;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installEntitySchema('og_membership');
    $this->installEntitySchema('user');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('system', ['sequences']);
    $this->installConfig(['og']);

    // Create group node type.
    NodeType::create([
      'type' => 'group',
      'name' => 'Group',
    ])->save();

    // Create group content node type.
    NodeType::create([
      'type' => 'group_content',
      'name' => 'Group content',
    ])->save();

    // Define the group type.
    Og::addGroup('node', 'group');

    // Add og_audience field to group content.
    Og::createField(OgGroupAudienceHelperInterface::DEFAULT_FIELD, 'node', 'group_content');

    // Create two groups.
    $this->groupOne = Node::create([
      'type' => 'group',
      'title' => 'Group One',
      'status' => NodeInterface::PUBLISHED,
    ]);
    $this->groupOne->save();

    $this->groupTwo = Node::create([
      'type' => 'group',
      'title' => 'Group Two',
      'status' => NodeInterface::PUBLISHED,
    ]);
    $this->groupTwo->save();
  }

  /**
   * Tests that programmatic og_audience updates are respected.
   */
  public function testProgrammaticAudienceUpdate(): void {
    // Create group content with group one.
    $groupContent = Node::create([
      'type' => 'group_content',
      'title' => 'Test content',
      'status' => NodeInterface::PUBLISHED,
      OgGroupAudienceHelperInterface::DEFAULT_FIELD => [
        ['target_id' => $this->groupOne->id()],
      ],
    ]);
    $groupContent->save();

    // Verify initial state.
    $this->assertCount(1, $groupContent->get(OgGroupAudienceHelperInterface::DEFAULT_FIELD)->getValue());
    $this->assertEquals($this->groupOne->id(), $groupContent->get(OgGroupAudienceHelperInterface::DEFAULT_FIELD)->getValue()[0]['target_id']);

    // Programmatically update to group two only.
    $groupContent->set(OgGroupAudienceHelperInterface::DEFAULT_FIELD, [
      ['target_id' => $this->groupTwo->id()],
    ]);
    $groupContent->save();

    // Reload and verify the update was applied.
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache([$groupContent->id()]);
    $reloaded = $storage->load($groupContent->id());

    $audience = $reloaded->get(OgGroupAudienceHelperInterface::DEFAULT_FIELD)->getValue();
    $this->assertCount(1, $audience, 'Only one group should be referenced after programmatic update.');
    $this->assertEquals($this->groupTwo->id(), $audience[0]['target_id'], 'Group two should be the only reference.');
  }

  /**
   * Tests replacing all groups programmatically.
   */
  public function testProgrammaticAudienceReplaceAll(): void {
    // Create group content with both groups.
    $groupContent = Node::create([
      'type' => 'group_content',
      'title' => 'Test content',
      'status' => NodeInterface::PUBLISHED,
      OgGroupAudienceHelperInterface::DEFAULT_FIELD => [
        ['target_id' => $this->groupOne->id()],
        ['target_id' => $this->groupTwo->id()],
      ],
    ]);
    $groupContent->save();

    // Verify initial state has both groups.
    $this->assertCount(2, $groupContent->get(OgGroupAudienceHelperInterface::DEFAULT_FIELD)->getValue());

    // Programmatically replace with only group one.
    $groupContent->set(OgGroupAudienceHelperInterface::DEFAULT_FIELD, [
      ['target_id' => $this->groupOne->id()],
    ]);
    $groupContent->save();

    // Reload and verify.
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache([$groupContent->id()]);
    $reloaded = $storage->load($groupContent->id());

    $audience = $reloaded->get(OgGroupAudienceHelperInterface::DEFAULT_FIELD)->getValue();
    $this->assertCount(1, $audience, 'Only one group should remain after replacement.');
    $this->assertEquals($this->groupOne->id(), $audience[0]['target_id']);
  }

  /**
   * Tests clearing all groups programmatically.
   */
  public function testProgrammaticAudienceClear(): void {
    // Create group content with group one.
    $groupContent = Node::create([
      'type' => 'group_content',
      'title' => 'Test content',
      'status' => NodeInterface::PUBLISHED,
      OgGroupAudienceHelperInterface::DEFAULT_FIELD => [
        ['target_id' => $this->groupOne->id()],
      ],
    ]);
    $groupContent->save();

    // Programmatically clear the audience.
    $groupContent->set(OgGroupAudienceHelperInterface::DEFAULT_FIELD, []);
    $groupContent->save();

    // Reload and verify.
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache([$groupContent->id()]);
    $reloaded = $storage->load($groupContent->id());

    $audience = $reloaded->get(OgGroupAudienceHelperInterface::DEFAULT_FIELD)->getValue();
    $this->assertEmpty($audience, 'Audience should be empty after programmatic clear.');
  }

}
