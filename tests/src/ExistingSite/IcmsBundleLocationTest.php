<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Iqual\IcmsTestSuite\ExistingSite\IcmsBundleContractTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract of the location bundle: structured fields exposed through GraphQL.
 *
 * Skipped where icms_bundle_location_logic is not installed.
 */
#[Group('icms')]
#[Group('icms_bundle_location')]
class IcmsBundleLocationTest extends IcmsBundleContractTestBase {

  protected const ICMS_BUNDLE = 'location';

  /**
   * {@inheritdoc}
   *
   * A location requires an address and coordinates.
   */
  protected function getNodeValues(): array {
    return [
      'field_icms_address' => [
        'country_code' => 'CH',
        'address_line1' => 'Bahnhofstrasse 1',
        'postal_code' => '8001',
        'locality' => 'Zürich',
      ],
      'field_icms_coordinates' => ['lat' => 47.3769, 'lng' => 8.5417],
    ];
  }

  /**
   * The structured fields of a location, as an editor fills them.
   */
  protected function getStructuredValues(): array {
    return $this->getNodeValues() + [
      'field_icms_email' => 'info@example.com',
      'field_icms_phone' => '+41 44 123 45 67',
      'field_icms_opening_hours' => [
        ['day' => 1, 'starthours' => 900, 'endhours' => 1200, 'comment' => ''],
        ['day' => 1, 'starthours' => 1300, 'endhours' => 1700, 'comment' => ''],
        ['day' => 6, 'starthours' => 1000, 'endhours' => 1400, 'comment' => 'Saturday'],
      ],
    ];
  }

  /**
   * Address, coordinates, contact data and opening hours are exposed.
   *
   * The map, the teaser and the location page read these fields; the checks
   * are on presence and type, not on how a project formats them.
   */
  public function testStructuredFieldsAreExposed(): void {
    $node = $this->createIcmsNode(['type' => 'icms_location'] + $this->getStructuredValues());

    $data = $this->graphqlQuery(<<<'GQL'
query location($uuid: String!) {
  entityByUuid(entityType: NODE, uuid: $uuid) {
    ... on NodeIcmsLocation {
      fieldIcmsAddress { countryCode addressLine1 postalCode locality }
      coordinates: fieldIcmsCoordinates { lat lng }
      fieldIcmsEmail
      fieldIcmsPhone
      fieldIcmsOpeningHours { day starthours endhours comment }
    }
  }
}
GQL, ['uuid' => $node->uuid()]);

    $location = $data['entityByUuid'] ?? [];
    $this->assertSame('CH', $location['fieldIcmsAddress']['countryCode'] ?? NULL, 'The address has its country code.');
    $this->assertSame('Bahnhofstrasse 1', $location['fieldIcmsAddress']['addressLine1'] ?? NULL);
    $this->assertSame('8001', $location['fieldIcmsAddress']['postalCode'] ?? NULL);
    $this->assertSame('Zürich', $location['fieldIcmsAddress']['locality'] ?? NULL);

    $this->assertIsFloat($location['coordinates']['lat'] ?? NULL, 'The latitude is a number.');
    $this->assertIsFloat($location['coordinates']['lng'] ?? NULL, 'The longitude is a number.');
    $this->assertEqualsWithDelta(47.3769, $location['coordinates']['lat'], 0.0001);
    $this->assertEqualsWithDelta(8.5417, $location['coordinates']['lng'], 0.0001);

    $this->assertSame('info@example.com', $location['fieldIcmsEmail'] ?? NULL);
    $this->assertNotEmpty($location['fieldIcmsPhone'] ?? NULL, 'The phone number is exposed.');

    $hours = $location['fieldIcmsOpeningHours'] ?? [];
    $this->assertCount(3, $hours, 'Every opening hours item is exposed.');
    foreach ($hours as $item) {
      $this->assertIsInt($item['day']);
      $this->assertIsInt($item['starthours']);
      $this->assertIsInt($item['endhours']);
    }
    $this->assertSame([1, 1, 6], array_column($hours, 'day'));
    $this->assertSame([900, 1300, 1000], array_column($hours, 'starthours'));
    $this->assertSame([1200, 1700, 1400], array_column($hours, 'endhours'));
  }

  /**
   * A location without the optional contact data resolves with them empty.
   *
   * Only address and coordinates are required: the schema has to expose email
   * and phone as nullable (graphqlQuery() fails on a GraphQL error), so a
   * location page without them renders. Opening hours come with default
   * values, which a project may change, so only their shape is checked.
   */
  public function testOptionalFieldsMayBeEmpty(): void {
    $node = $this->createIcmsNode(['type' => 'icms_location'] + $this->getNodeValues());
    $data = $this->graphqlQuery('query l($uuid: String!) { entityByUuid(entityType: NODE, uuid: $uuid) { ... on NodeIcmsLocation { uuid fieldIcmsEmail fieldIcmsPhone fieldIcmsOpeningHours { day } } } }', ['uuid' => $node->uuid()]);
    $location = $data['entityByUuid'] ?? NULL;
    $this->assertSame($node->uuid(), $location['uuid'] ?? NULL, 'The location without optional data resolves.');
    // NULL unless a project gave the fields a default value.
    $this->assertSame($node->get('field_icms_email')->value, $location['fieldIcmsEmail'], 'An empty email is exposed as null.');
    $this->assertSame($node->get('field_icms_phone')->value, $location['fieldIcmsPhone'], 'An empty phone number is exposed as null.');
    $this->assertIsArray($location['fieldIcmsOpeningHours'], 'The opening hours are a list.');
    foreach ($location['fieldIcmsOpeningHours'] as $item) {
      $this->assertIsInt($item['day']);
    }
  }

  /**
   * Address and coordinates are shared by all translations of a location.
   *
   * The fields are not translatable by design: a translation shows the same
   * place, only title and texts differ. Checked on what the frontend gets under
   * each language prefix. A field a project removed or made translatable is
   * left out; the test skips only when neither field is shared any more.
   */
  #[Group('icms_routing')]
  public function testAddressAndCoordinatesAreSharedAcrossTranslations(): void {
    $this->requireLanguagePathPrefixes();
    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'icms_location');
    $selections = [
      'field_icms_address' => 'fieldIcmsAddress { locality }',
      'field_icms_coordinates' => 'coordinates: fieldIcmsCoordinates { lat }',
    ];
    $deviations = [];
    foreach (array_keys($selections) as $field) {
      if (!isset($definitions[$field])) {
        $deviations[] = "$field is removed";
        unset($selections[$field]);
      }
      elseif ($definitions[$field]->isTranslatable()) {
        $deviations[] = "$field is translatable";
        unset($selections[$field]);
      }
    }
    if (!$selections) {
      $this->skipDeviation("On this site's 'icms_location' " . implode(' and ', $deviations) . ', so translations share no place data. The location recipe ships both fields untranslatable; restore them or turn their translation off if that is not intended.');
    }
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['routing'])) {
      $this->skipDeviation("The GraphQL server does not enable the 'routing' schema extension.");
    }

    $node = $this->createIcmsNodeWithTranslations(['type' => 'icms_location'] + array_intersect_key($this->getNodeValues(), $definitions));
    $langcodes = $this->getIcmsNodeLangcodes($node);
    if (count($langcodes) < 2) {
      if (count($this->getSiteLangcodes()) < 2) {
        $this->markTestSkipped('The site has a single language.');
      }
      $this->skipDeviation('Locations are not translatable on this site.');
    }
    $query = 'query route($path: String!) { route(path: $path) { ... on EntityUrl { entity { ... on NodeIcmsLocation { label langcode ' . implode(' ', $selections) . ' } } } } }';
    foreach ($langcodes as $langcode) {
      $route = $this->graphqlQuery($query, ['path' => $this->getIcmsNodePath($node, $langcode)], $langcode)['route'] ?? NULL;
      $entity = $route['entity'] ?? [];
      $this->assertSame($node->getTranslation($langcode)->label(), $entity['label'] ?? NULL, "The '$langcode' translation is served with its own title.");
      if (isset($selections['field_icms_address'])) {
        $this->assertSame('Zürich', $entity['fieldIcmsAddress']['locality'] ?? NULL, "The '$langcode' translation has the shared address.");
      }
      if (isset($selections['field_icms_coordinates'])) {
        $this->assertEqualsWithDelta(47.3769, $entity['coordinates']['lat'] ?? NULL, 0.0001, "The '$langcode' translation has the shared coordinates.");
      }
    }
  }

}
