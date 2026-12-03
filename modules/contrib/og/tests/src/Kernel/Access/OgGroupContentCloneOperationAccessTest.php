<?php

declare(strict_types=1);

namespace Drupal\Tests\og\Kernel\Access;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\og\Traits\OgMembershipCreationTrait;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\node\Entity\NodeType;
use Drupal\og\Entity\OgRole;
use Drupal\og\Og;
use Drupal\og\OgGroupAudienceHelperInterface;
use Drupal\og\OgMembershipInterface;
use Drupal\og\OgRoleInterface;
use Drupal\user\Entity\User;

/**
 * Test access to 'clone' operation for group members.
 *
 * @group og
 */
class OgGroupContentCloneOperationAccessTest extends KernelTestBase {

  use OgMembershipCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'comment',
    'entity_test',
    'field',
    'node',
    'og',
    'options',
    'quick_node_clone',
    'system',
    'user',
  ];

  /**
   * An array of test users.
   *
   * @var \Drupal\user\Entity\User[]
   */
  protected array $users;

  /**
   * A test group.
   */
  protected EntityTest $group;

  /**
   * The bundle ID of the test group.
   */
  protected string $groupBundle;

  /**
   * An array of test roles.
   *
   * @var \Drupal\og\OgRoleInterface[]
   */
  protected array $roles;

  /**
   * An array of test group content, keyed by bundle ID and user ID.
   *
   * @var \Drupal\Core\Entity\ContentEntityInterface[][]
   */
  protected array $groupContent;

  /**
   * The entity type manager.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['og']);
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('comment');
    $this->installEntitySchema('node');
    $this->installEntitySchema('og_membership');
    $this->installEntitySchema('user');
    $this->installSchema('system', 'sequences');

    $this->entityTypeManager = $this->container->get('entity_type.manager');

    $this->groupBundle = mb_strtolower($this->randomMachineName());

    // Create a test user with UID 1. This user has universal access.
    $this->users['uid1'] = User::create(['name' => $this->randomString()]);
    $this->users['uid1']->save();

    // Create a user that will serve as the group owner. There are no special
    // permissions granted to the group owner, so this user can be used for
    // creating entities that are not owned by the user under test.
    $this->users['group_owner'] = User::create(['name' => $this->randomString()]);
    $this->users['group_owner']->save();

    // Declare that the test entity is a group type.
    Og::groupTypeManager()->addGroup('entity_test', $this->groupBundle);

    // Create the test group.
    $this->group = EntityTest::create([
      'type' => $this->groupBundle,
      'name' => $this->randomString(),
      'user_id' => $this->users['group_owner']->id(),
    ]);
    $this->group->save();

    // ARTICLES can only be cloned by group members. Normal members
    // can clone their own articles, while admins can clone any article.
    $permission_matrix = [
      OgRoleInterface::ANONYMOUS => [],
      OgRoleInterface::AUTHENTICATED => [
        'create article content',
        'edit own article content',
        'clone own article content',
      ],
      // The administrator is not explicitly granted permission to clone their
      // own group content. Having the 'any' permission should
      // be sufficient to also be able to clone their own content.
      OgRoleInterface::ADMINISTRATOR => [
        'create article content',
        'edit any article content',
        'clone article content',
      ],
    ];

    foreach ($permission_matrix as $role_name => $permissions) {
      $this->roles[$role_name] = OgRole::loadByGroupAndName($this->group, $role_name);
      foreach ($permissions as $permission) {
        $this->roles[$role_name]->grantPermission($permission);
      }
      $this->roles[$role_name]->save();

      // Create a test user with this role.
      $this->users[$role_name] = User::create(['name' => $this->randomString()]);
      $this->users[$role_name]->save();

      // Subscribe the user to the group.
      // Skip creation of the membership for the non-member user. It is actually
      // fine to save this membership, but in the most common use case this
      // membership will not exist in the database.
      if ($role_name !== OgRoleInterface::ANONYMOUS) {
        $this->createOgMembership($this->group, $this->users[$role_name], [$role_name]);
      }
    }

    // Create a 'blocked' user. This user is identical to the normal
    // 'authenticated' member, except that they have the 'blocked' state.
    $this->users['blocked'] = User::create(['name' => $this->randomString()]);
    $this->users['blocked']->save();
    $this->createOgMembership($this->group, $this->users['blocked'], NULL, OgMembershipInterface::STATE_BLOCKED);

    // Create an 'article' group content type.
    NodeType::create([
      'type' => 'article',
      'name' => 'Article',
    ])->save();
    $settings = [
      'field_storage_config' => [
        'settings' => [
          'target_type' => 'entity_test',
        ],
      ],
    ];
    Og::createField(OgGroupAudienceHelperInterface::DEFAULT_FIELD, 'node', 'article', $settings);

    // Create a group content entity owned by each test user, for 'article'
    // bundle.
    $user_ids = [
      'uid1',
      'group_owner',
      OgRoleInterface::ANONYMOUS,
      OgRoleInterface::AUTHENTICATED,
      OgRoleInterface::ADMINISTRATOR,
      'blocked',
    ];
    foreach ($user_ids as $user_id) {
      $entity_type = 'node';
      $values = [
        'title' => $this->randomString(),
        'type' => 'article',
        OgGroupAudienceHelperInterface::DEFAULT_FIELD => [['target_id' => $this->group->id()]],
      ];

      $entity = $this->entityTypeManager->getStorage($entity_type)->create($values);
      $entity->setOwner($this->users[$user_id]);
      $entity->save();

      $this->groupContent['article'][$user_id] = $entity;
    }
  }

  /**
   * Test access to group content entity operations.
   *
   * @dataProvider accessProvider
   */
  public function testAccess(string $group_content_bundle_id, array $expected_access_matrix): void {
    /** @var \Drupal\og\OgAccessInterface $og_access */
    $og_access = $this->container->get('og.access');

    foreach ($expected_access_matrix as $user_id => $operations) {
      foreach ($operations as $operation => $ownerships) {
        foreach ($ownerships as $ownership => $expected_access) {
          // Depending on whether we're testing access to a user's own entity,
          // use either the entity owned by the user, or the one used by the
          // group owner.
          $entity = $ownership === 'own' ? $this->groupContent[$group_content_bundle_id][$user_id] : $this->groupContent[$group_content_bundle_id]['group_owner'];
          $user = $this->users[$user_id];
          $this->assertEquals($expected_access, $og_access->userAccessEntityOperation($operation, $entity, $user)->isAllowed(), "Operation: $operation, ownership: $ownership, user: $user_id, bundle: $group_content_bundle_id");
        }
      }
    }
  }

  /**
   * Data provider for ::testAccess().
   *
   * @return array
   *   And array of test data sets. Each set consisting of:
   *   - A string representing the group content bundle ID upon which the
   *     operation is performed. Can be either 'newsletter' or 'article'.
   *   - An array mapping the different users and the possible operations, and
   *     whether or not the user is expected to be granted access to this
   *     operation, depending on whether they own the content or not.
   */
  public static function accessProvider(): array {
    return [
      [
        'article',
        [
          // The super user and the administrator have the right to clone any
          // article.
          'uid1' => [
            'clone' => ['own' => TRUE, 'any' => TRUE],
          ],
          OgRoleInterface::ADMINISTRATOR => [
            'clone' => ['own' => TRUE, 'any' => TRUE],
          ],
          // Non-members do not have the right to clone any article.
          OgRoleInterface::ANONYMOUS => [
            'clone' => ['own' => FALSE, 'any' => FALSE],
          ],
          // Members have the right to clone their own articles.
          OgRoleInterface::AUTHENTICATED => [
            'clone' => ['own' => TRUE, 'any' => FALSE],
          ],
          // Blocked users cannot do anything.
          'blocked' => [
            'clone' => ['own' => FALSE, 'any' => FALSE],
          ],
        ],
      ],
    ];
  }

}
