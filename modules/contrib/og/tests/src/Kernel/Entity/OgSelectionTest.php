<?php

declare(strict_types=1);

namespace Drupal\Tests\og\Kernel\Entity;

use Drupal\Core\Entity\EntityReferenceSelection\SelectionPluginManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Entity\EntityReferenceSelection\SelectionInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\og\Entity\OgRole;
use Drupal\og\Og;
use Drupal\og\OgGroupAudienceHelperInterface;
use Drupal\og\OgRoleInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;

/**
 * Tests entity reference selection plugins.
 *
 * @group og
 */
class OgSelectionTest extends KernelTestBase {

  /**
   * The selection handler.
   */
  protected SelectionInterface $selectionHandler;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'node',
    'og',
    'options',
  ];

  /**
   * A site-wide group administrator.
   */
  protected UserInterface $groupAdmin;

  /**
   * A group manager.
   */
  protected UserInterface $groupManager;

  /**
   * A regular group member.
   */
  protected UserInterface $groupMember;

  /**
   * A user with 'bypass node access' permission.
   */
  protected UserInterface $nodeBypassUser;

  /**
   * The machine name of the group node type.
   */
  protected string $groupBundle;

  /**
   * The machine name of the group content node type.
   */
  protected string $groupContentBundle;

  /**
   * The field definition used in this test.
   */
  protected FieldDefinitionInterface $fieldDefinition;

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
    $this->installEntitySchema('og_membership');
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('system', 'sequences');
    $this->installSchema('node', 'node_access');

    // Setting up variables.
    $this->groupBundle = mb_strtolower($this->randomMachineName());
    $this->groupContentBundle = mb_strtolower($this->randomMachineName());
    $this->selectionPluginManager = $this->container->get('plugin.manager.entity_reference_selection');

    // Create a group.
    NodeType::create([
      'type' => $this->groupBundle,
      'name' => $this->randomString(),
    ])->save();

    // Create a group content type.
    NodeType::create([
      'type' => $this->groupContentBundle,
      'name' => $this->randomString(),
    ])->save();

    // Define bundle as group.
    Og::groupTypeManager()->addGroup('node', $this->groupBundle);

    // Add og audience field to group content.
    $this->fieldDefinition = Og::createField(OgGroupAudienceHelperInterface::DEFAULT_FIELD, 'node', $this->groupContentBundle);

    // The selection handler for the field.
    // Get the storage of the field.
    $options = [
      'target_type' => $this->fieldDefinition->getFieldStorageDefinition()->getSetting('target_type'),
      'handler' => $this->fieldDefinition->getSetting('handler'),
    ];
    $this->selectionPluginManager->getInstance($options);
    $this->selectionHandler = $this->selectionPluginManager->getSelectionHandler($this->fieldDefinition);

    // Create users.
    $this->groupAdmin = User::create(['name' => $this->randomString()]);
    $this->groupAdmin->save();

    $this->groupManager = User::create(['name' => $this->randomString()]);
    $this->groupManager->save();

    $this->groupMember = User::create(['name' => $this->randomString()]);
    $this->groupMember->save();

    $this->nodeBypassUser = User::create(['name' => $this->randomString()]);
    $this->nodeBypassUser->save();

    // Assign administer-group permission to admin.
    $role = Role::create([
      'id' => $this->randomMachineName(),
      'label' => $this->randomMachineName(),
    ]);

    $role
      ->grantPermission('administer organic groups')
      ->save();

    $this
      ->groupAdmin
      ->addRole($role->id());

    $node_bypass_role = Role::create([
      'id' => $this->randomMachineName(),
      'label' => $this->randomMachineName(),
    ]);
    $node_bypass_role
      ->grantPermission('bypass node access')
      ->save();
    $this->nodeBypassUser->addRole($node_bypass_role->id());

    // Set the group content entity stub on the selection handler's config.
    $group_content = Node::create([
      'type' => $this->groupContentBundle,
      'title' => $this->randomString(),
    ]);

    $this->selectionHandler->setConfiguration([
      'target_type' => 'node',
      'entity' => $group_content,
    ]);
  }

  /**
   * Testing the OG manager selection handler.
   *
   * We need to verify that the manager selection handler will use the default
   * selection manager of the entity which the audience field referencing to.
   *
   * i.e: When the field referencing to node, we need verify we got the default
   * node selection handler.
   */
  public function testSelectionHandler(): void {
    $this->assertEquals(get_class($this->selectionHandler->getSelectionHandler()), 'Drupal\node\Plugin\EntityReferenceSelection\NodeSelection');
  }

  /**
   * Testing OG selection handler results.
   *
   * We need to verify that each user gets the groups they own in the normal
   * widget and the other users' groups in the other groups widget and vice
   * versa.
   */
  public function testSelectionHandlerResults(): void {
    $user1_groups = $this->createGroups(5, $this->groupAdmin);
    $user2_groups = $this->createGroups(5, $this->groupManager);

    $all_groups_ids = array_merge($user1_groups, $user2_groups);

    // Admin user can create content on all groups.
    $this->setCurrentAccount($this->groupAdmin);
    $groups = $this->selectionHandler->getReferenceableEntities();
    $this->assertEquals($all_groups_ids, array_keys($groups[$this->groupBundle]));

    // Group manager can create content in their groups.
    $this->setCurrentAccount($this->groupManager);
    $groups = $this->selectionHandler->getReferenceableEntities();
    $this->assertEquals($user2_groups, array_keys($groups[$this->groupBundle]));

    // Non-group member.
    $this->setCurrentAccount($this->groupMember);
    $groups = $this->selectionHandler->getReferenceableEntities();
    $this->assertArrayNotHasKey($this->groupBundle, $groups);

    // Add group member to first group from group admin's groups to
    // create content.
    $group_id = $user1_groups[0];
    $group = Node::load($group_id);
    $membership = Og::createMembership($group, $this->groupMember);
    $membership->save();

    // Group member cannot create content in their groups when they don't have
    // access to.
    $groups = $this->selectionHandler->getReferenceableEntities();
    $this->assertArrayNotHasKey($this->groupBundle, $groups);

    // Grant OG permission.
    $og_role = OgRole::getRole('node', $this->groupBundle, OgRoleInterface::AUTHENTICATED);
    $og_role
      ->grantPermission("create {$this->groupContentBundle} content")
      ->save();

    $groups = $this->selectionHandler->getReferenceableEntities();
    $this->assertEquals([$group_id], array_keys($groups[$this->groupBundle]));
  }

  /**
   * Creating groups for a given user.
   *
   * @param int $amount
   *   The number of groups to create.
   * @param \Drupal\user\Entity\User $user
   *   The user object which owns the groups.
   *
   * @return \Drupal\Core\Entity\ContentEntityBase[]
   *   An array of group entities.
   */
  protected function createGroups(int $amount, User $user): array {
    $groups = [];

    for ($i = 0; $i <= $amount; $i++) {
      $group = Node::create([
        'title' => $this->randomString(),
        'uid' => $user->id(),
        'type' => $this->groupBundle,
      ]);
      $group->save();

      $groups[] = $group->id();
    }

    return $groups;
  }

  /**
   * Sets the current account.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account to switch to.
   */
  protected function setCurrentAccount(AccountInterface $account): void {
    $this->container->get('account_switcher')->switchTo($account);
  }

}
