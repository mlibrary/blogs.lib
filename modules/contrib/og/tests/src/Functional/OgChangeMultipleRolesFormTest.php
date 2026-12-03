<?php

declare(strict_types=1);

namespace Drupal\Tests\og\Functional;

use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\og\Entity\OgMembership;
use Drupal\og\Entity\OgRole;
use Drupal\og\Og;
use Drupal\og\OgRoleInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\og\Traits\OgMembershipCreationTrait;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests the add and remove multiple roles forms.
 *
 * @group og
 */
class OgChangeMultipleRolesFormTest extends BrowserTestBase {

  use OgMembershipCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'og', 'views'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests adding the admin role to a member via the add roles form.
   */
  public function testAddAdminRoleToMember(): void {
    // Create a group bundle.
    $group_bundle = mb_strtolower($this->randomMachineName());
    NodeType::create(['type' => $group_bundle])->save();
    Og::groupTypeManager()->addGroup('node', $group_bundle);

    // Create the group.
    $group_owner = $this->createUser();
    $group = Node::create([
      'type' => $group_bundle,
      'title' => $this->randomString(),
      'uid' => $group_owner->id(),
    ]);
    $group->save();

    // Create an admin member.
    $admin_role = OgRole::getRole('node', $group_bundle, OgRoleInterface::ADMINISTRATOR);
    $admin_user = $this->createUser();
    $this->createOgMembership($group, $admin_user, [
      OgRoleInterface::ADMINISTRATOR,
    ]);

    // Create a normal member.
    $member_user = $this->createUser();
    $member_membership = $this->createOgMembership($group, $member_user);

    // Verify the member doesn't have the admin role.
    $this->assertFalse($member_membership->hasRole($admin_role->id()));

    // Log in as admin and go to the members admin page and select the add
    // roles action and submit.
    $this->drupalLogin($admin_user);
    $this->drupalGet('group/node/' . $group->id() . '/admin/members');
    $this->assertSession()->statusCodeEquals(Response::HTTP_OK);
    $page = $this->getSession()->getPage();
    $checkbox = $page->find('named', ['checkbox', 'Update the member ' . $member_user->getAccountName()]);
    $this->assertNotNull($checkbox, 'Checkbox for member user not found');
    $checkbox->check();
    $this->getSession()->getPage()->selectFieldOption('action', 'og_membership_add_multiple_roles_action');
    $this->getSession()->getPage()->pressButton('Apply to selected items');

    // Verify we're on the add roles page with the roles select field.
    $this->assertSession()->fieldExists('edit-roles');

    // Select the administrator role and submit.
    $this->getSession()->getPage()->selectFieldOption('edit-roles', $admin_role->id());
    $this->getSession()->getPage()->pressButton('Submit');

    // Verify we're back on the members page.
    $this->assertSession()->addressMatches('/group\/node\/' . $group->id() . '\/admin\/members/');

    // Verify the admin role was added to the member.
    $membership = OgMembership::load($member_membership->id());
    $this->assertTrue($membership->hasRole($admin_role->id()));
  }

  /**
   * Tests removing the admin role from a member via the remove roles form.
   */
  public function testRemoveAdminRoleFromMember(): void {
    // Create a group bundle.
    $group_bundle = mb_strtolower($this->randomMachineName());
    NodeType::create(['type' => $group_bundle])->save();
    Og::groupTypeManager()->addGroup('node', $group_bundle);

    // Create the group.
    $group_owner = $this->createUser();
    $group = Node::create([
      'type' => $group_bundle,
      'title' => $this->randomString(),
      'uid' => $group_owner->id(),
    ]);
    $group->save();

    // Create an admin member who will perform the action.
    $admin_role = OgRole::getRole('node', $group_bundle, OgRoleInterface::ADMINISTRATOR);
    $admin_user = $this->createUser();
    $this->createOgMembership($group, $admin_user, [
      OgRoleInterface::ADMINISTRATOR,
    ]);

    // Create another member with the admin role.
    $member_user = $this->createUser();
    $member_membership = $this->createOgMembership($group, $member_user, [
      OgRoleInterface::ADMINISTRATOR,
    ]);

    // Verify the member has the admin role.
    $this->assertTrue($member_membership->hasRole($admin_role->id()));

    $this->drupalLogin($admin_user);

    // Log in as admin and go to the members admin page and select the remove
    // roles action and submit.
    $this->drupalGet('group/node/' . $group->id() . '/admin/members');
    $this->assertSession()->statusCodeEquals(Response::HTTP_OK);
    $page = $this->getSession()->getPage();
    $checkbox = $page->find('named', ['checkbox', 'Update the member ' . $member_user->getAccountName()]);
    $this->assertNotNull($checkbox, 'Checkbox for member user not found');
    $checkbox->check();
    $page->selectFieldOption('action', 'og_membership_remove_multiple_roles_action');
    $page->pressButton('Apply to selected items');

    // Verify we're on the remove roles page with the roles select field.
    $this->assertSession()->fieldExists('edit-roles');

    // Select the administrator role and submit.
    $page->selectFieldOption('edit-roles', $admin_role->id());
    $page->pressButton('Submit');

    // Verify we're back on the members page.
    $this->assertSession()->addressMatches('/group\/node\/' . $group->id() . '\/admin\/members/');

    // Verify the admin role was removed from the member.
    $membership = OgMembership::load($member_membership->id());
    $this->assertFalse($membership->hasRole($admin_role->id()));
  }

}
