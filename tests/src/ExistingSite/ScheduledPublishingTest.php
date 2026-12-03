<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Iqual\IcmsTestSuite\ExistingSite\IcmsExistingSiteBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Scheduled publishing and unpublishing take effect on every node type.
 *
 * Content moderation overrides the status Scheduler sets, so on moderated
 * node types scheduled dates were consumed by cron while the content kept its
 * state (ICMS-786). scheduler_content_moderation_integration moves the
 * content through the workflow instead, to the state chosen next to the date.
 *
 * Discovery-based: every node type with scheduled (un)publishing enabled is
 * covered, bundles and project node types alike. A project type that is not
 * moderated only has its status checked. Nodes are saved without the suite's
 * validation, as their content doesn't matter here; violations on the
 * scheduling fields themselves fail the test.
 *
 * Scheduler's publish and unpublish processes act on all due content of the
 * site and cannot be scoped without a module. The test runs them only when no
 * other content is due, so they change nothing but the test's own nodes.
 */
#[Group('icms')]
#[Group('icms_scheduler')]
class ScheduledPublishingTest extends IcmsExistingSiteBase {

  /**
   * The fields SCMI and Scheduler validate for scheduling.
   */
  protected const SCHEDULING_FIELDS = ['publish_on', 'publish_state', 'unpublish_on', 'unpublish_state'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // SCMI checks that the user saving the content may make the scheduled
    // transition, as the entity form does for the editor.
    $this->setCurrentUser($this->createUser([], NULL, TRUE));
  }

  /**
   * The editor can choose a state the form cannot preselect.
   *
   * ICMS preselects the default state where the workflow has it, see
   * icms_core_logic_scheduler_default_states(). Where it has not, a moderated
   * node without the selector gets a date but no state, and scheduling it
   * does nothing.
   */
  public function testStateSelectorsWhereNoDefault(): void {
    $checked = 0;
    $defaults = function_exists('icms_core_logic_scheduler_default_states') ? icms_core_logic_scheduler_default_states() : [];
    foreach (['publish_on' => 'publish_state', 'unpublish_on' => 'unpublish_state'] as $date => $state) {
      foreach ($this->getSchedulerNodeTypes(str_replace('_on', '_enable', $date)) as $type) {
        $display = EntityFormDisplay::load("node.$type.default");
        if (!$this->isIcmsBundleModerated('node', $type) || !$display?->getComponent($date)) {
          continue;
        }
        $workflow = \Drupal::service('content_moderation.moderation_information')->getWorkflowForEntityTypeAndBundle('node', $type);
        if (isset($defaults[$state]) && $workflow?->getTypePlugin()->hasState($defaults[$state])) {
          continue;
        }
        $this->assertNotNull($display->getComponent($state), "The '$type' form shows '$state' next to '$date', as it cannot preselect a default.");
        $checked++;
      }
    }
    if (!$checked) {
      $this->markTestSkipped('Every moderated node type that shows a scheduling date gets the default state preselected.');
    }
  }

  /**
   * A draft scheduled for publishing is published on cron.
   */
  public function testScheduledPublishing(): void {
    $this->assertScheduledProcess('publish', 'draft', 'published');
  }

  /**
   * A published node scheduled for unpublishing is archived on cron.
   */
  public function testScheduledUnpublishing(): void {
    $this->assertScheduledProcess('unpublish', 'published', 'archived');
  }

  /**
   * Schedules a node of every type and checks that cron processes it.
   *
   * Moderated types move from one state to another; a type whose workflow
   * lacks them or the transition is a deviation, skipped after the others are
   * checked. Types without moderation only have their status checked.
   *
   * @param string $process
   *   The process: 'publish' or 'unpublish'.
   * @param string $from
   *   The moderation state the node starts in.
   * @param string $to
   *   The moderation state chosen next to the date.
   */
  protected function assertScheduledProcess(string $process, string $from, string $to): void {
    $publish = $process === 'publish';
    $nodes = [];
    $deviations = [];
    foreach ($this->getSchedulerNodeTypes($process . '_enable') as $type) {
      $moderated = $this->isIcmsBundleModerated('node', $type);
      if ($moderated) {
        $workflow = \Drupal::service('content_moderation.moderation_information')->getWorkflowForEntityTypeAndBundle('node', $type)->getTypePlugin();
        if (!$workflow->hasState($from) || !$workflow->hasState($to) || !$workflow->hasTransitionFromStateToState($from, $to)) {
          $deviations[] = "the workflow of '$type' has no transition from '$from' to '$to'";
          continue;
        }
      }
      $node = $this->createSchedulingNode($type, $moderated ? ['moderation_state' => $from] : ['status' => !$publish]);
      $this->assertSame(!$publish, $node->isPublished(), "The '$type' node starts " . ($publish ? 'unpublished.' : 'published.'));
      $node->set($process . '_on', \Drupal::time()->getRequestTime() - 60);
      if ($moderated) {
        $this->assertTrue($node->hasField($process . '_state'), "The moderated '$type' node has the '{$process}_state' field of scheduler_content_moderation_integration.");
        $node->set($process . '_state', $to);
      }
      $this->saveScheduled($node);
      $nodes[$type] = [(int) $node->id(), $moderated];
    }

    $this->skipIfOtherContentIsDue($process, array_column($nodes, 0));
    $publish ? \Drupal::service('scheduler.manager')->publish() : \Drupal::service('scheduler.manager')->unpublish();

    foreach ($nodes as $type => [$nid, $moderated]) {
      $node = $this->reloadNode($nid);
      $this->assertSame($publish, $node->isPublished(), "Scheduled {$process}ing changed the status of the '$type' node.");
      $this->assertTrue($node->get($process . '_on')->isEmpty(), "The '$type' node's {$process}ing date was consumed.");
      if ($moderated) {
        $this->assertSame($to, $node->get('moderation_state')->value, "Scheduled {$process}ing moved the '$type' node to '$to'.");
      }
    }
    if ($deviations) {
      $this->skipDeviation('Scheduled ' . $process . 'ing is not checked where ' . implode('; ', $deviations) . '. Cover the project workflow in a project test.');
    }
  }

  /**
   * Skips the test when content other than the test's nodes is due.
   *
   * Same selection as SchedulerManager::publish() and ::unpublish(), so the
   * process run next touches the test's nodes only.
   *
   * @param string $process
   *   The process: 'publish' or 'unpublish'.
   * @param int[] $own_nids
   *   The IDs of the test's nodes.
   */
  protected function skipIfOtherContentIsDue(string $process, array $own_nids): void {
    $scheduler = \Drupal::service('scheduler.manager');
    $due = [];
    foreach ($scheduler->getPlugins() as $entity_type_id => $plugin) {
      $types = $scheduler->getEnabledTypes($entity_type_id, $process);
      if (!$types) {
        continue;
      }
      $query = \Drupal::entityTypeManager()->getStorage($entity_type_id)->getQuery()
        ->accessCheck(FALSE)
        ->condition($process . '_on', \Drupal::time()->getRequestTime(), '<=');
      if ($plugin->typeFieldName()) {
        $query->condition($plugin->typeFieldName(), $types, 'IN');
      }
      if ($plugin->entityTypeObject()->isRevisionable()) {
        $query->latestRevision();
      }
      $ids = array_values($query->execute());
      $ids = $entity_type_id === 'node' ? array_diff($ids, $own_nids) : $ids;
      if ($ids) {
        $due[] = $entity_type_id . ' ' . implode(', ', $ids);
      }
    }
    if ($due) {
      $this->markTestSkipped("Scheduled {$process}ing is not run: other content is due ({$process}_on in the past), and Scheduler would process it too. Run cron, or fix the items it skips: " . implode('; ', $due) . '.');
    }
  }

  /**
   * Node types with a Scheduler process enabled; skips when there are none.
   *
   * @param string $setting
   *   The setting: 'publish_enable' or 'unpublish_enable'.
   *
   * @return string[]
   *   Node type IDs.
   */
  protected function getSchedulerNodeTypes(string $setting): array {
    $types = [];
    foreach (NodeType::loadMultiple() as $id => $type) {
      if ($type->getThirdPartySetting('scheduler', $setting, FALSE)) {
        $types[] = $id;
      }
    }
    if (!$types) {
      $this->markTestSkipped("No node type has the Scheduler setting '$setting' enabled.");
    }
    return $types;
  }

  /**
   * Creates a node of a type without validating its content.
   */
  protected function createSchedulingNode(string $type, array $values): NodeInterface {
    $values += ['type' => $type] + $this->getIcmsContentDefaults('node', $type) + [
      'title' => 'ICMS scheduling test ' . $this->getRandomGenerator()->word(8),
    ];
    $node = Node::create($values);
    $this->fillRequiredFields($node);
    $node->save();
    $this->markEntityForCleanup($node);
    return $node;
  }

  /**
   * Saves a node after asserting its scheduling fields validate.
   */
  protected function saveScheduled(NodeInterface $node): void {
    $messages = [];
    foreach ($node->validate()->getByFields(static::SCHEDULING_FIELDS) as $violation) {
      $messages[] = $violation->getPropertyPath() . ': ' . strip_tags((string) $violation->getMessage());
    }
    // A date in the past is rejected by the form, which is what cron needs
    // here; it is not a scheduling misconfiguration.
    $messages = array_filter($messages, fn (string $message): bool => !preg_match('/^(un)?publish_on/', $message));
    $this->assertSame([], array_values($messages), "The '{$node->bundle()}' node's scheduling validates.");
    $node->save();
  }

  /**
   * Loads a node bypassing the static cache.
   */
  protected function reloadNode(int $nid): NodeInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache([$nid]);
    $node = $storage->load($nid);
    $this->assertInstanceOf(NodeInterface::class, $node);
    return $node;
  }

}
