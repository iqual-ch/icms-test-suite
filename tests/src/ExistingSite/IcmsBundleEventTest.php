<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\Core\ParamConverter\ParamNotConvertedException;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Utility\Utility;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\TermInterface;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Iqual\IcmsTestSuite\ExistingSite\IcmsBundleContractTestBase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingExceptionInterface;

/**
 * Contract of the event bundle: occurrences, listing, registrations, URLs.
 *
 * Skipped where icms_bundle_event_logic is not installed.
 */
#[Group('icms')]
#[Group('icms_bundle_event')]
class IcmsBundleEventTest extends IcmsBundleContractTestBase {

  protected const ICMS_BUNDLE = 'event';

  /**
   * {@inheritdoc}
   *
   * An event requires at least one occurrence paragraph with a date.
   */
  protected function getNodeValues(): array {
    $start = strtotime('tomorrow 10:00');
    $occurrence = $this->createIcmsParagraph('icms_event_occurrence', [
      'field_icms_date' => [
        'value' => $start,
        'end_value' => $start + 3600,
        'duration' => 60,
      ],
    ]);
    return ['field_icms_event_occurrence' => [$occurrence]];
  }

  /**
   * {@inheritdoc}
   *
   * The events listing is not the generic one: it queries `events_listing`
   * (one item per occurrence) sorted by start date and keeps the page it sits
   * on, see the events listing tests below.
   *
   * The event bundle ships no `node__icms_event` metatag defaults, unlike the
   * other content bundles, so events get no Schema.org structured data
   * (product defect ICMS-937). Events still get title and canonical from the
   * content defaults, which testMetatagsResolveForTheNode() asserts. That
   * opt-out applies only while the defaults are missing, so shipping them (or
   * a project adding its own) turns the test on by itself.
   */
  protected function getContractOptOuts(): array {
    $opt_outs = [
      'listing_query' => 'The events listing queries events_listing (one item per occurrence), not the node indexes the generic listing finds; testEventsListingSearchReturnsResultsAndTopicFacet() covers its round trip.',
      'listing_sort' => 'The events listing sorts the occurrences of events_listing by start date; testEventsListingSearchReturnsResultsAndTopicFacet() covers it.',
      'listing_exclusion' => 'The events listing keeps the page it sits on (exclude-current-node is off).',
    ];
    $defaults = \Drupal::moduleHandler()->moduleExists('metatag') ? \Drupal::entityTypeManager()->getStorage('metatag_defaults')->load('node__icms_event') : NULL;
    if ($defaults === NULL) {
      $opt_outs['metatag_defaults'] = 'Known product defect ICMS-937: the event bundle ships no node__icms_event metatag defaults, so events have no Schema.org structured data. Nothing to do in the project; the test runs again once the bundle ships them.';
    }
    return $opt_outs;
  }

  /**
   * The bundle ships the dedicated occurrence date formats.
   */
  public function testEventDateFormatsExist(): void {
    $storage = \Drupal::entityTypeManager()->getStorage('date_format');
    $this->assertNotNull($storage->load('icms_event_date'));
    $this->assertNotNull($storage->load('icms_event_time'));
  }

  /**
   * The events listing index carries no language field (ICMS-744).
   *
   * Occurrence paragraphs are not translatable; a language field on the
   * index would partition the listing and calendar per request language.
   */
  public function testEventsListingIndexHasNoLanguageField(): void {
    $index = \Drupal::entityTypeManager()->getStorage('search_api_index')->load('events_listing');
    $this->assertNotNull($index);
    $this->assertNull($index->getField('langcode'), 'The events_listing index has no langcode field.');
  }

  /**
   * Creates an event with occurrences, flagged for clean-up.
   *
   * @param int $count
   *   The number of occurrences, one day apart.
   * @param \Drupal\taxonomy\TermInterface|null $topic
   *   A topic of the event.
   * @param array $values
   *   Further node values.
   *
   * @return array
   *   The event and its occurrence paragraphs, in this order.
   */
  protected function createEvent(int $count, ?TermInterface $topic = NULL, array $values = []): array {
    $occurrences = [];
    for ($i = 0; $i < $count; $i++) {
      $start = strtotime('tomorrow 10:00') + $i * 86400;
      $occurrences[] = $this->createIcmsParagraph('icms_event_occurrence', [
        'field_icms_date' => [
          'value' => $start,
          'end_value' => $start + 7200,
          'duration' => 120,
        ],
        'field_icms_address' => [
          'country_code' => 'CH',
          'address_line1' => 'Bahnhofstrasse ' . ($i + 1),
          'postal_code' => '8001',
          'locality' => 'Zürich',
        ],
        'field_icms_coordinates' => ['lat' => 47.3769, 'lng' => 8.5417],
      ]);
    }
    $values += [
      'type' => 'icms_event',
      'field_icms_event_occurrence' => $occurrences,
    ];
    if ($topic) {
      $values['field_icms_topics'] = [$topic];
    }
    return [$this->createIcmsNode($values), $occurrences];
  }

  /**
   * Creates a topic term in the vocabulary the event's topics field allows.
   */
  protected function createEventTopic(): TermInterface {
    $field = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'icms_event')['field_icms_topics'] ?? NULL;
    $vocabularies = array_keys($field?->getSetting('handler_settings')['target_bundles'] ?? []);
    if (!$vocabularies) {
      $this->markTestSkipped('This site has no topics vocabulary on events.');
    }
    $term = Term::create([
      'vid' => reset($vocabularies),
      'name' => 'Topic ' . $this->randomMachineName(10),
    ]);
    $term->save();
    $this->markEntityForCleanup($term);
    return $term;
  }

  /**
   * Returns the events_listing index or skips the test.
   */
  protected function getEventsListingIndex(): IndexInterface {
    $index = \Drupal::entityTypeManager()->getStorage('search_api_index')->load('events_listing');
    if ($index === NULL || !$index->status()) {
      $this->markTestSkipped('This site has no enabled events_listing index, which the events listing and calendar query. Enable it (the event bundle ships it) if that is not intended.');
    }
    return $index;
  }

  /**
   * Indexes the occurrences' items into an index and returns their item ids.
   *
   * Items are indexed explicitly: the index tracks changes, but the actual
   * indexing runs after the request, which does not happen inside a test.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param \Drupal\paragraphs\ParagraphInterface[] $occurrences
   *   The occurrences.
   *
   * @return string[]
   *   The item ids.
   */
  protected function indexOccurrences(IndexInterface $index, array $occurrences): array {
    $ids = [];
    foreach ($occurrences as $occurrence) {
      $ids[] = Utility::createCombinedId('entity:paragraph', $occurrence->id() . ':' . $occurrence->language()->getId());
    }
    $this->indexItems($index, $ids, 'The occurrences');
    return $ids;
  }

  /**
   * An event is exposed with all its occurrences, dates, address and parent.
   *
   * The occurrence teaser (`eventOccurrenceTeaser`) renders one occurrence
   * with its parent event, which it reaches through the reverse reference.
   */
  public function testOccurrencesAreExposedThroughGraphql(): void {
    [$event, $occurrences] = $this->createEvent(2);

    $data = $this->graphqlQuery(<<<'GQL'
query event($uuid: String!) {
  entityByUuid(entityType: NODE, uuid: $uuid) {
    ... on NodeIcmsEvent {
      occurrences: fieldIcmsEventOccurrence {
        id
        parentId
        fieldIcmsDateRawField {
          list {
            value
            endValue
            duration
            startDate: formatted(drupalDateFormat: ICMS_EVENT_DATE)
            startTime: formatted(drupalDateFormat: ICMS_EVENT_TIME)
            endDate: endFormatted(drupalDateFormat: ICMS_EVENT_DATE)
            endTime: endFormatted(drupalDateFormat: ICMS_EVENT_TIME)
          }
        }
        fieldIcmsAddress { countryCode addressLine1 locality }
        fieldIcmsCoordinates { lat lng }
        reverseReference {
          parentNode: query(referenceFields: ["field_icms_event_occurrence"], entityType: NODE, limit: 1) {
            items { ... on NodeIcmsEvent { label } }
          }
        }
      }
    }
  }
}
GQL, ['uuid' => $event->uuid()]);

    $exposed = $data['entityByUuid']['occurrences'] ?? [];
    $this->assertCount(2, $exposed, 'Both occurrences are exposed.');
    $ids = array_map(static fn (ParagraphInterface $p): string => (string) $p->id(), $occurrences);
    $this->assertSame($ids, array_column($exposed, 'id'), 'The occurrences keep their order.');

    foreach ($exposed as $delta => $occurrence) {
      $date = $occurrence['fieldIcmsDateRawField']['list'][0] ?? [];
      $expected = $occurrences[$delta]->get('field_icms_date')->first();
      $this->assertEquals($expected->value, $date['value'], "Occurrence $delta exposes its start.");
      $this->assertEquals($expected->end_value, $date['endValue'], "Occurrence $delta exposes its end.");
      $this->assertSame(120, (int) $date['duration']);
      foreach (['startDate', 'startTime', 'endDate', 'endTime'] as $formatted) {
        $this->assertNotEmpty($date[$formatted] ?? NULL, "Occurrence $delta has a formatted '$formatted' (ICMS_EVENT_DATE / ICMS_EVENT_TIME formats).");
      }
      $this->assertSame('CH', $occurrence['fieldIcmsAddress']['countryCode'] ?? NULL);
      $this->assertSame('Zürich', $occurrence['fieldIcmsAddress']['locality'] ?? NULL);
      $this->assertEqualsWithDelta(47.3769, $occurrence['fieldIcmsCoordinates']['lat'] ?? NULL, 0.0001);
      $this->assertEqualsWithDelta(8.5417, $occurrence['fieldIcmsCoordinates']['lng'] ?? NULL, 0.0001);
      $this->assertSame(
        $event->label(),
        $occurrence['reverseReference']['parentNode']['items'][0]['label'] ?? NULL,
        "Occurrence $delta resolves its parent event."
      );
    }
  }

  /**
   * The events_listing index is wired as the listing and calendar expect.
   *
   * Presence only: a project may add processors and fields.
   */
  public function testEventsListingIndexIsWired(): void {
    $index = $this->getEventsListingIndex();
    $this->assertTrue($index->isValidDatasource('entity:paragraph'), 'The index indexes paragraphs: one item per occurrence.');
    $bundles = $index->getDatasource('entity:paragraph')->getConfiguration()['bundles'] ?? [];
    $selected = in_array('icms_event_occurrence', $bundles['selected'] ?? [], TRUE);
    $this->assertTrue(!empty($bundles['default']) ? !$selected : $selected, 'The index covers icms_event_occurrence paragraphs.');
    $this->assertArrayHasKey('event_occurrence_parent_fields', $index->getProcessors(), 'The parent fields processor is enabled.');
    foreach (['event_date_start', 'event_date_end', 'nid', 'parent_status', 'topics'] as $field) {
      $this->assertNotNull($index->getField($field), "The index has the field '$field' the frontend filters and sorts by.");
    }
  }

  /**
   * Each occurrence is its own result, carrying the parent's status and topics.
   */
  #[Group('icms_search')]
  public function testEventsListingReturnsOneResultPerOccurrence(): void {
    $index = $this->getEventsListingIndex();
    $topic = $this->createEventTopic();
    [$event, $occurrences] = $this->createEvent(2, $topic);
    $ids = $this->indexOccurrences($index, $occurrences);

    $results = $index->query()->addCondition('nid', (string) $event->id())->execute();
    $this->assertEqualsCanonicalizing($ids, array_keys($results->getResultItems()), 'The event has one result per occurrence.');

    $byTopic = $index->query()->addCondition('topics', $topic->id())->execute();
    $this->assertEqualsCanonicalizing($ids, array_keys($byTopic->getResultItems()), 'Every occurrence is found by the topic of its parent event.');

    $published = $index->query()
      ->addCondition('nid', (string) $event->id())
      ->addCondition('parent_status', TRUE)
      ->execute();
    $this->assertCount(2, $published->getResultItems(), 'Every occurrence carries the published status of its parent event.');
  }

  /**
   * The GraphQL search returns the occurrences and the topic facet with labels.
   *
   * The frontend's listing and the calendar query `events_listing` through
   * `searchApiQuery`.
   */
  #[Group('icms_search')]
  public function testEventsListingSearchReturnsResultsAndTopicFacet(): void {
    $index = $this->getEventsListingIndex();
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['search_api_query'])) {
      $this->markTestSkipped("The GraphQL server does not enable the 'search_api_query' schema extension.");
    }
    $topic = $this->createEventTopic();
    [$event, $occurrences] = $this->createEvent(2, $topic);
    $this->indexOccurrences($index, $occurrences);

    $data = $this->graphqlQuery(<<<'GQL'
query events($filter: SearchApiQueryFilterInput) {
  searchApiQuery(
    indexId: "events_listing"
    filter: $filter
    facets: ["topics"]
    sort: [{ field: "event_date_start", direction: ASC }]
  ) {
    count
    results {
      __typename
      ... on ParagraphIcmsEventOccurrence { id }
    }
    facets {
      field
      filter { id label }
      count
    }
  }
}
GQL, ['filter' => ['conditions' => [['field' => 'nid', 'value' => [(string) $event->id()]]]]]);

    $search = $data['searchApiQuery'];
    $this->assertGreaterThanOrEqual(2, $search['count'], 'The search counts both occurrences.');
    $this->assertSame(['ParagraphIcmsEventOccurrence', 'ParagraphIcmsEventOccurrence'], array_column($search['results'], '__typename'));
    $this->assertSame(
      array_map(static fn (ParagraphInterface $p): string => (string) $p->id(), $occurrences),
      array_column($search['results'], 'id'),
      'The occurrences are sorted by their start date.'
    );

    $facet = NULL;
    foreach ($search['facets'] as $candidate) {
      if (($candidate['filter']['id'] ?? NULL) == $topic->id()) {
        $facet = $candidate;
      }
    }
    $this->assertNotNull($facet, 'The topics facet contains the topic of the event.');
    $this->assertSame($topic->label(), $facet['filter']['label'], 'The facet resolves the label of the topic.');
    $this->assertSame(2, $facet['count']);
  }

  /**
   * The registration webform is installed and the event type may reference it.
   */
  public function testRegistrationWebformIsInstalled(): void {
    if (!\Drupal::moduleHandler()->moduleExists('webform')) {
      $this->markTestSkipped('The webform module is not installed on this site.');
    }
    $this->assertNotNull(\Drupal::entityTypeManager()->getStorage('webform')->load('icms_event_registration'), 'The registration webform exists.');
    $this->assertArrayHasKey('field_icms_webform', \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'icms_event'));
  }

  /**
   * The registrations screen is only open to those who may see registrations.
   *
   * The routes check the permission and that the node is an event. A project
   * route on the same path can win over the product's (on equal fit the router
   * takes the first by name), so the access is checked on the route the router
   * matches for each path, not on the product's: a shadowing route still has
   * to deny anonymous visitors and nodes that are not events (the latter for a
   * user with every permission, as its own requirements are the project's).
   * Checked through the access manager, so neither a project's own controller
   * nor a login redirect for denied requests (r4032login) changes the outcome.
   * The visitor without the permission is anonymous: which roles hold it is
   * the project's decision.
   */
  public function testRegistrationsRouteIsGuardedByPermission(): void {
    $names = ['icms_bundle_event_logic.registrations', 'icms_bundle_event_logic.registrations_export'];
    $routes = \Drupal::service('router.route_provider')->getRoutesByNames($names);
    $missing = array_diff($names, array_keys($routes));
    if ($missing) {
      $this->markTestSkipped('The project removed or renamed the registrations routes (' . implode(', ', $missing) . '). If it guards its own registrations screen, cover that in a project test.');
    }
    if (Role::load(RoleInterface::ANONYMOUS_ID)?->hasPermission('view event registrations')) {
      $this->markTestSkipped("Anonymous visitors hold 'view event registrations' on this site, so no visitor is denied the registrations. Revoke the permission from the anonymous role if that is not intended.");
    }
    [$event] = $this->createEvent(1);
    $page = $this->createIcmsNode();

    $allowed = $this->createUser(['view event registrations']);
    $everything = $this->createUser(array_keys(\Drupal::service('user.permissions')->getPermissions()));
    $anonymous = new AnonymousUserSession();
    foreach ($routes as $name => $route) {
      $event_path = str_replace('{node}', (string) $event->id(), $route->getPath());
      $page_path = str_replace('{node}', (string) $page->id(), $route->getPath());
      [$event_route, $event_access] = $this->matchRegistrationsPath($event_path, $name);
      [$page_route, $page_access] = $this->matchRegistrationsPath($page_path, $name);
      $served_by = static fn (string $matched): string => $matched === $name
        ? "'$name'"
        : "the project's route '$matched', which shadows '$name' on this path. Give '$matched' the access requirements of '$name' (the 'view event registrations' permission, events only) or remove it";

      if ($event_route === $name) {
        $this->assertTrue($event_access($allowed), "A user with the permission may open '$event_path' ('$name'). If the project guards the route differently on purpose, skip " . static::class . "::testRegistrationsRouteIsGuardedByPermission in \$settings['icms_test_suite'].");
      }
      $this->assertFalse($event_access($anonymous), "A visitor without the permission may open the registrations '$event_path', served by " . $served_by($event_route) . '.');
      $this->assertFalse($page_access($everything), "The registrations '$page_path' open for a node that is not an event, served by " . $served_by($page_route) . '.');
    }
  }

  /**
   * Matches a path like the router does and returns its route and access.
   *
   * @param string $path
   *   The path, without language prefix.
   * @param string $product_route
   *   The product route the path is from, for the failure message.
   *
   * @return array{0: string, 1: \Closure(\Drupal\Core\Session\AccountInterface): bool}
   *   The name of the matched route and a callable checking an account's
   *   access to the matched request.
   */
  protected function matchRegistrationsPath(string $path, string $product_route): array {
    $request = Request::create($path);
    try {
      $request->attributes->add(\Drupal::service('router.no_access_checks')->matchRequest($request));
    }
    catch (RoutingExceptionInterface | ParamNotConvertedException $e) {
      $this->fail("The path '$path' of '$product_route' matches no route: " . $e->getMessage());
    }
    $access = static fn (AccountInterface $account): bool => \Drupal::service('access_manager')->checkRequest($request, $account);
    return [(string) $request->attributes->get(RouteObjectInterface::ROUTE_NAME), $access];
  }

  /**
   * An event is served under the alias of its language's pathauto pattern.
   *
   * Languages without a pattern for events are skipped: a project may serve
   * them differently. The pattern's static prefix (`/events/`) is compared,
   * not the whole pattern, so a project can change the tokens after it.
   */
  #[Group('icms_routing')]
  public function testEventGetsAliasPerLanguageAndRouteResolves(): void {
    $this->requireLanguagePathPrefixes();
    if (!\Drupal::moduleHandler()->moduleExists('pathauto')) {
      $this->markTestSkipped('Pathauto is not installed on this site.');
    }
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['routing'])) {
      $this->markTestSkipped("The GraphQL server does not enable the 'routing' schema extension.");
    }
    $prefixes = $this->getEventAliasPrefixes();
    if (!$prefixes) {
      $this->markTestSkipped('This site has no pathauto pattern for events, so they are served under /node/{nid}. Add a pattern (the event bundle ships one per language) if that is not intended.');
    }

    [$source] = $this->createEvent(1, NULL, ['langcode' => $this->getDefaultLangcode(), 'title' => $this->getUniqueIcmsTitle($this->getDefaultLangcode())]);
    $event = $this->addEventTranslations($source);
    $checked = 0;
    foreach ($this->getIcmsNodeLangcodes($event) as $langcode) {
      if (!isset($prefixes[$langcode])) {
        continue;
      }
      $path = $this->getIcmsNodePath($event, $langcode);
      $languagePrefix = $this->getLanguagePathPrefix($langcode);
      $alias = $languagePrefix !== '' && str_starts_with($path, "/$languagePrefix/") ? substr($path, strlen($languagePrefix) + 1) : $path;
      $this->assertStringStartsWith($prefixes[$langcode], $alias, "The '$langcode' event is served under the prefix of its pattern.");

      $route = $this->graphqlQuery('query route($path: String!) { route(path: $path) { __typename ... on EntityUrl { entity { uuid ... on Node { langcode } } } } }', ['path' => $path], $langcode)['route'] ?? NULL;
      $this->assertSame('EntityCanonicalUrl', $route['__typename'] ?? NULL, "The path '$path' resolves.");
      $this->assertSame($event->uuid(), $route['entity']['uuid'] ?? NULL);
      $this->assertSame($langcode, $route['entity']['langcode'] ?? NULL);
      $checked++;
    }
    $this->assertGreaterThan(0, $checked, 'At least one language has an event pattern.');
  }

  /**
   * Adds a translation of the event in every other site language.
   */
  protected function addEventTranslations(NodeInterface $event): NodeInterface {
    if (!\Drupal::service('content_translation.manager')->isEnabled('node', 'icms_event')) {
      return $event;
    }
    foreach (array_diff($this->getSiteLangcodes(), [$event->language()->getId()]) as $langcode) {
      $this->addIcmsTranslation($event, $langcode, ['title' => $this->getUniqueIcmsTitle($langcode)])->save();
    }
    return $event;
  }

  /**
   * Returns the static alias prefix of the event pattern per language.
   *
   * @return string[]
   *   Prefixes like `/events/`, keyed by langcode.
   */
  protected function getEventAliasPrefixes(): array {
    $prefixes = [];
    $patterns = \Drupal::entityTypeManager()->getStorage('pathauto_pattern')->loadMultiple();
    foreach ($patterns as $pattern) {
      if ($pattern->getType() !== 'canonical_entities:node' || !$pattern->status()) {
        continue;
      }
      $bundles = [];
      $langcodes = [];
      foreach ($pattern->getSelectionConditions() as $condition) {
        $configuration = $condition->getConfiguration();
        $bundles = array_merge($bundles, array_keys($configuration['bundles'] ?? []));
        $langcodes = array_merge($langcodes, array_keys($configuration['langcodes'] ?? []));
      }
      if (!in_array('icms_event', $bundles, TRUE)) {
        continue;
      }
      $prefix = explode('[', $pattern->getPattern())[0];
      foreach ($langcodes as $langcode) {
        $prefixes[$langcode] = $prefix;
      }
    }
    return array_filter($prefixes, static fn (string $prefix): bool => str_starts_with($prefix, '/') && strlen($prefix) > 1);
  }

}
