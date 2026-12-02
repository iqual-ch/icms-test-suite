<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\node\NodeInterface;
use Drupal\search_api\IndexInterface;
use Drupal\taxonomy\Entity\Term;
use Iqual\IcmsTestSuite\ExistingSite\IcmsBundleExistingSiteBase;
use Iqual\IcmsTestSuite\Traits\IcmsSearchIndexTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract of the search bundle: the GraphQL search query the frontend uses.
 *
 * The bundle enables the `search_api_query` schema extension; the frontend's
 * search page and facets call `searchApiQuery` on it. Skipped where
 * graphql_search_api_query is not installed.
 *
 * The contract is the shape and behaviour of the GraphQL query the frontend
 * sends to the `content_search` index; never the server backend (database,
 * Elasticsearch, …), the processors or the index's field list. A project that
 * serves search from something else (Algolia) skips the group `icms_search`
 * in its settings (see docs/testing.md); the tests also skip where no
 * `content_search` index takes pages.
 */
#[Group('icms')]
#[Group('icms_bundle_search')]
#[Group('icms_search')]
class IcmsBundleSearchTest extends IcmsBundleExistingSiteBase {

  use IcmsSearchIndexTrait;

  protected const ICMS_BUNDLE = 'search';

  /**
   * The search extension is enabled and answers a query on a content index.
   */
  public function testSearchApiQueryResolves(): void {
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    $this->assertNotEmpty($extensions['search_api_query'] ?? NULL, 'The search_api_query schema extension is enabled on the GraphQL server.');

    $indexes = array_filter($this->getSearchIndexes(), static fn ($index) => $index->isValidDatasource('entity:node'));
    $this->assertNotEmpty($indexes, 'An enabled search_api index with a node datasource exists.');

    foreach ($indexes as $index) {
      $data = $this->graphqlQuery(<<<'GQL'
query search($indexId: String!) {
  searchApiQuery(indexId: $indexId, keys: "", limit: 1) {
    count
    facets { id }
    results { __typename }
  }
}
GQL, ['indexId' => $index->id()]);
      $this->assertIsInt($data['searchApiQuery']['count'] ?? NULL, "searchApiQuery on '{$index->id()}' returns a result count.");
      $this->assertIsArray($data['searchApiQuery']['results'] ?? NULL, "searchApiQuery on '{$index->id()}' returns a results list.");
    }
  }

  /**
   * The query the frontend search page sends, reduced to what it renders.
   *
   * `results` are the shapes the `SearchResults` organism and the
   * `Node/<Type>/SearchResult` fragments need; the facet part is the one of
   * `queries/query.contentSearch.graphql`.
   */
  protected const SEARCH_QUERY = <<<'GQL'
query contentSearch($keys: String!, $language: String, $facets: [String!], $limit: Int, $offset: Int, $sort: [SearchApiQuerySortInput!]) {
  searchApiQuery(indexId: "content_search", keys: $keys, language: $language, facets: $facets, limit: $limit, offset: $offset, sort: $sort) {
    count
    facets { field filter { id label } count }
    results {
      __typename
      uuid
      entityBundle
      ... on Node { id label langcode }
      ... on EntityLinkable { url { path } }
      ... on NodeIcmsPage { body fieldIcmsTeaserTitle fieldIcmsTeaserText }
    }
  }
}
GQL;

  /**
   * The facet label query of `queries/facetTermLabels.graphql`.
   */
  protected const FACET_TERM_LABELS_QUERY = <<<'GQL'
query facetTermLabels($ids: [String!]!) {
  terms: entityQuery(entityType: TAXONOMY_TERM, filter: { conditions: [{ field: "tid", value: $ids, operator: IN }] }) {
    items {
      ... on TaxonomyTerm { id label }
    }
  }
}
GQL;

  /**
   * Returns the content_search index; skips the test if there is none.
   */
  protected function requireContentSearchIndex(): IndexInterface {
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['search_api_query'])) {
      $this->skipDeviation("The GraphQL server does not enable the 'search_api_query' schema extension.");
    }
    $index = $this->getSearchIndexes()['content_search'] ?? NULL;
    if (!$index || !$index->isValidDatasource('entity:node') || !$index->hasValidServer()) {
      $this->skipDeviation('No enabled content_search index with a node datasource exists.');
    }
    return $index;
  }

  /**
   * Creates a topic term in the default language, flagged for clean-up.
   *
   * The vocabulary is the one the topics field of a page references; the test
   * is skipped where pages have no such field.
   */
  protected function createTopic(): Term {
    $definition = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'icms_page')['field_icms_topics'] ?? NULL;
    $vocabularies = $definition && $definition->getSetting('target_type') === 'taxonomy_term' ? array_keys($definition->getSetting('handler_settings')['target_bundles'] ?? []) : [];
    if (!$vocabularies) {
      $this->skipDeviation('Pages have no topics field referencing a vocabulary on this site.');
    }
    $term = Term::create([
      'vid' => reset($vocabularies),
      'name' => 'Topic ' . $this->randomMachineName(8),
      'langcode' => $this->getDefaultLangcode(),
    ]);
    $term->save();
    $this->markEntityForCleanup($term);
    return $term;
  }

  /**
   * Creates a page whose title carries the token, optionally translated.
   *
   * Every translation's title carries the token as well, followed by its
   * language, so a keyword search finds all of them.
   *
   * @param string $token
   *   The unique keyword.
   * @param string[] $langcodes
   *   Languages to translate the page into.
   * @param array $values
   *   More node values.
   */
  protected function createSearchPage(string $token, array $langcodes = [], array $values = []): NodeInterface {
    $default = $this->getDefaultLangcode();
    $node = $this->createIcmsNode($values + [
      'title' => "Search $token $default",
      'langcode' => $default,
      'field_icms_teaser_text' => "Teaser of $token",
    ]);
    foreach ($langcodes as $langcode) {
      $this->addIcmsTranslation($node, $langcode, ['title' => "Search $token $langcode"])->save();
    }
    return $node;
  }

  /**
   * Runs the search query like the frontend and returns `searchApiQuery`.
   */
  protected function search(string $keys, string $langcode, array $extra = []): array {
    return $this->graphqlQuery(static::SEARCH_QUERY, ['keys' => $keys, 'language' => $langcode] + $extra, $langcode)['searchApiQuery'] ?? [];
  }

  /**
   * A result carries the fields the search result components render.
   *
   * Title, link, type, language and teaser text per result, and the topics
   * facet for a page that has a topic. The facet's label may be the term id
   * (the frontend resolves it, see testFacetTermIdsResolveToLabels()). The
   * page is looked up among the results, and `count` is only compared with
   * the results returned: a project's search processors (a domain filter)
   * may count items they leave out of the results.
   */
  public function testResultShapeAndTopicFacet(): void {
    $index = $this->requireContentSearchIndex();
    $topic = $this->createTopic();
    $token = 'searchshape' . bin2hex(random_bytes(6));
    $page = $this->createSearchPage($token, [], ['field_icms_topics' => [$topic]]);
    $this->indexNodes($index, [$page]);

    $result = $this->search($token, $page->language()->getId(), ['facets' => ['topics'], 'limit' => 10]);

    $results = array_column($result['results'] ?? [], NULL, 'uuid');
    $this->assertArrayHasKey($page->uuid(), $results, 'The query returns the page.');
    $this->assertGreaterThanOrEqual(count($results), $result['count'] ?? NULL, 'The query counts the results it returns.');
    $entity = $results[$page->uuid()];
    $this->assertSame('NodeIcmsPage', $entity['__typename'], 'The result is typed so the frontend picks the SearchResult component.');
    $this->assertSame('icms_page', $entity['entityBundle']);
    $this->assertSame((string) $page->id(), (string) $entity['id']);
    $this->assertSame($page->getTitle(), $entity['label'], 'The result carries its title.');
    $this->assertSame($page->language()->getId(), $entity['langcode'], 'The result carries its language.');
    $this->assertStringEndsWith($this->getIcmsNodePath($page, $entity['langcode']), $entity['url']['path'] ?? '', 'The result carries the link to the page.');
    $this->assertStringContainsString("Teaser of $token", (string) $entity['fieldIcmsTeaserText'], 'The result carries the teaser text.');
    $this->assertArrayHasKey('body', $entity);
    $this->assertArrayHasKey('fieldIcmsTeaserTitle', $entity);

    $topics = array_column(array_filter($result['facets'] ?? [], static fn (array $facet) => $facet['field'] === 'topics'), 'filter');
    $this->assertContains((string) $topic->id(), array_column($topics, 'id'), 'The topics facet offers the topic of the page.');
  }

  /**
   * The language argument limits the results to that language.
   *
   * The frontend sends the language of the page; a translation must be found
   * in its language and only there.
   */
  public function testLanguageFilterReturnsOnlyThatLanguage(): void {
    $index = $this->requireContentSearchIndex();
    $default = $this->getDefaultLangcode();
    $others = array_diff($this->getSiteLangcodes(), [$default]);
    if (!$others || !\Drupal::moduleHandler()->moduleExists('content_translation')) {
      $this->markTestSkipped('The site has a single language or the content_translation module is not installed.');
    }
    if (!\Drupal::service('content_translation.manager')->isEnabled('node', 'icms_page')) {
      $this->skipDeviation('Pages (icms_page) are not translatable on this site.');
    }
    $this->requireLanguagePathPrefixes();
    $token = 'searchlang' . bin2hex(random_bytes(6));
    $page = $this->createSearchPage($token, $others);
    $this->indexNodes($index, [$page]);

    foreach ($this->getSiteLangcodes() as $langcode) {
      $result = $this->search($token, $langcode, ['limit' => 10]);
      $this->assertSame([$langcode], array_column($result['results'] ?? [], 'langcode'), "A search in '$langcode' returns the '$langcode' translation only.");
      $this->assertSame("Search $token $langcode", $result['results'][0]['label'] ?? NULL, "The '$langcode' result carries the translated title.");
      $this->assertSame($page->uuid(), $result['results'][0]['uuid'] ?? NULL);
    }
  }

  /**
   * Facet term ids resolve to the labels of the terms.
   *
   * The search facets return taxonomy term ids as labels; the frontend
   * resolves them with the `facetTermLabels` query (`useEnrichFacetLabels`).
   */
  public function testFacetTermIdsResolveToLabels(): void {
    $index = $this->requireContentSearchIndex();
    $topic = $this->createTopic();
    $token = 'searchfacet' . bin2hex(random_bytes(6));
    $page = $this->createSearchPage($token, [], ['field_icms_topics' => [$topic]]);
    $this->indexNodes($index, [$page]);

    $result = $this->search($token, $page->language()->getId(), ['facets' => ['topics'], 'limit' => 10]);
    $ids = array_values(array_filter(array_map(
      static fn (array $facet) => $facet['field'] === 'topics' ? (string) ($facet['filter']['id'] ?? '') : '',
      $result['facets'] ?? [],
    )));
    $this->assertContains((string) $topic->id(), $ids, 'The topics facet returns the term id.');

    $data = $this->graphqlQuery(static::FACET_TERM_LABELS_QUERY, ['ids' => $ids], $page->language()->getId());
    $labels = [];
    foreach ($data['terms']['items'] ?? [] as $term) {
      $labels[(string) $term['id']] = $term['label'];
    }
    $this->assertSame($topic->label(), $labels[(string) $topic->id()] ?? NULL, 'The facet term id resolves to the label of the term.');
  }

  /**
   * Limit and offset page through the results without overlap.
   *
   * The results are sorted explicitly: pages created together score equally,
   * and a database backend returns tied rows in no fixed order, so the same
   * page could come back for two offsets. Sorting on the title makes the
   * order the one under test. `count` is not compared with an exact number:
   * a project's search processors may count items they leave out.
   */
  public function testPaginationReturnsDisjointPages(): void {
    $index = $this->requireContentSearchIndex();
    $token = 'searchpage' . bin2hex(random_bytes(6));
    if (!array_key_exists('title_sort', $index->getFields())) {
      $this->skipDeviation('The content_search index has no title_sort field, which the test sorts by for a stable order. Add title_sort (content_search ships it) to run the test.');
    }
    $default = $this->getDefaultLangcode();
    $pages = [
      $this->createSearchPage($token, [], ['title' => "Search $token alpha"]),
      $this->createSearchPage($token, [], ['title' => "Search $token bravo"]),
    ];
    $this->indexNodes($index, $pages);
    $langcode = $default;
    $sort = ['sort' => [['field' => 'title_sort', 'direction' => 'ASC']]];

    $first = $this->search($token, $langcode, ['limit' => 1, 'offset' => 0] + $sort);
    $second = $this->search($token, $langcode, ['limit' => 1, 'offset' => 1] + $sort);
    $third = $this->search($token, $langcode, ['limit' => 1, 'offset' => 2] + $sort);

    $this->assertGreaterThanOrEqual(2, $first['count'] ?? NULL, 'The count is the total, not the page size.');
    $this->assertSame($first['count'] ?? NULL, $second['count'] ?? NULL, 'Every page has the same total.');
    $this->assertCount(1, $first['results'] ?? []);
    $this->assertCount(1, $second['results'] ?? []);
    $this->assertSame([], $third['results'] ?? NULL, 'A page behind the last one is empty.');
    $uuids = [$first['results'][0]['uuid'], $second['results'][0]['uuid']];
    $this->assertSame([$pages[0]->uuid(), $pages[1]->uuid()], $uuids, 'The two pages together return both results, each once, in order.');
  }

}
