<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\ExistingSite;

use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\search_api\IndexInterface;
use Drupal\taxonomy\Entity\Term;
use Iqual\IcmsTestSuite\Traits\IcmsSearchIndexTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * The contract every content bundle shares.
 *
 * A content bundle (news, people, event, …) adds a node type `icms_<name>`
 * that is a blökkli host, a listing paragraph `icms_layout_<name>` and the
 * GraphQL types for both. Bundle test classes extend this, set `ICMS_BUNDLE`
 * and carry `#[Group('icms_bundle_<name>')]`; they add bundle-specific
 * assertions where the bundle has more contract than that.
 *
 * Beyond the node type and the listing paragraph the base pins the contract
 * the content bundles have in common, so a bundle gets it by extending this
 * class: the listing round trip (search index, topic facet, default sort,
 * exclusion of the current node), the per-language path aliases, the teaser
 * fields of the GraphQL type, the metatag defaults, the translation handling
 * and the editorial moderation. Everything is discovered from the site, never
 * assumed, so a project that customized one of these keeps a green suite.
 *
 * A bundle to which an item does not apply opts out by overriding
 * getContractOptOuts(); the item is then skipped with the given reason:
 *
 * @code
 * protected function getContractOptOuts(): array {
 *   return ['listing_sort' => 'The events listing is sorted by date.'];
 * }
 * @endcode
 *
 * The items: `listing`, `listing_query`, `listing_sort`, `listing_exclusion`,
 * `pathauto`, `teaser`, `metatag`, `metatag_defaults`, `translation` and
 * `moderation`.
 * The opt-outs are the product's: a project that deviates skips the test
 * through `$settings['icms_test_suite']` (see IcmsSkipTrait). A bundle with a
 * different contract overrides the hooks instead: getNodeValues(),
 * getListingSort() and getTeaserFields().
 */
abstract class IcmsBundleContractTestBase extends IcmsBundleExistingSiteBase {

  use IcmsSearchIndexTrait;

  /**
   * The bundle's node type.
   */
  protected function getNodeType(): string {
    return 'icms_' . static::ICMS_BUNDLE;
  }

  /**
   * The bundle's listing paragraph type.
   */
  protected function getListingParagraphType(): string {
    return 'icms_layout_' . static::ICMS_BUNDLE;
  }

  /**
   * The node type exists and is a blökkli host with a paragraph field.
   */
  public function testNodeTypeIsBlokkliHost(): void {
    $type = $this->getNodeType();
    $this->assertNotNull(NodeType::load($type), "The node type '$type' exists.");
    $this->assertContains($type, $this->getBlokkliHostBundles()['node'] ?? [], "blökkli is enabled for '$type'.");
    $this->assertNotEmpty($this->getParagraphFields('node', $type), "'$type' has a paragraph reference field.");
  }

  /**
   * The listing paragraph type exists.
   */
  public function testListingParagraphTypeExists(): void {
    $type = $this->getListingParagraphType();
    $this->assertNotNull(ParagraphsType::load($type), "The paragraph type '$type' exists.");
  }

  /**
   * Values for the bundle's own required fields the suite cannot generate.
   *
   * Required plain text and taxonomy fields are filled automatically; a
   * bundle requiring anything else (a date, an address, a nested paragraph)
   * provides it here — a missing value fails the test, it never skips.
   */
  protected function getNodeValues(): array {
    return [];
  }

  /**
   * A published node of the bundle is exposed through GraphQL like Nuxt sees it.
   */
  public function testNodeIsExposedThroughGraphql(): void {
    $node = $this->createIcmsNode(['type' => $this->getNodeType()] + $this->getNodeValues());
    $data = $this->graphqlQuery(<<<'GQL'
query nodeByUuid($uuid: String!) {
  entityByUuid(entityType: NODE, uuid: $uuid) {
    __typename
    uuid
    ... on Node { title }
  }
}
GQL, ['uuid' => $node->uuid()]);

    $expectedType = 'Node' . str_replace('_', '', ucwords($this->getNodeType(), '_'));
    $this->assertSame($expectedType, $data['entityByUuid']['__typename'] ?? NULL, "The node resolves to the GraphQL type '$expectedType'.");
    $this->assertSame($node->uuid(), $data['entityByUuid']['uuid'] ?? NULL);
    $this->assertSame($node->getTitle(), $data['entityByUuid']['title'] ?? NULL);
  }

  /**
   * The route query as the frontend sends it, reduced to what the tests read.
   */
  protected const ROUTE_QUERY = <<<'GQL'
query route($path: String!) {
  route(path: $path) {
    __typename
    ... on EntityUrl {
      routeName
      entity {
        uuid
        entityBundle
        ... on Node { langcode title }
      }
      metatags { id attributes { key value } }
    }
  }
}
GQL;

  /**
   * The listing query as the frontend sends it, with facets and a sort.
   */
  protected const LISTING_QUERY = <<<'GQL'
query listing($indexId: String!, $keys: String, $language: String, $filter: SearchApiQueryFilterInput, $facets: [String!], $sort: [SearchApiQuerySortInput!]) {
  searchApiQuery(indexId: $indexId, keys: $keys, language: $language, filter: $filter, facets: $facets, sort: $sort, limit: 20) {
    count
    results { uuid }
    facets { field filter { id label } count }
  }
}
GQL;

  /**
   * The shared items this bundle does not take part in, with the reason.
   *
   * Keys: `listing`, `listing_query`, `listing_sort`, `listing_exclusion`,
   * `pathauto`, `teaser`, `metatag`, `metatag_defaults`, `translation`,
   * `moderation`. `listing` opts out of every listing test, `listing_query` of
   * the generic listing round trip only (a bundle whose listing queries an
   * index of its own).
   * A listed item is skipped with its reason, so the CI log documents the
   * deviation.
   *
   * @return array<string, string>
   *   Reasons keyed by item.
   */
  protected function getContractOptOuts(): array {
    return [];
  }

  /**
   * Skips the test when the bundle opted out of the shared item.
   */
  protected function requireContractItem(string $item): void {
    $reason = $this->getContractOptOuts()[$item] ?? NULL;
    if ($reason !== NULL) {
      $this->markTestSkipped("The '" . static::ICMS_BUNDLE . "' bundle opts out of the shared '$item' contract: $reason");
    }
  }

  /**
   * The order the bundle's listing requests: the search index sort fields.
   *
   * The generic listing (`DesignSystemOrganismsFacetedListing`) sorts by
   * weight, then by creation date, both descending; a bundle listing that
   * passes its own `sort` overrides this to match. Supported fields: `weight`,
   * `created`, `title_sort`.
   *
   * @return array<int, array{field: string, direction: string}>
   *   The sort, most significant first.
   */
  protected function getListingSort(): array {
    return [
      ['field' => 'weight', 'direction' => 'DESC'],
      ['field' => 'created', 'direction' => 'DESC'],
    ];
  }

  /**
   * The GraphQL fields of the node type the teaser fragment reads.
   *
   * Keyed by GraphQL field name; the value is the Drupal field behind it, or
   * NULL for a field every node has. A teaser field whose Drupal field is gone
   * (a project removed it) is reported as a skip, one the schema no longer
   * exposes although the Drupal field exists fails.
   *
   * @return array<string, string|null>
   *   Drupal field names keyed by GraphQL field name.
   */
  protected function getTeaserFields(): array {
    return [
      'id' => NULL,
      'label' => NULL,
      'url' => NULL,
      'body' => 'body',
      'fieldIcmsImage' => 'field_icms_image',
      'fieldIcmsTeaserPretitle' => 'field_icms_teaser_pretitle',
      'fieldIcmsTeaserTitle' => 'field_icms_teaser_title',
      'fieldIcmsTeaserImage' => 'field_icms_teaser_image',
      'fieldIcmsTeaserText' => 'field_icms_teaser_text',
      'fieldIcmsTeaserLinkLabel' => 'field_icms_teaser_link_label',
    ];
  }

  /**
   * The listing paragraph fields every listing of a content bundle has.
   *
   * @return string[]
   *   The field names.
   */
  protected function getListingParagraphFields(): array {
    return ['field_icms_listing_type', 'field_icms_topics'];
  }

  /**
   * The enabled search indexes a listing of the bundle queries.
   *
   * An index qualifies when it has a node datasource covering the bundle and
   * the `type` field the listing filters on.
   *
   * @return \Drupal\search_api\IndexInterface[]
   *   The indexes keyed by id.
   */
  protected function getBundleListingIndexes(): array {
    $type = $this->getNodeType();
    return array_filter($this->getSearchIndexes(), static function (IndexInterface $index) use ($type): bool {
      if (!$index->isValidDatasource('entity:node') || !$index->hasValidServer() || !array_key_exists('type', $index->getFields())) {
        return FALSE;
      }
      $bundles = $index->getDatasource('entity:node')->getConfiguration()['bundles'] ?? [];
      $selected = in_array($type, $bundles['selected'] ?? [], TRUE);
      return !empty($bundles['default']) ? !$selected : $selected;
    });
  }

  /**
   * Skips the test unless the GraphQL server can answer a listing query.
   *
   * @return \Drupal\search_api\IndexInterface[]
   *   The indexes the listing of the bundle queries.
   */
  protected function requireListingIndexes(): array {
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['search_api_query'])) {
      $this->skipDeviation("The GraphQL server does not enable the 'search_api_query' schema extension.");
    }
    $indexes = $this->getBundleListingIndexes();
    if (!$indexes) {
      $this->skipDeviation("No enabled search index covers '" . $this->getNodeType() . "' with a 'type' field on this site, so the bundle's listing finds nothing. Add the node type and the 'type' field to the index the listing queries (content_search ships both) if that is not intended.");
    }
    return $indexes;
  }

  /**
   * Returns a topic term to tag a node with, or NULL without a topics field.
   */
  protected function createTopicTerm(string $langcode): ?Term {
    $definition = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', $this->getNodeType())['field_icms_topics'] ?? NULL;
    if (!$definition || $definition->getSetting('target_type') !== 'taxonomy_term') {
      return NULL;
    }
    $vocabularies = array_keys($definition->getSetting('handler_settings')['target_bundles'] ?? []);
    if (!$vocabularies) {
      return NULL;
    }
    $term = Term::create([
      'vid' => reset($vocabularies),
      'name' => $this->getRandomGenerator()->word(12),
      'langcode' => $langcode,
    ]);
    $term->save();
    $this->markEntityForCleanup($term);
    return $term;
  }

  /**
   * Runs the listing query and returns the `searchApiQuery` result.
   *
   * @param string $index_id
   *   The search index id.
   * @param string $keys
   *   The fulltext keys.
   * @param string $langcode
   *   The language to query in.
   * @param array $conditions
   *   Filter conditions, like the listing's base filter.
   * @param array $extra
   *   More variables: `facets`, `sort`.
   */
  protected function queryListing(string $index_id, string $keys, string $langcode, array $conditions, array $extra = []): array {
    return $this->graphqlQuery(static::LISTING_QUERY, [
      'indexId' => $index_id,
      'keys' => $keys,
      'language' => $langcode,
      'filter' => ['conditions' => $conditions],
    ] + $extra, $langcode)['searchApiQuery'] ?? [];
  }

  /**
   * The listing paragraph has the fields every content bundle listing has.
   */
  public function testListingParagraphHasListingFields(): void {
    $this->requireContractItem('listing');
    $type = $this->getListingParagraphType();
    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('paragraph', $type);
    foreach ($this->getListingParagraphFields() as $field_name) {
      $this->assertArrayHasKey($field_name, $definitions, "The paragraph type '$type' has $field_name.");
    }
  }

  /**
   * A node of the bundle is found by the listing query, with its topic facet.
   *
   * The `Blokkli/<Bundle>` listing component queries a search index with the
   * node type as a filter and the topics as facet (FacetedListing requests the
   * `topics` facet by default). Every enabled index that covers the bundle is
   * queried the way the frontend does; the node is indexed here (never a
   * site-wide reindex) and found by a unique title token.
   */
  #[Group('icms_search')]
  public function testListingFindsTheNodeAndOffersItsTopic(): void {
    $this->requireContractItem('listing');
    $this->requireContractItem('listing_query');
    $indexes = $this->requireListingIndexes();
    $langcode = $this->getDefaultLangcode();
    $term = $this->createTopicTerm($langcode);
    if (!$term) {
      $this->skipDeviation("The node type '" . $this->getNodeType() . "' has no field_icms_topics referencing a vocabulary on this site, so its listing offers no topic facet. Restore the field from the bundle recipe, or override the listing's facets in the project's frontend.");
    }
    $without_topics = array_keys(array_filter($indexes, static fn (IndexInterface $index): bool => !array_key_exists('topics', $index->getFields())));
    if ($without_topics) {
      $this->skipDeviation("The index '" . implode("', '", $without_topics) . "' the listing of '" . $this->getNodeType() . "' queries has no 'topics' field, which FacetedListing requests as facet. Add it (content_search ships it), or override the listing's facets in the project's frontend.");
    }
    $token = 'listingtrip' . bin2hex(random_bytes(6));
    $node = $this->createIcmsNode([
      'type' => $this->getNodeType(),
      'title' => "Listing $token",
      'langcode' => $langcode,
      'field_icms_topics' => [$term],
    ] + $this->getNodeValues());

    foreach ($indexes as $index) {
      $this->indexNodes($index, [$node]);
      $conditions = [['field' => 'type', 'value' => [$this->getNodeType()]]];
      $result = $this->queryListing($index->id(), $token, $langcode, $conditions, ['facets' => ['topics']]);

      $this->assertContains($node->uuid(), array_column($result['results'] ?? [], 'uuid'), "The listing query on '{$index->id()}' returns the " . $this->getNodeType() . ' node.');
      $topics = [];
      foreach ($result['facets'] ?? [] as $facet) {
        if ($facet['field'] === 'topics') {
          $topics[] = (string) ($facet['filter']['id'] ?? '');
        }
      }
      $this->assertContains((string) $term->id(), $topics, "The topics facet of '{$index->id()}' offers the topic of the node.");
    }
  }

  /**
   * The listing query without the current node: the exclusion of ICMS-653.
   *
   * A listing must not list the page it sits on; the frontend adds a `nid`
   * `NOT_EQUAL` condition for it, so only indexes with a `nid` field qualify.
   */
  #[Group('icms_search')]
  public function testListingExcludesTheCurrentNode(): void {
    $this->requireContractItem('listing');
    $this->requireContractItem('listing_exclusion');
    $indexes = array_filter($this->requireListingIndexes(), static fn (IndexInterface $index): bool => array_key_exists('nid', $index->getFields()));
    if (!$indexes) {
      $this->skipDeviation("No index covering '" . $this->getNodeType() . "' has the 'nid' field the frontend's FacetedListing filters on to leave out the page the listing sits on (ICMS-653); a listing on a node page then fails with an unknown field. Add the node ID as 'nid' to the index the listing queries.");
    }
    $langcode = $this->getDefaultLangcode();
    $token = 'listingtrip' . bin2hex(random_bytes(6));
    $nodes = [];
    foreach (['listed', 'current'] as $role) {
      $nodes[$role] = $this->createIcmsNode([
        'type' => $this->getNodeType(),
        'title' => "Listing $token $role",
        'langcode' => $langcode,
      ] + $this->getNodeValues());
    }

    foreach ($indexes as $index) {
      $this->indexNodes($index, $nodes);
      $type = ['field' => 'type', 'value' => [$this->getNodeType()]];
      $all = array_column($this->queryListing($index->id(), $token, $langcode, [$type])['results'] ?? [], 'uuid');
      $this->assertContains($nodes['current']->uuid(), $all, "Without the exclusion both nodes are listed on '{$index->id()}'.");

      $without = array_column($this->queryListing($index->id(), $token, $langcode, [
        $type,
        ['field' => 'nid', 'value' => [(string) $nodes['current']->id()], 'operator' => 'NOT_EQUAL'],
      ])['results'] ?? [], 'uuid');
      $this->assertContains($nodes['listed']->uuid(), $without, "The other node stays in the results of '{$index->id()}'.");
      $this->assertNotContains($nodes['current']->uuid(), $without, "The node the listing sits on is excluded on '{$index->id()}'.");
    }
  }

  /**
   * The listing returns the nodes in the order the bundle's listing sorts.
   *
   * Three nodes differ in weight, creation date and title; the expected order
   * is computed from getListingSort() and has to be the order the index
   * returns for the same sort the frontend sends.
   */
  #[Group('icms_search')]
  public function testListingSortsLikeTheListingRequests(): void {
    $this->requireContractItem('listing');
    $this->requireContractItem('listing_sort');
    $indexes = $this->requireListingIndexes();
    $sort = $this->getListingSort();
    $langcode = $this->getDefaultLangcode();
    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', $this->getNodeType());
    $has_weight = isset($definitions['field_icms_weight']);
    if (in_array('weight', array_column($sort, 'field'), TRUE) && !$has_weight) {
      $this->skipDeviation("The node type '" . $this->getNodeType() . "' has no field_icms_weight, which its listing sorts by first. Restore the field from the bundle recipe if it was removed by mistake.");
    }

    $token = 'listingtrip' . bin2hex(random_bytes(6));
    $now = time();
    // Weight, age in days and title are all different, so no tie hides a
    // wrong sort and every supported field gives a distinct order.
    $specs = [
      'a' => ['weight' => 1, 'created' => $now - 3 * 86400, 'title' => "Listing $token bravo"],
      'b' => ['weight' => 0, 'created' => $now - 1 * 86400, 'title' => "Listing $token charlie"],
      'c' => ['weight' => 0, 'created' => $now - 2 * 86400, 'title' => "Listing $token alpha"],
    ];
    $nodes = [];
    foreach ($specs as $key => $spec) {
      $nodes[$key] = $this->createIcmsNode([
        'type' => $this->getNodeType(),
        'title' => $spec['title'],
        'created' => $spec['created'],
        'langcode' => $langcode,
      ] + ($has_weight ? ['field_icms_weight' => $spec['weight']] : []) + $this->getNodeValues());
    }

    $expected = array_keys($specs);
    usort($expected, function (string $left, string $right) use ($sort, $specs): int {
      foreach ($sort as $criterion) {
        $field = $criterion['field'] === 'title_sort' ? 'title' : $criterion['field'];
        $order = $specs[$left][$field] <=> $specs[$right][$field];
        if ($order !== 0) {
          return $criterion['direction'] === 'DESC' ? -$order : $order;
        }
      }
      return 0;
    });
    $expected = array_map(static fn (string $key) => $nodes[$key]->uuid(), $expected);

    foreach ($indexes as $index) {
      foreach ($sort as $criterion) {
        if (!array_key_exists($criterion['field'], $index->getFields())) {
          continue 2;
        }
      }
      $this->indexNodes($index, $nodes);
      $result = $this->queryListing($index->id(), $token, $langcode, [['field' => 'type', 'value' => [$this->getNodeType()]]], ['sort' => $sort]);
      $this->assertSame($expected, array_column($result['results'] ?? [], 'uuid'), "The listing on '{$index->id()}' returns the nodes sorted by " . json_encode($sort) . '.');
      return;
    }
    $this->skipDeviation('No index covering the bundle has all fields the listing sorts by (' . implode(', ', array_column($sort, 'field')) . '), so the sorted listing query fails there. Add them to the index the listing queries.');
  }

  /**
   * The bundle's pathauto patterns, found by their node type condition.
   *
   * News has one pattern, the other bundles one per language; both are found
   * the same way, so a project that renames, splits or adds patterns is
   * covered as well.
   *
   * @return \Drupal\pathauto\PathautoPatternInterface[]
   *   The patterns keyed by id.
   */
  protected function getBundlePathautoPatterns(): array {
    if (!\Drupal::moduleHandler()->moduleExists('pathauto')) {
      return [];
    }
    $patterns = [];
    foreach (\Drupal::entityTypeManager()->getStorage('pathauto_pattern')->loadMultiple() as $id => $pattern) {
      if ($pattern->getType() !== 'canonical_entities:node') {
        continue;
      }
      foreach ($pattern->getSelectionConditions() as $condition) {
        if ($condition->getPluginId() === 'entity_bundle:node' && in_array($this->getNodeType(), (array) ($condition->getConfiguration()['bundles'] ?? []), TRUE)) {
          $patterns[$id] = $pattern;
        }
      }
    }
    return $patterns;
  }

  /**
   * Skips the test unless the GraphQL server resolves routes.
   */
  protected function requireRoutingExtension(): void {
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['routing'])) {
      $this->skipDeviation("The GraphQL server does not enable the 'routing' schema extension.");
    }
  }

  /**
   * Every translation of a node gets a language-prefixed alias that resolves.
   *
   * The frontend serves the node under its alias and resolves it with
   * `route(path:)` in the language of the path prefix. Only languages a
   * pattern applies to are asserted: a project may exempt a language.
   */
  #[Group('icms_routing')]
  public function testPathautoAliasResolvesInEveryLanguage(): void {
    $this->requireContractItem('pathauto');
    $this->requireLanguagePathPrefixes();
    if (!\Drupal::moduleHandler()->moduleExists('pathauto')) {
      $this->markTestSkipped('Pathauto is not installed on this site.');
    }
    if (!$this->getBundlePathautoPatterns()) {
      $this->skipDeviation("No pathauto pattern is defined for '" . $this->getNodeType() . "' on this site, so its nodes are served under /node/{nid}. Add a pattern (the bundle recipe ships one) if that is not intended.");
    }
    $this->requireRoutingExtension();

    $node = $this->createIcmsNodeWithTranslations(['type' => $this->getNodeType()] + $this->getNodeValues());
    $generator = \Drupal::service('pathauto.generator');
    $aliased = [];
    foreach ($this->getIcmsNodeLangcodes($node) as $langcode) {
      if ($generator->createEntityAlias($node->getTranslation($langcode), 'return') === NULL) {
        continue;
      }
      $path = $this->getIcmsNodePath($node, $langcode);
      $prefix = $this->getLanguagePathPrefix($langcode);
      $this->assertStringNotContainsString('/node/' . $node->id(), $path, "The '$langcode' translation is served under an alias.");
      if ($prefix !== '') {
        $this->assertStringStartsWith("/$prefix/", $path, "The alias of the '$langcode' translation carries the language prefix.");
      }

      $route = $this->graphqlQuery(static::ROUTE_QUERY, ['path' => $path], $langcode)['route'] ?? NULL;
      $this->assertSame('EntityCanonicalUrl', $route['__typename'] ?? NULL, "The alias '$path' resolves to the node.");
      $this->assertSame($node->uuid(), $route['entity']['uuid'] ?? NULL, $path);
      $this->assertSame($this->getNodeType(), $route['entity']['entityBundle'] ?? NULL, $path);
      $this->assertSame($langcode, $route['entity']['langcode'] ?? NULL, "The alias '$path' resolves to the '$langcode' translation.");
      $aliased[] = $langcode;
    }
    $this->assertNotEmpty($aliased, 'A pathauto pattern of the bundle applies to at least one language of the node.');
  }

  /**
   * The GraphQL type exposes the fields of the bundle's teaser fragment.
   *
   * The teaser is the component the listings render. Checked through
   * introspection (presence, never equality): a field the Drupal node type has
   * but the schema does not expose breaks the teaser query of the frontend. A
   * field a project removed from the node type is only reported.
   */
  public function testGraphqlTypeExposesTheTeaserFields(): void {
    $this->requireContractItem('teaser');
    $this->assertNodeTypeExposesFields($this->getTeaserFields(), 'teaser fragment');
  }

  /**
   * Asserts that the GraphQL type of the node type exposes the given fields.
   *
   * Presence through introspection, never equality. A field the Drupal node
   * type has but the schema does not expose is a failure; a field whose Drupal
   * field a project removed only skips the test with a hint.
   *
   * @param array<string, string|null> $fields
   *   Drupal field names keyed by GraphQL field name, see getTeaserFields().
   * @param string $what
   *   What reads the fields, for the message.
   */
  protected function assertNodeTypeExposesFields(array $fields, string $what): void {
    $type = 'Node' . str_replace('_', '', ucwords($this->getNodeType(), '_'));
    $data = $this->graphqlQuery('query typeFields($name: String!) { __type(name: $name) { fields { name } } }', ['name' => $type]);
    $this->assertNotNull($data['__type'] ?? NULL, "The GraphQL type '$type' exists.");
    $exposed = array_column($data['__type']['fields'] ?? [], 'name');

    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', $this->getNodeType());
    $missing = [];
    $removed = [];
    foreach ($fields as $graphql_name => $drupal_name) {
      if (in_array($graphql_name, $exposed, TRUE)) {
        continue;
      }
      if ($drupal_name === NULL || isset($definitions[$drupal_name])) {
        $missing[] = $graphql_name;
      }
      else {
        $removed[] = "$graphql_name ($drupal_name)";
      }
    }
    $this->assertSame([], $missing, "The GraphQL type '$type' does not expose fields of its $what.");
    if ($removed) {
      $this->skipDeviation("This site's '" . $this->getNodeType() . "' has no Drupal field for " . implode(', ', $removed) . "; the $what of the frontend queries it. Override that fragment in the project's frontend, or restore the field.");
    }
  }

  /**
   * A node of the bundle gets a title and a canonical link from metatag.
   *
   * The defaults are merged the way metatag does it (global, content, then
   * the node type), so a project may keep them on any level. As in
   * MetatagOutputTest for pages, values are compared only where the defaults
   * still use the tokens ICMS ships; the frontend renders the resolved tags
   * of the route.
   */
  #[Group('icms_metatag')]
  public function testMetatagsResolveForTheNode(): void {
    $this->requireContractItem('metatag');
    if (!\Drupal::moduleHandler()->moduleExists('metatag')) {
      $this->markTestSkipped('The metatag module is not installed on this site.');
    }
    $this->requireRoutingExtension();
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['metatag'])) {
      $this->skipDeviation("The GraphQL server does not enable the 'metatag' schema extension.");
    }

    $type = $this->getNodeType();
    $node = $this->createIcmsNode(['type' => $type] + $this->getNodeValues());
    $defaults = \Drupal::service('metatag.manager')->tagsFromEntityWithDefaults($node);
    $this->assertNotEmpty($defaults['title'] ?? NULL, "The metatag defaults of '$type' set a title.");
    $this->assertNotEmpty($defaults['canonical_url'] ?? NULL, "The metatag defaults of '$type' set a canonical URL.");

    $langcode = $node->language()->getId();
    $path = $this->getIcmsNodePath($node, $langcode);
    $route = $this->graphqlQuery(static::ROUTE_QUERY, ['path' => $path], $langcode)['route'] ?? NULL;
    $this->assertSame('EntityCanonicalUrl', $route['__typename'] ?? NULL, "The path '$path' resolves to the node.");
    $tags = [];
    foreach ($route['metatags'] ?? [] as $tag) {
      $tags[$tag['id']] = array_column($tag['attributes'], 'value', 'key');
    }
    $this->assertNotEmpty($tags['title']['content'] ?? NULL, 'The node has a title meta tag.');
    if (is_string($defaults['title']) && str_contains($defaults['title'], '[node:title]')) {
      $this->assertStringContainsString($node->getTitle(), $tags['title']['content'], 'The title meta tag contains the node title.');
    }
    $this->assertArrayHasKey('canonical_url', $tags, 'The node has a canonical link.');
    if ($defaults['canonical_url'] === '[node:url]') {
      $this->assertSame($path, $this->getIcmsUrlPath((string) ($tags['canonical_url']['href'] ?? '')), "The canonical link points to the node's own path.");
    }
  }

  /**
   * The bundle's own metatag defaults, `node__icms_<bundle>`, are in place.
   *
   * They carry what is specific to the bundle, the schema.org structured data;
   * without them a node falls back to the content defaults. Asserted is a
   * schema.org type tag (`schema_<type>_type`, like `schema_article_type`)
   * with a value, whichever type and value a project chose. A project that
   * removed them on purpose skips this test in its settings.
   */
  #[Group('icms_metatag')]
  public function testBundleMetatagDefaultsExist(): void {
    $this->requireContractItem('metatag_defaults');
    if (!\Drupal::moduleHandler()->moduleExists('metatag')) {
      $this->markTestSkipped('The metatag module is not installed on this site.');
    }
    $id = 'node__' . $this->getNodeType();
    $defaults = \Drupal::entityTypeManager()->getStorage('metatag_defaults')->load($id);
    $skip = "Import them from the bundle recipe's config, or, if the project dropped them on purpose, skip " . static::class . "::testBundleMetatagDefaultsExist in \$settings['icms_test_suite'].";
    $this->assertTrue((bool) $defaults?->status(), "The metatag defaults '$id' are missing or disabled: nodes of the bundle fall back to the content defaults and lose the tags the bundle ships (schema.org). $skip");
    $types = array_filter($defaults->get('tags') ?? [], static fn ($value, string $tag): bool => preg_match('/^schema_\w+_type$/', $tag) && $value !== '' && $value !== NULL, ARRAY_FILTER_USE_BOTH);
    $this->assertNotEmpty($types, "The metatag defaults '$id' set no schema.org type (a schema_<type>_type tag), so nodes of the bundle carry no structured data. $skip");
  }

  /**
   * A translation is served in its language and keeps the paragraph languages.
   *
   * Translating the host must neither change the language of the original's
   * paragraphs nor translate them implicitly (see BlokkliParagraphLanguageTest
   * for the page); the frontend asks for each translation under its own
   * language prefix and has to get that translation.
   */
  #[Group('icms_routing')]
  public function testTranslationIsServedInItsLanguageAndKeepsParagraphLanguages(): void {
    $this->requireContractItem('translation');
    $this->requireLanguagePathPrefixes();
    $langcodes = $this->getSiteLangcodes();
    $type = $this->getNodeType();
    if (count($langcodes) < 2) {
      $this->markTestSkipped('The site has a single language.');
    }
    if (!\Drupal::moduleHandler()->moduleExists('content_translation')) {
      $this->markTestSkipped('The content_translation module is not installed on this site.');
    }
    if (!\Drupal::service('content_translation.manager')->isEnabled('node', $type)) {
      $this->skipDeviation("The node type '$type' is not translatable on this site.");
    }
    if (!$this->getBundlePathautoPatterns()) {
      $this->skipDeviation("No pathauto pattern is defined for '$type', so its translations are not served under an alias. Add a pattern (the bundle recipe ships one) if that is not intended.");
    }
    $this->requireRoutingExtension();

    $fields = $this->getParagraphFields('node', $type);
    $this->assertNotEmpty($fields, "'$type' has a paragraph reference field.");
    $field = $fields['field_icms_paragraphs'] ?? reset($fields);
    $allowed = array_keys($field->getSetting('handler_settings')['target_bundles'] ?? []);
    $paragraph_type = in_array('icms_layout_text', $allowed, TRUE) || !$allowed ? 'icms_layout_text' : reset($allowed);
    $default = $this->getDefaultLangcode();

    $paragraph = $this->createIcmsParagraph($paragraph_type, ['langcode' => $default]);
    $node = $this->createIcmsNodeWithTranslations([
      'type' => $type,
      $field->getName() => [$paragraph],
    ] + $this->getNodeValues());
    $translated = array_diff($this->getIcmsNodeLangcodes($node), [$default]);
    $this->assertNotEmpty($translated, "The '$type' node has a translation.");

    foreach ($this->getIcmsNodeLangcodes($node) as $langcode) {
      $path = $this->getIcmsNodePath($node, $langcode);
      $route = $this->graphqlQuery(static::ROUTE_QUERY, ['path' => $path], $langcode)['route'] ?? NULL;
      $this->assertSame($node->uuid(), $route['entity']['uuid'] ?? NULL, "The path '$path' resolves to the node.");
      $this->assertSame($langcode, $route['entity']['langcode'] ?? NULL, "The path '$path' is served in '$langcode'.");
      $this->assertSame($node->getTranslation($langcode)->getTitle(), $route['entity']['title'] ?? NULL, "The '$langcode' translation is served with its own title.");
    }

    $storage = \Drupal::entityTypeManager()->getStorage('paragraph');
    $storage->resetCache([$paragraph->id()]);
    $reloaded = $storage->load($paragraph->id());
    assert($reloaded instanceof ParagraphInterface);
    $this->assertSame($default, $reloaded->language()->getId(), 'Translating the node does not change the language of its paragraphs.');
    foreach ($translated as $langcode) {
      $this->assertFalse($reloaded->hasTranslation($langcode), "Translating the node does not translate its paragraph into '$langcode'.");
    }
  }

  /**
   * The bundle is moderated: a draft is not public, a published node is.
   *
   * Presence of a workflow only — a project may use its own — and its
   * behaviour through the editorial states. The scheduler fields are asserted
   * where the node type has the scheduler enabled. A project that lets
   * anonymous visitors view unpublished content skips the group
   * `icms_moderation`, like EditorialModerationTest does for pages.
   */
  #[Group('icms_moderation')]
  public function testModerationHidesDraftsAndPublishes(): void {
    $this->requireContractItem('moderation');
    $type = $this->getNodeType();
    if (!$this->isIcmsBundleModerated('node', $type)) {
      $this->skipDeviation("The node type '$type' is not under content moderation on this site: there is no draft workflow to check. Add '$type' to a workflow if that is not intended.");
    }
    $workflow = \Drupal::service('content_moderation.moderation_information')->getWorkflowForEntityTypeAndBundle('node', $type);
    foreach (['draft', 'published'] as $state) {
      if (!$workflow->getTypePlugin()->hasState($state)) {
        $this->skipDeviation("The workflow '{$workflow->id()}' of '$type' has no '$state' state; the test knows the shipped editorial states only. Cover the project's own workflow in a project test.");
      }
    }

    $draft = $this->createIcmsNode(['type' => $type, 'moderation_state' => 'draft'] + $this->getNodeValues());
    $this->assertFalse($draft->isPublished(), 'A draft is not published.');
    $published = $this->createIcmsNode(['type' => $type, 'moderation_state' => 'published'] + $this->getNodeValues());
    $this->assertTrue($published->isPublished(), 'A published node is published.');

    $query = 'query nodeByUuid($uuid: String!) { entityByUuid(entityType: NODE, uuid: $uuid) { uuid } }';
    $this->assertNull($this->graphqlQuery($query, ['uuid' => $draft->uuid()])['entityByUuid'] ?? NULL, 'The public GraphQL does not expose a draft.');
    $this->assertSame($published->uuid(), $this->graphqlQuery($query, ['uuid' => $published->uuid()])['entityByUuid']['uuid'] ?? NULL, 'The public GraphQL exposes the published node.');

    $node_type = NodeType::load($type);
    if (\Drupal::moduleHandler()->moduleExists('scheduler') && $node_type->getThirdPartySetting('scheduler', 'publish_enable')) {
      $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', $type);
      $this->assertArrayHasKey('publish_on', $definitions, 'A node type with scheduled publishing has the publish_on field.');
    }
  }

}
