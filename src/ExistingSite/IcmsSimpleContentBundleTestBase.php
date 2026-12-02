<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\ExistingSite;

/**
 * The contract of the content bundles that share the news node type shape.
 *
 * News, press releases, products and projects have the same node type: body,
 * image, topics, the teaser fields, a weight, blökkli paragraphs and the
 * listing paragraph on top of the generic bundle contract. This pins what the
 * frontend's full node fragment (`Node/Icms/<Bundle>/fragment.graphql`) reads
 * from the GraphQL type; a bundle with fields of its own adds them in
 * getNodeFragmentFields().
 */
abstract class IcmsSimpleContentBundleTestBase extends IcmsBundleContractTestBase {

  /**
   * The GraphQL fields of the node type the full node fragment reads.
   *
   * @return array<string, string|null>
   *   Drupal field names keyed by GraphQL field name, see getTeaserFields().
   */
  protected function getNodeFragmentFields(): array {
    return [
      'uuid' => NULL,
      'title' => NULL,
      'createdRawField' => NULL,
      'uid' => NULL,
      'blokkliProps' => NULL,
      'fieldIcmsImage' => 'field_icms_image',
      'fieldIcmsTopics' => 'field_icms_topics',
      'fieldIcmsParagraphs' => 'field_icms_paragraphs',
      'metatag' => 'field_metatags',
    ];
  }

  /**
   * The GraphQL type exposes the fields of the full node fragment.
   */
  public function testGraphqlTypeExposesTheNodeFragmentFields(): void {
    $this->requireContractItem('teaser');
    $this->assertNodeTypeExposesFields($this->getNodeFragmentFields(), 'node fragment');
  }

}
