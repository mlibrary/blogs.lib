<?php

declare(strict_types=1);

namespace Drupal\Tests\og\Unit;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\og\OgAccess;

/**
 * Tests access.
 *
 * @group og
 * @coversDefaultClass \Drupal\og\OgAccess
 */
class OgAccessTest extends OgAccessTestBase {

  /**
   * Tests access for a non-group related entity.
   *
   * @coversDefaultmethod ::userAccess
   * @dataProvider permissionsProvider
   */
  public function testUserAccessNotGroup(string $operation): void {
    $this->groupTypeManager->isGroup($this->entityTypeId, $this->bundle)->willReturn(FALSE);
    $user_access = $this->ogAccess->userAccess($this->group, $operation);
    $this->assertTrue($user_access->isNeutral());
  }

  /**
   * Tests access to entity.
   *
   * @coversDefaultmethod ::userAccess
   * @dataProvider permissionsProvider
   */
  public function testAccessByOperation(string $operation): void {
    $user_access = $this->ogAccess->userAccess($this->group, $operation, $this->user->reveal());

    // We populate the allowed permissions cache in
    // OgAccessTestBase::setup().
    $condition = $operation == 'update group' ? $user_access->isAllowed() : $user_access->isNeutral();

    $this->assertTrue($condition);
  }

  /**
   * Tests access by the super user, which is user ID 1.
   *
   * @coversDefaultmethod ::userAccess
   * @dataProvider permissionsProvider
   */
  public function testUserAccessUser1(string $operation): void {
    $this->user->id()->willReturn(1);
    $user_access = $this->ogAccess->userAccess($this->group, $operation, $this->user->reveal());
    $this->assertTrue($user_access->isAllowed());
  }

  /**
   * Tests access by a group administrator.
   *
   * @coversDefaultmethod ::userAccess
   * @dataProvider permissionsProvider
   */
  public function testUserAccessAdminPermission(string $operation): void {
    $this->user->hasPermission('administer organic groups')->willReturn(TRUE);
    $user_access = $this->ogAccess->userAccess($this->group, $operation, $this->user->reveal());
    $this->assertTrue($user_access->isAllowed());
  }

  /**
   * Tests access by the owner of the entity.
   *
   * @coversDefaultmethod ::userAccess
   * @dataProvider permissionsProvider
   */
  public function testUserAccessOwner(string $operation): void {
    $this->config->get('group_manager_full_access')->willReturn(TRUE);
    $user_access = $this->ogAccess->userAccess($this->groupEntity(TRUE)->reveal(), $operation, $this->user->reveal());
    $this->assertTrue($user_access->isAllowed());
  }

  /**
   * Tests og_permissions cache context is present for current user and group.
   *
   * @covers ::userAccess
   */
  public function testCacheContextAddedForCurrentUserAndGroup(): void {
    $result = $this->ogAccess->userAccess($this->group, OgAccess::UPDATE_GROUP_PERMISSION, $this->user->reveal());
    $this->assertContains('og_permissions', $result->getCacheContexts());
  }

  /**
   * Tests og_permissions cache context is not added for a different user.
   *
   * When checking access for a user other than the current session user,
   * og_permissions must not be added because it is computed from the session
   * user, not the passed-in $user.
   *
   * @covers ::userAccess
   */
  public function testNoCacheContextForDifferentUser(): void {
    $other_user = $this->prophesize(AccountInterface::class);
    $other_user->id()->willReturn(99);
    $other_user->isAuthenticated()->willReturn(TRUE);
    $other_user->hasPermission('administer organic groups')->willReturn(FALSE);

    // Give the other user a membership so we don't hit OgRole static loading.
    $this->membershipManager->getMembership($this->group, 99)->willReturn($this->membership->reveal());

    $result = $this->ogAccess->userAccess($this->group, OgAccess::UPDATE_GROUP_PERMISSION, $other_user->reveal());
    $this->assertNotContains('og_permissions', $result->getCacheContexts());
  }

  /**
   * Tests no cache context is added for a different group.
   *
   * When checking access for a group that does not match the current OG
   * context, the og_permissions cache context must not be added because it
   * would be keyed under the wrong group.
   *
   * @covers ::userAccess
   */
  public function testNoCacheContextForDifferentGroup(): void {
    // Create a group with a different ID than the OG context group.
    $entity_type = $this->prophesize(EntityTypeInterface::class);
    $entity_type->id()->willReturn($this->entityTypeId);

    $other_group = $this->prophesize(ContentEntityInterface::class);
    $other_group->getEntityType()->willReturn($entity_type);
    $other_group->getEntityTypeId()->willReturn($this->entityTypeId);
    $other_group->bundle()->willReturn($this->bundle);
    $other_group->id()->willReturn('other_group_id');
    $this->addCache($other_group);

    $other_group_revealed = $other_group->reveal();
    $this->groupTypeManager->isGroup($this->entityTypeId, $this->bundle)->willReturn(TRUE);
    $this->membershipManager->getMembership($other_group_revealed, 2)->willReturn($this->membership->reveal());

    // The OG context still returns the original group, not $other_group.
    $result = $this->ogAccess->userAccess($other_group_revealed, OgAccess::UPDATE_GROUP_PERMISSION, $this->user->reveal());
    $this->assertNotContains('og_permissions', $result->getCacheContexts());
  }

  /**
   * Tests og_permissions cache context is not added if there is no OG context.
   *
   * @covers ::userAccess
   */
  public function testNoCacheContextWithoutOgContext(): void {
    $this->ogContext->getGroup()->willReturn(NULL);

    $result = $this->ogAccess->userAccess($this->group, OgAccess::UPDATE_GROUP_PERMISSION, $this->user->reveal());
    $this->assertNotContains('og_permissions', $result->getCacheContexts());
  }

}
