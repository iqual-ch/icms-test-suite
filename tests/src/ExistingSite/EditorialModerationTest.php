<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\node\NodeInterface;
use Drupal\workflows\WorkflowInterface;
use Iqual\IcmsTestSuite\ExistingSite\IcmsGraphQlExistingSiteBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that editorial moderation decides what the frontend can see.
 *
 * Pages go through the editorial workflow: an editor works on drafts, only the
 * published default revision is public. The frontend reads through GraphQL with
 * the shared token — an anonymous-equivalent request — so a draft that leaks
 * through it is published to the world, and a page that stays hidden after
 * publishing is lost content. The workflow, its published and draft states are
 * discovered from the site (`content_moderation` information for `icms_page`),
 * not assumed by name.
 */
#[Group('icms')]
#[Group('icms_editorial')]
class EditorialModerationTest extends IcmsGraphQlExistingSiteBase {

  /**
   * The node query as the frontend sends it.
   */
  protected const NODE_QUERY = <<<'GQL'
query nodeByUuid($uuid: String!) {
  entityByUuid(entityType: NODE, uuid: $uuid) {
    ... on Node { uuid title }
  }
}
GQL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The permission of a visitor: what the frontend's token request holds.
    $this->setUpCurrentUser(permissions: ['access content']);
    if (!$this->isIcmsBundleModerated('node', 'icms_page')) {
      $this->markTestSkipped('Pages are not under content moderation on this site.');
    }
  }

  /**
   * A draft page is hidden from visitors until it is published.
   *
   * Two pages start as drafts; one is published through its moderation state.
   * In-process, as a visitor, both are hidden before and only the published
   * one is returned after. A single request with the frontend's token then
   * confirms the same through the real endpoint.
   */
  public function testDraftPageIsHiddenUntilPublished(): void {
    $states = $this->getModerationStates();
    $draft = $this->createIcmsNode(['status' => FALSE, 'moderation_state' => $states['unpublished']]);
    $published = $this->createIcmsNode(['status' => FALSE, 'moderation_state' => $states['unpublished']]);
    $this->assertFalse($draft->isPublished(), "A page created in the '{$states['unpublished']}' state is unpublished.");

    $this->assertNull($this->queryNode($draft), 'A draft page is not returned to visitors.');
    $this->assertNull($this->queryNode($published), 'A page awaiting publication is not returned to visitors.');

    $published->set('moderation_state', $states['published']);
    $published->save();
    $this->assertTrue($published->isPublished(), 'Publishing the page through its moderation state publishes it.');
    $this->assertSame($published->uuid(), $this->queryNode($published)['uuid'] ?? NULL, 'A published page is returned to visitors.');
    $this->assertNull($this->queryNode($draft), 'The other draft stays hidden.');

    $data = $this->graphqlQuery(<<<'GQL'
query nodes($draft: String!, $published: String!) {
  draft: entityByUuid(entityType: NODE, uuid: $draft) { ... on Node { uuid } }
  published: entityByUuid(entityType: NODE, uuid: $published) { ... on Node { uuid title } }
}
GQL, ['draft' => $draft->uuid(), 'published' => $published->uuid()]);
    $this->assertNull($data['draft'], 'A draft page is not returned to the frontend token request.');
    $this->assertSame($published->getTitle(), $data['published']['title'] ?? NULL, 'A published page is returned to the frontend token request.');
  }

  /**
   * A draft of a published page never replaces what visitors see.
   *
   * Editors keep working on a forward draft while the published revision stays
   * live; the frontend must keep serving the published revision.
   */
  public function testForwardDraftDoesNotReplaceThePublishedRevision(): void {
    $states = $this->getModerationStates();
    if (!isset($states['draft'])) {
      $this->markTestSkipped('The workflow has no draft state that stays off the default revision.');
    }
    $node = $this->createIcmsNode(['moderation_state' => $states['published']]);
    $published_title = $node->getTitle();

    $node->setTitle($published_title . ' (draft)');
    $node->setNewRevision();
    $node->set('moderation_state', $states['draft']);
    $node->save();

    $this->assertFalse($node->isDefaultRevision(), "A change saved in the '{$states['draft']}' state is a forward revision.");
    $this->assertSame($published_title, $this->queryNode($node)['title'] ?? NULL, 'Visitors still get the published revision while a draft exists.');
  }

  /**
   * An editor role can move pages through the workflow.
   *
   * Editor roles are discovered by the permission to create blökkli edit
   * states. Which transitions a project hands to its editors is its decision
   * (a reviewer may publish, an author may not), so one transition of the
   * workflow suffices.
   */
  public function testEditorRoleMayUseTransition(): void {
    $roles = $this->getEditorRoles();
    if (!$roles) {
      $this->markTestSkipped('No editor role (non-admin role with "create paragraphs blokkli edit state") exists on this site.');
    }
    $workflow = $this->getWorkflow();
    $permissions = array_map(
      static fn ($transition) => "use {$workflow->id()} transition {$transition->id()}",
      $workflow->getTypePlugin()->getTransitions(),
    );
    foreach ($roles as $role) {
      foreach ($permissions as $permission) {
        if ($role->hasPermission($permission)) {
          $this->addToAssertionCount(1);
          return;
        }
      }
    }
    $this->fail('No editor role (' . implode(', ', array_keys($roles)) . ") may use a transition of the '{$workflow->id()}' workflow.");
  }

  /**
   * Returns the page's node as the visitor-level GraphQL query sees it.
   */
  protected function queryNode(NodeInterface $node): ?array {
    // Access results of the node are cached per request; the state changed.
    \Drupal::entityTypeManager()->getAccessControlHandler('node')->resetCache();
    $result = $this->getQueryResult(static::NODE_QUERY, ['uuid' => $node->uuid()]);
    $this->assertSame([], $result->errors, 'GraphQL errors: ' . json_encode($result->errors));
    return $result->data['entityByUuid'] ?? NULL;
  }

  /**
   * Returns the workflow moderating pages.
   */
  protected function getWorkflow(): WorkflowInterface {
    $node = \Drupal::entityTypeManager()->getStorage('node')->create(['type' => 'icms_page']);
    $workflow = \Drupal::service('content_moderation.moderation_information')->getWorkflowForEntity($node);
    $this->assertNotNull($workflow, 'The page workflow is known.');
    return $workflow;
  }

  /**
   * Returns the moderation states to drive the workflow with.
   *
   * @return string[]
   *   `published` (public and default revision), `unpublished` (not public,
   *   preferably a draft) and, where the workflow has one, `draft` (not public
   *   and not the default revision: a forward draft).
   */
  protected function getModerationStates(): array {
    $states = [];
    foreach ($this->getWorkflow()->getTypePlugin()->getStates() as $id => $state) {
      if ($state->isPublishedState() && $state->isDefaultRevisionState()) {
        $states['published'] ??= $id;
      }
      elseif (!$state->isPublishedState() && !$state->isDefaultRevisionState()) {
        $states['draft'] ??= $id;
      }
      elseif (!$state->isPublishedState()) {
        $states['fallback'] ??= $id;
      }
    }
    if (!isset($states['published'])) {
      $this->markTestSkipped('The page workflow has no published state that is the default revision.');
    }
    $states['unpublished'] = $states['draft'] ?? $states['fallback'] ?? NULL;
    if ($states['unpublished'] === NULL) {
      $this->markTestSkipped('The page workflow has no unpublished state.');
    }
    return $states;
  }

}
