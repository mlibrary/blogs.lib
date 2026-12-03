<?php

declare(strict_types=1);

namespace Drupal\Tests\og\Functional;

use Drupal\node\Entity\Node;
use Drupal\og\Entity\OgRole;
use Drupal\og\Og;
use Drupal\og\OgGroupAudienceHelperInterface;
use Drupal\og\OgRoleInterface;
use Drupal\Tests\BrowserTestBase;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests edit tab visibility after membership changes.
 *
 * @group og
 */
class GroupContentAccessTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'node', 'og'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The group node.
   */
  protected Node $group;

  /**
   * The group content node.
   */
  protected Node $article;

  /**
   * The group bundle.
   */
  protected string $groupBundle = 'department';

  /**
   * The content bundle.
   */
  protected string $contentBundle = 'article';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Local tasks (tabs) are provided by a block; place it so "Edit" can
    // render.
    $this->drupalPlaceBlock('local_tasks_block');

    $this->createContentType([
      'type' => $this->groupBundle,
      'name' => 'Department',
    ]);
    $this->createContentType([
      'type' => $this->contentBundle,
      'name' => 'Article',
    ]);

    Og::groupTypeManager()->addGroup('node', $this->groupBundle);
    Og::createField(OgGroupAudienceHelperInterface::DEFAULT_FIELD, 'node', $this->contentBundle);

    $this->group = Node::create([
      'type' => $this->groupBundle,
      'title' => $this->randomString(),
      'status' => Node::PUBLISHED,
    ]);
    $this->group->save();

    $this->article = Node::create([
      'type' => $this->contentBundle,
      'title' => $this->randomString(),
      'status' => Node::PUBLISHED,
      OgGroupAudienceHelperInterface::DEFAULT_FIELD => [
        ['target_id' => $this->group->id()],
      ],
    ]);
    $this->article->save();

    $member_role = OgRole::loadByGroupAndName($this->group, OgRoleInterface::AUTHENTICATED);
    $this->assertNotNull($member_role);
    $member_role
      ->grantPermission('edit any article content')
      ->save();
  }

  /**
   * Tests the edit tab appears after adding a membership.
   */
  public function testEditTabAppearsAfterMembershipChange(): void {
    $user = $this->drupalCreateUser([
      'access content',
    ]);

    $this->drupalLogin($user);

    $this->drupalGet($this->article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_FORBIDDEN);
    $this->assertSession()->linkNotExists('Edit');

    // Add membership, so they should now be able to edit the node.
    $membership = Og::createMembership($this->group, $user);
    $membership->save();

    $this->drupalGet($this->article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_OK);

    $this->drupalGet($this->article->toUrl());
    $this->assertSession()->linkExists('Edit');

    // Revoke permission and confirm access is removed.
    $member_role = OgRole::loadByGroupAndName($this->group, OgRoleInterface::AUTHENTICATED);
    $this->assertNotNull($member_role);
    $member_role
      ->revokePermission('edit any article content')
      ->save();

    $this->drupalGet($this->article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_FORBIDDEN);

    $this->drupalGet($this->article->toUrl());
    $this->assertSession()->linkNotExists('Edit');
  }

  /**
   * Tests the edit tab disappears after removing a membership.
   */
  public function testEditTabDisappearsAfterMembershipRemoval(): void {
    $user = $this->drupalCreateUser([
      'access content',
    ]);

    $membership = Og::createMembership($this->group, $user);
    $membership->save();

    $this->drupalLogin($user);

    $this->drupalGet($this->article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_OK);
    $this->drupalGet($this->article->toUrl());
    $this->assertSession()->linkExists('Edit');

    $membership->delete();

    $this->drupalGet($this->article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_FORBIDDEN);
    $this->drupalGet($this->article->toUrl());
    $this->assertSession()->linkNotExists('Edit');
  }

  /**
   * Tests no cross-user cache pollution between a member and a non-member.
   *
   * Verifies that a member's access result does not leak into a non-member's
   * session. User A (member) should be able to edit; user B (non-member)
   * should not, even after user A's page has been cached.
   */
  public function testNoCrossUserCachePollution(): void {
    $member = $this->drupalCreateUser(['access content']);
    $non_member = $this->drupalCreateUser(['access content']);

    // Make user A a member.
    $membership = Og::createMembership($this->group, $member);
    $membership->save();

    // User A visits the article and should see the edit tab.
    $this->drupalLogin($member);
    $this->drupalGet($this->article->toUrl());
    $this->assertSession()->linkExists('Edit');
    $this->drupalGet($this->article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_OK);

    // User B visits the same article and should NOT see the edit tab.
    $this->drupalLogin($non_member);
    $this->drupalGet($this->article->toUrl());
    $this->assertSession()->linkNotExists('Edit');
    $this->drupalGet($this->article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_FORBIDDEN);
  }

  /**
   * Tests no cross-group cache pollution from multi-group content.
   *
   * When content belongs to two groups, userAccessEntityOperation() iterates
   * both. Only one matches the OG context and gets the og_permissions cache
   * context; the non-context group does not. This test verifies that an
   * "allowed" result from multi-group content (granted via a non-context
   * group) does not leak into a subsequent single-group page for the same
   * user.
   */
  public function testNoMultiGroupToSingleGroupCachePollution(): void {
    $another_group = Node::create([
      'type' => $this->groupBundle,
      'title' => $this->randomString(),
      'status' => Node::PUBLISHED,
    ]);
    $another_group->save();

    $member_role = OgRole::loadByGroupAndName($another_group, OgRoleInterface::AUTHENTICATED);
    $this->assertNotNull($member_role);
    $member_role
      ->grantPermission('edit any article content')
      ->save();

    // Content that belongs to BOTH groups.
    $multi_group_article = Node::create([
      'type' => $this->contentBundle,
      'title' => $this->randomString(),
      'status' => Node::PUBLISHED,
      OgGroupAudienceHelperInterface::DEFAULT_FIELD => [
        ['target_id' => $this->group->id()],
        ['target_id' => $another_group->id()],
      ],
    ]);
    $multi_group_article->save();

    // Content that belongs to $this->group ONLY.
    $single_group_article = Node::create([
      'type' => $this->contentBundle,
      'title' => $this->randomString(),
      'status' => Node::PUBLISHED,
      OgGroupAudienceHelperInterface::DEFAULT_FIELD => [
        ['target_id' => $this->group->id()],
      ],
    ]);
    $single_group_article->save();

    // User is a member of $another_group only (NOT $this->group).
    $user = $this->drupalCreateUser(['access content']);
    Og::createMembership($another_group, $user)->save();

    $this->drupalLogin($user);

    // Visit multi-group content first. Access is granted via $another_group
    // membership (the non-OG-context group). This exercises the mixed-context
    // path where only the context-matching group varies by og_permissions.
    $this->drupalGet($multi_group_article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_OK);
    $this->drupalGet($multi_group_article->toUrl());
    $this->assertSession()->linkExists('Edit');

    // Now visit single-group content in $this->group. The user is NOT a
    // member there, so access must be denied. If the "allowed" result from
    // the multi-group page leaked, this would incorrectly show 200/Edit.
    $this->drupalGet($single_group_article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_FORBIDDEN);
    $this->drupalGet($single_group_article->toUrl());
    $this->assertSession()->linkNotExists('Edit');
  }

  /**
   * Tests no cross-group cache pollution between two groups.
   *
   * Verifies that membership in one group does not grant edit access to
   * content in another group.
   */
  public function testNoCrossGroupCachePollution(): void {
    // Create a second group with its own article.
    $another_group = Node::create([
      'type' => $this->groupBundle,
      'title' => $this->randomString(),
      'status' => Node::PUBLISHED,
    ]);
    $another_group->save();

    // Grant the same permission on the second group's member role.
    $member_role = OgRole::loadByGroupAndName($another_group, OgRoleInterface::AUTHENTICATED);
    $this->assertNotNull($member_role);
    $member_role
      ->grantPermission('edit any article content')
      ->save();

    $another_article = Node::create([
      'type' => $this->contentBundle,
      'title' => $this->randomString(),
      'status' => Node::PUBLISHED,
      OgGroupAudienceHelperInterface::DEFAULT_FIELD => [
        ['target_id' => $another_group->id()],
      ],
    ]);
    $another_article->save();

    $user = $this->drupalCreateUser(['access content']);

    // User is a member of $this->group only.
    Og::createMembership($this->group, $user)->save();

    $this->drupalLogin($user);

    // User can edit content in $this->group (where they are a member).
    $this->drupalGet($this->article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_OK);

    // User cannot edit content in $another_group (where they are not a member).
    $this->drupalGet($another_article->toUrl('edit-form'));
    $this->assertSession()->statusCodeEquals(Response::HTTP_FORBIDDEN);

    // Verify the view pages also reflect correct tab visibility.
    $this->drupalGet($this->article->toUrl());
    $this->assertSession()->linkExists('Edit');

    $this->drupalGet($another_article->toUrl());
    $this->assertSession()->linkNotExists('Edit');
  }

}
