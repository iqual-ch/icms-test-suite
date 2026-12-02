<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Iqual\IcmsTestSuite\ExistingSite\IcmsBundleContractTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract of the people bundle: node type, listing, "listed only", job titles.
 *
 * Skipped where icms_bundle_people_logic is not installed. Beyond the generic
 * bundle contract this pins what the people frontend relies on: a "listed
 * only" person is listed but not advertised in the sitemap, the listing
 * paragraph's sorting option (and its absence) reaches GraphQL, job titles
 * resolve per language, and the teaser fields exist.
 *
 * Fixtures: people get a unique last name (the node title is generated from
 * the names by auto_entitylabel, so the title cannot carry the token).
 */
#[Group('icms')]
#[Group('icms_bundle_people')]
class IcmsBundlePeopleTest extends IcmsBundleContractTestBase {

  protected const ICMS_BUNDLE = 'people';

  /**
   * {@inheritdoc}
   *
   * The title of a person is generated from the names (auto_entitylabel), so
   * the shared tests' unique title token would be lost; a person created with
   * a title gets it as its last name, which ends up in the generated title.
   */
  protected function createIcmsNode(array $values = []): NodeInterface {
    if (($values['type'] ?? NULL) === 'icms_people' && isset($values['title'])) {
      $values += [
        'field_icms_people_firstname' => 'Test',
        'field_icms_people_lastname' => $values['title'],
      ];
    }
    return parent::createIcmsNode($values);
  }

  /**
   * The people listing query, reduced to the entities it returns.
   */
  protected const PEOPLE_QUERY = <<<'GQL'
query people($keys: String, $language: String, $filter: SearchApiQueryFilterInput) {
  searchApiQuery(indexId: "content_search", keys: $keys, language: $language, filter: $filter, limit: 20) {
    results { uuid }
  }
}
GQL;

  /**
   * Creates a person with a unique last name.
   *
   * @param array $values
   *   Additional node values.
   */
  protected function createPerson(array $values = []): NodeInterface {
    $values += [
      'type' => 'icms_people',
      'field_icms_people_firstname' => 'Test',
      'field_icms_people_lastname' => 'Person' . ucfirst(strtolower($this->randomMachineName(10))),
    ];
    return $this->createIcmsNode($values);
  }

  /**
   * {@inheritdoc}
   */
  protected function getTeaserFields(): array {
    return parent::getTeaserFields() + [
      'fieldIcmsPeopleFirstname' => 'field_icms_people_firstname',
      'fieldIcmsPeopleLastname' => 'field_icms_people_lastname',
      'fieldIcmsPeopleJobTitle' => 'field_icms_people_job_title',
      'fieldIcmsPeopleEmail' => 'field_icms_people_email',
      'fieldIcmsPeoplePhone' => 'field_icms_people_phone',
      'fieldIcmsPeopleLink' => 'field_icms_people_link',
      'fieldIcmsPeopleLinkLinkedin' => 'field_icms_people_link_linkedin',
      'fieldIcmsListedOnly' => 'field_icms_listed_only',
    ];
  }

  /**
   * Indexes a node into content_search; skips if it is not indexed there.
   *
   * Indexes exactly this item, never the whole site.
   */
  protected function indexInContentSearch(NodeInterface $node): void {
    $index = $this->getSearchIndexes()['content_search'] ?? NULL;
    if (!$index || !$index->isValidDatasource('entity:node')) {
      $this->skipDeviation('No enabled content_search index with a node datasource exists.');
    }
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['search_api_query'])) {
      $this->skipDeviation("The GraphQL server does not enable the 'search_api_query' schema extension.");
    }
    $this->indexItems($index, [$this->getNodeItemId($node)], 'People');
  }

  /**
   * Returns the UUIDs the people listing query finds for a keyword.
   *
   * The query is the one the listing sends: `searchApiQuery` on
   * `content_search`, filtered by the content type.
   *
   * @return string[]
   *   The UUIDs of the matching people.
   */
  protected function listPeople(string $keys, string $langcode): array {
    $variables = [
      'keys' => $keys,
      'language' => $langcode,
      'filter' => ['conditions' => [['field' => 'type', 'value' => ['icms_people']]]],
    ];
    $data = $this->graphqlQuery(static::PEOPLE_QUERY, $variables, $langcode);
    return array_column($data['searchApiQuery']['results'] ?? [], 'uuid');
  }

  /**
   * A "listed only" person is listed, but not advertised in the sitemap.
   *
   * "Listed only" people appear in listings without a link and are not
   * reachable by direct link, so the sitemap must not list them either; a
   * normal person appears in both. The sitemap entries come from the
   * sitemap's own URL generator for the nodes created here, not from a
   * regenerated sitemap.
   */
  #[Group('icms_search')]
  public function testListedOnlyPersonIsListedButNotInTheSitemap(): void {
    if (!\Drupal::moduleHandler()->moduleExists('simple_sitemap')) {
      $this->markTestSkipped('The simple_sitemap module is not installed on this site.');
    }
    $sitemap = \Drupal::service('simple_sitemap.generator')->getDefaultSitemap();
    if (!$sitemap || !$sitemap->isEnabled()) {
      $this->skipDeviation('The default sitemap variant is not enabled on this site.');
    }
    $generator = \Drupal::service('plugin.manager.simple_sitemap.url_generator')->createInstance('entity');
    $generator->setSitemap($sitemap);
    $entries = static function (NodeInterface $node) use ($generator): array {
      return $generator->generate(['entity_type' => 'node', 'id' => [$node->id()]]);
    };

    // The field defaults to "listed only", so a normal person sets it off.
    $normal = $this->createPerson(['field_icms_listed_only' => FALSE]);
    $listed_only = $this->createPerson(['field_icms_listed_only' => TRUE]);

    if (!$entries($normal)) {
      $this->skipDeviation("People are not indexed in the '{$sitemap->id()}' sitemap variant, so there is no listed-only person to keep out. Index icms_people in the sitemap if that is not intended.");
    }
    $this->assertNotEmpty($entries($normal), 'A normal person is listed in the sitemap.');
    $this->assertSame([], $entries($listed_only), 'A "listed only" person is not listed in the sitemap.');

    // Both are still returned by the listing query.
    $this->indexInContentSearch($normal);
    $this->indexInContentSearch($listed_only);
    $langcode = $normal->language()->getId();
    $this->assertContains($normal->uuid(), $this->listPeople($normal->get('field_icms_people_lastname')->value, $langcode), 'A normal person is returned by the listing query.');
    $this->assertContains($listed_only->uuid(), $this->listPeople($listed_only->get('field_icms_people_lastname')->value, $langcode), 'A "listed only" person is still returned by the listing query.');
  }

  /**
   * The listing paragraph has the sorting option the frontend switches on.
   *
   * The frontend maps `alphabetical` and `weight` to a search sort and
   * treats everything else, including an empty value, as the default. Projects
   * may add options, so only the product's values are asserted.
   */
  public function testListingSortingFieldOffersTheProductOptions(): void {
    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('paragraph', $this->getListingParagraphType());
    $this->assertArrayHasKey('field_icms_sorting', $definitions, 'The people listing paragraph has field_icms_sorting.');
    $storage = FieldStorageConfig::loadByName('paragraph', 'field_icms_sorting');
    $this->assertNotNull($storage, 'The field_icms_sorting storage exists.');
    $options = array_keys(options_allowed_values($storage));
    foreach (['default', 'alphabetical', 'weight'] as $option) {
      $this->assertContains($option, $options, "The sorting option '$option' is offered.");
    }
    $configuration = $this->getGraphqlServer()->get('schema_configuration')['core_composable'] ?? [];
    $this->assertSame('field_icms_sorting', $configuration['fields']['paragraph']['field_icms_sorting'] ?? NULL, 'field_icms_sorting is exposed on paragraphs in the GraphQL schema.');
  }

  /**
   * A listing paragraph without a sorting value is exposed without error.
   *
   * Listings created before the option existed have no value; the frontend
   * has to receive `null` and fall back to the default order (ICMS-584).
   */
  public function testListingParagraphWithoutSortingIsExposedAsNull(): void {
    $paragraph = $this->createIcmsParagraph($this->getListingParagraphType());
    // The field's default value applies on creation; clear it like an
    // existing listing from before the option has none.
    $paragraph->set('field_icms_sorting', NULL)->save();

    $data = $this->graphqlQuery(<<<'GQL'
query listing($uuid: String!) {
  entityByUuid(entityType: PARAGRAPH, uuid: $uuid) {
    __typename
    ... on ParagraphIcmsLayoutPeople { fieldIcmsSorting }
  }
}
GQL, ['uuid' => $paragraph->uuid()]);
    $this->assertSame('ParagraphIcmsLayoutPeople', $data['entityByUuid']['__typename'] ?? NULL);
    $this->assertArrayHasKey('fieldIcmsSorting', $data['entityByUuid']);
    $this->assertNull($data['entityByUuid']['fieldIcmsSorting'], 'A listing without a sorting value exposes null.');
  }

  /**
   * Job titles are a translatable vocabulary resolved in the request language.
   *
   * A project that replaced the job title field or its vocabulary with its own
   * skips: the product's job titles are gone, so there is nothing to check.
   */
  public function testJobTitleResolvesWithItsLabelInTheRequestedLanguage(): void {
    $field = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'icms_people')['field_icms_people_job_title'] ?? NULL;
    $targets = array_keys($field?->getSetting('handler_settings')['target_bundles'] ?? []);
    $gone = match (TRUE) {
      $field === NULL => "'icms_people' has no field_icms_people_job_title",
      $field->getSetting('target_type') !== 'taxonomy_term' || ($targets && !in_array('icms_job_titles', $targets, TRUE)) => "field_icms_people_job_title of 'icms_people' does not reference the icms_job_titles vocabulary",
      Vocabulary::load('icms_job_titles') === NULL => 'the icms_job_titles vocabulary does not exist',
      default => NULL,
    };
    if ($gone !== NULL) {
      $this->skipDeviation("On this site $gone, so the job titles the people recipe ships are replaced or gone; the frontend's people fragments read them as fieldIcmsPeopleJobTitle. Override those fragments in the project's frontend and cover the project's own job titles in a project test, or restore the field and vocabulary from the people recipe.");
    }
    if (!\Drupal::moduleHandler()->moduleExists('content_translation')) {
      $this->markTestSkipped('The content_translation module is not installed on this site.');
    }
    if (!\Drupal::service('content_translation.manager')->isEnabled('taxonomy_term', 'icms_job_titles')) {
      $this->skipDeviation("Job titles are not translatable on this site, so a job title shows the same label in every language. The people recipe enables translation for the vocabulary (language.content_settings.taxonomy_term.icms_job_titles); enable it for the Job titles vocabulary if that is not intended.");
    }
    $this->requireLanguagePathPrefixes();

    $default = $this->getDefaultLangcode();
    $term = Term::create(['vid' => 'icms_job_titles', 'langcode' => $default, 'name' => 'Job ' . $this->randomMachineName(6)]);
    $term->save();
    $this->markEntityForCleanup($term);
    $labels = [$default => $term->label()];
    foreach (array_diff($this->getSiteLangcodes(), [$default]) as $langcode) {
      $labels[$langcode] = "Job $langcode " . $this->randomMachineName(6);
      $this->addIcmsTranslation($term, $langcode, ['name' => $labels[$langcode]]);
    }
    $term->save();

    $person = $this->createIcmsNodeWithTranslations([
      'type' => 'icms_people',
      'field_icms_people_firstname' => 'Test',
      'field_icms_people_lastname' => 'Job' . ucfirst(strtolower($this->randomMachineName(8))),
      'field_icms_people_job_title' => $term->id(),
    ]);

    foreach ($this->getIcmsNodeLangcodes($person) as $langcode) {
      $data = $this->graphqlQuery(<<<'GQL'
query person($uuid: String!) {
  entityByUuid(entityType: NODE, uuid: $uuid) {
    ... on NodeIcmsPeople { fieldIcmsPeopleJobTitle { label } }
  }
}
GQL, ['uuid' => $person->uuid()], $langcode);
      $this->assertSame($labels[$langcode] ?? NULL, $data['entityByUuid']['fieldIcmsPeopleJobTitle']['label'] ?? NULL, "The job title resolves with its '$langcode' label.");
    }
  }

  /**
   * The listing sorts alphabetically by last name and by weight.
   *
   * The frontend maps the sorting option `alphabetical` to `lastname ASC` and
   * `weight` to `weight DESC` (ICMS-584); both fields have to be indexed and
   * sortable in the index the listing queries.
   */
  #[Group('icms_search')]
  public function testListingSortsAlphabeticallyAndByWeight(): void {
    $indexes = array_filter($this->requireListingIndexes(), static fn ($index) => array_key_exists('lastname', $index->getFields()) && array_key_exists('weight', $index->getFields()));
    if (!$indexes) {
      $this->skipDeviation('No index covering people has the lastname and weight fields, so the alphabetical and weight sorting of the people listing fails. Add both to the index the listing queries (the people recipe adds them to content_search).');
    }
    $langcode = $this->getDefaultLangcode();
    $token = 'sortingtrip' . bin2hex(random_bytes(6));
    $people = [];
    // Last names and weights run in opposite order, so neither sort can pass
    // by accident.
    foreach (['bravo' => 1, 'charlie' => 2, 'alpha' => 0] as $name => $weight) {
      $people[$name] = $this->createPerson([
        'field_icms_people_lastname' => "$token $name",
        'field_icms_weight' => $weight,
        'langcode' => $langcode,
      ]);
    }

    $index = reset($indexes);
    $this->indexNodes($index, $people);
    $conditions = [['field' => 'type', 'value' => ['icms_people']]];
    $expectations = [
      'lastname ASC' => [['field' => 'lastname', 'direction' => 'ASC']],
      'weight DESC' => [['field' => 'weight', 'direction' => 'DESC']],
    ];
    $expected = [
      'lastname ASC' => ['alpha', 'bravo', 'charlie'],
      'weight DESC' => ['charlie', 'bravo', 'alpha'],
    ];
    foreach ($expectations as $label => $sort) {
      $result = $this->queryListing($index->id(), $token, $langcode, $conditions, ['sort' => $sort]);
      $uuids = array_column($result['results'] ?? [], 'uuid');
      $this->assertSame(array_map(static fn (string $name) => $people[$name]->uuid(), $expected[$label]), $uuids, "The people listing on '{$index->id()}' is sorted by $label.");
    }
  }

}
