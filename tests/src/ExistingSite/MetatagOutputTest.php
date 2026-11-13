<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Iqual\IcmsTestSuite\ExistingSite\IcmsExistingSiteBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the SEO data the frontend renders into every page's head.
 *
 * The frontend takes the page title and the canonical link from the
 * `metatags` of the route (the metatag module through graphql_core_schema) and
 * builds the `hreflang` alternates from its `languageSwitchLinks`. A page that
 * loses either renders without a title, a canonical or alternates for its
 * translations — invisible in the browser, visible in search rankings.
 *
 * Both are requested per language through `/{lang}/graphql` like the
 * frontend does, since the metatag tokens (title, URL) follow the negotiated
 * language. The values are not compared to a fixed pattern: a project sets
 * its own title pattern and may point the canonical elsewhere.
 */
#[Group('icms')]
#[Group('icms_metatag')]
class MetatagOutputTest extends IcmsExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!\Drupal::moduleHandler()->moduleExists('metatag')) {
      $this->markTestSkipped('The metatag module is not installed on this site.');
    }
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    foreach (['routing', 'metatag', 'language_switch_links'] as $extension) {
      if (empty($extensions[$extension])) {
        $this->markTestSkipped("The GraphQL server does not enable the '$extension' schema extension.");
      }
    }
  }

  /**
   * Pages have metatag defaults.
   *
   * Without the `node__icms_page` defaults the page falls back to the global
   * ones, losing everything page-specific a project configures (schema.org
   * markup, title patterns).
   */
  public function testPageMetatagDefaultsExist(): void {
    $storage = \Drupal::entityTypeManager()->getStorage('metatag_defaults');
    $this->assertNotNull($storage->load('node__icms_page'), 'The metatag defaults for icms_page pages exist.');
    $this->assertNotNull($storage->load('global'), 'The global metatag defaults exist.');
  }

  /**
   * A page returns title and canonical, and alternates for its translations.
   */
  public function testPageReturnsTitleCanonicalAndHreflangAlternates(): void {
    $node = $this->createIcmsNodeWithTranslations();
    $langcodes = $this->getIcmsNodeLangcodes($node);

    foreach ($langcodes as $langcode) {
      $path = $this->getIcmsNodePath($node, $langcode);
      $route = $this->graphqlQuery(<<<'GQL'
query route($path: String!) {
  route(path: $path) {
    __typename
    ... on EntityUrl {
      metatags {
        id
        tag
        attributes { key value }
      }
      languageSwitchLinks {
        active
        language { id }
        url { path }
      }
    }
  }
}
GQL, ['path' => $path], $langcode)['route'] ?? NULL;
      $this->assertSame('EntityCanonicalUrl', $route['__typename'] ?? NULL, "The path '$path' resolves to the page.");

      $tags = [];
      foreach ($route['metatags'] as $tag) {
        $tags[$tag['id']] = array_column($tag['attributes'], 'value', 'key');
      }
      $this->assertArrayHasKey('title', $tags, "The '$langcode' page has a title meta tag.");
      $this->assertStringContainsString($node->getTranslation($langcode)->getTitle(), $tags['title']['content'] ?? '', "The '$langcode' title meta tag contains the page title in '$langcode'.");
      $this->assertArrayHasKey('canonical_url', $tags, "The '$langcode' page has a canonical link.");
      $this->assertSame('canonical', $tags['canonical_url']['rel'] ?? NULL);
      $this->assertSame($path, parse_url($tags['canonical_url']['href'] ?? '', PHP_URL_PATH), "The '$langcode' canonical link points to the page's own path.");

      // The hreflang alternates: one switch link per translation, the current
      // language active, each pointing at that translation's own path.
      $links = [];
      foreach ($route['languageSwitchLinks'] as $link) {
        $links[$link['language']['id']] = $link;
      }
      foreach ($langcodes as $alternate) {
        $this->assertArrayHasKey($alternate, $links, "The '$langcode' page offers the '$alternate' translation as an alternate.");
        $this->assertSame($this->getIcmsNodePath($node, $alternate), $links[$alternate]['url']['path'], "The '$alternate' alternate of the '$langcode' page points to the '$alternate' translation.");
        $this->assertSame($alternate === $langcode, $links[$alternate]['active'], "Only the '$langcode' link is active on the '$langcode' page.");
      }
    }
  }

}
