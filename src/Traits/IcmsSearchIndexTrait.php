<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Traits;

use Drupal\node\NodeInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Utility\Utility;

/**
 * Puts given items into a search index, for tests that query it right after.
 *
 * A search index tracks changes, but the actual indexing runs after the
 * request, which never happens inside a test. Tests therefore index exactly
 * the items they created (never a site-wide reindex) and skip when the index
 * does not take them. A backend that commits with a delay (Elasticsearch,
 * Solr) cannot show those items to the query that follows, so tests that use
 * this trait skip there instead of failing at random; a project that wants to
 * skip all of them says so with the group `icms_search` (see IcmsSkipTrait).
 * Tests using the trait carry `#[Group('icms_search')]`.
 *
 * Needs IcmsSkipTrait (part of IcmsExistingSiteBase) for skipDeviation().
 */
trait IcmsSearchIndexTrait {

  /**
   * Indexes every translation of the nodes into the index, and only those.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\node\NodeInterface[] $nodes
   *   The nodes.
   */
  protected function indexNodes(IndexInterface $index, array $nodes): void {
    $ids = [];
    foreach ($nodes as $node) {
      foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
        $ids[] = Utility::createCombinedId('entity:node', $node->id() . ':' . $langcode);
      }
    }
    $this->indexItems($index, $ids, 'The nodes');
  }

  /**
   * Indexes the items with the given combined ids into the index.
   *
   * Skips the test when the index backend commits with a delay, or when the
   * index does not take every item (not covered by its datasource, or
   * excluded by a processor on this site).
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string[] $ids
   *   The combined item ids, like `entity:node/5:en`.
   * @param string $what
   *   What the items are, for the skip message.
   *
   * @return string[]
   *   The ids that were indexed (all of them).
   */
  protected function indexItems(IndexInterface $index, array $ids, string $what = 'The items'): array {
    $this->requireImmediateSearchBackend($index);
    $indexed = $index->indexSpecificItems($index->loadItemsMultiple($ids));
    if (array_diff($ids, $indexed)) {
      $this->skipDeviation("$what are not indexed into '{$index->id()}' on this site (indexed: " . implode(', ', $indexed) . ').');
    }
    return $ids;
  }

  /**
   * Skips the test unless the index serves a query right after indexing.
   *
   * Only the database backend does; others refresh their index with a delay.
   */
  protected function requireImmediateSearchBackend(IndexInterface $index): void {
    $backend = $index->hasValidServer() ? $index->getServerInstance()->getBackend()->getPluginId() : NULL;
    if ($backend !== 'search_api_db') {
      $this->skipDeviation("The index '{$index->id()}' is not served by the search_api_db backend (" . ($backend ?? 'no server') . '), which may show new items only after a delay.');
    }
  }

  /**
   * Returns the combined item id of a node in a language.
   */
  protected function getNodeItemId(NodeInterface $node, ?string $langcode = NULL): string {
    return Utility::createCombinedId('entity:node', $node->id() . ':' . ($langcode ?? $node->language()->getId()));
  }

}
