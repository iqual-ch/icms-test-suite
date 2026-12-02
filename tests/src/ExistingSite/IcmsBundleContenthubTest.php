<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Iqual\IcmsTestSuite\ExistingSite\IcmsSimpleContentBundleTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract of the contenthub bundle: the shared contract and reading duration.
 *
 * Skipped where icms_bundle_contenthub_logic is not installed. The bundle is
 * the news node type plus one field, the reading duration, that the teaser
 * and the page header show.
 */
#[Group('icms')]
#[Group('icms_bundle_contenthub')]
class IcmsBundleContenthubTest extends IcmsSimpleContentBundleTestBase {

  protected const ICMS_BUNDLE = 'contenthub';

  /**
   * The query reading the duration the way the page fragment does.
   */
  protected const DURATION_QUERY = <<<'GQL'
query duration($uuid: String!) {
  entityByUuid(entityType: NODE, uuid: $uuid) {
    ... on NodeIcmsContenthub { fieldIcmsContenthubDuration }
  }
}
GQL;

  /**
   * {@inheritdoc}
   *
   * The teaser shows the publication date and the reading duration.
   */
  protected function getTeaserFields(): array {
    return parent::getTeaserFields() + [
      'createdRawField' => NULL,
      'fieldIcmsContenthubDuration' => 'field_icms_contenthub_duration',
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function getNodeFragmentFields(): array {
    return parent::getNodeFragmentFields() + [
      'fieldIcmsContenthubDuration' => 'field_icms_contenthub_duration',
    ];
  }

  /**
   * The duration is exposed on the node type and round-trips its value.
   */
  public function testDurationIsExposedAndRoundTrips(): void {
    $node = $this->createIcmsNode(['type' => $this->getNodeType(), 'field_icms_contenthub_duration' => '7 minutes']);

    $data = $this->graphqlQuery(static::DURATION_QUERY, ['uuid' => $node->uuid()]);
    $this->assertSame('7 minutes', $data['entityByUuid']['fieldIcmsContenthubDuration'] ?? NULL, 'The duration is returned as entered.');
  }

  /**
   * A node without a duration exposes null, not an error.
   *
   * The frontend falls back to a default text then.
   */
  public function testMissingDurationIsNull(): void {
    $node = $this->createIcmsNode(['type' => $this->getNodeType()]);

    $data = $this->graphqlQuery(static::DURATION_QUERY, ['uuid' => $node->uuid()]);
    $this->assertArrayHasKey('fieldIcmsContenthubDuration', $data['entityByUuid']);
    $this->assertNull($data['entityByUuid']['fieldIcmsContenthubDuration'], 'A node without a duration exposes null.');
  }

  /**
   * Each translation is served with its own duration.
   *
   * The field is translatable ("5 minutes" reads "5 Minuten" in German).
   */
  public function testDurationIsServedPerLanguage(): void {
    $node = $this->createIcmsNodeWithTranslations(['type' => $this->getNodeType(), 'field_icms_contenthub_duration' => '5 minutes']);
    $langcodes = $this->getIcmsNodeLangcodes($node);
    if (count($langcodes) < 2) {
      if (count($this->getSiteLangcodes()) < 2) {
        $this->markTestSkipped('The site has a single language.');
      }
      $this->skipDeviation('The content hub is not translatable on this site.');
    }
    $this->requireLanguagePathPrefixes();
    if (!$node->getFieldDefinition('field_icms_contenthub_duration')->isTranslatable()) {
      $this->skipDeviation('This site made the duration field untranslatable, so every translation shows the same duration and there is nothing per language to check.');
    }
    foreach ($langcodes as $langcode) {
      $node->getTranslation($langcode)->set('field_icms_contenthub_duration', "Duration $langcode");
    }
    $node->save();

    foreach ($langcodes as $langcode) {
      $data = $this->graphqlQuery(static::DURATION_QUERY, ['uuid' => $node->uuid()], $langcode);
      $this->assertSame("Duration $langcode", $data['entityByUuid']['fieldIcmsContenthubDuration'] ?? NULL, "The '$langcode' translation is served with its own duration.");
    }
  }

}
