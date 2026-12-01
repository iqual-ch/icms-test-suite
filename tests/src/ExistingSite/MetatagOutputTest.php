<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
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
 * language.
 *
 * What is asserted depends on the site's own metatag defaults, because a
 * project sets its own title pattern and may point the canonical elsewhere:
 * a title and a canonical link must always be there. Their values are only
 * compared where the defaults still use the tokens ICMS ships — a title
 * pattern with `[node:title]` must carry the title of the requested
 * translation, a `[node:url]` canonical must point at the path of the
 * requested translation (the token language is what breaks silently). The host
 * of the canonical link is never asserted: Drupal renders it for the host of
 * the request, and which host the frontend publishes is not part of this
 * contract.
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
   * The metatag defaults give every page a title and a canonical link.
   *
   * The defaults are merged the way metatag does it (global, then content,
   * then the content type), so a project may keep them on any of the levels.
   */
  public function testPageMetatagDefaultsProvideTitleAndCanonical(): void {
    $defaults = $this->getPageMetatagDefaults(Node::create(['type' => 'icms_page']));
    $this->assertNotEmpty($defaults, 'The global metatag defaults exist and are enabled.');
    $this->assertNotEmpty($defaults['title'] ?? NULL, 'The metatag defaults of pages (icms_page) set a title.');
    $this->assertNotEmpty($defaults['canonical_url'] ?? NULL, 'The metatag defaults of pages (icms_page) set a canonical URL.');
  }

  /**
   * A page returns title and canonical, and alternates for its translations.
   */
  public function testPageReturnsTitleCanonicalAndHreflangAlternates(): void {
    if (!$this->hasLanguagePathPrefixes()) {
      $this->markTestSkipped('The site does not negotiate languages by URL path prefix (language.negotiation:url.source), so there is no /{prefix}/graphql endpoint per language to request.');
    }
    $node = $this->createIcmsNodeWithTranslations();
    $langcodes = $this->getIcmsNodeLangcodes($node);

    foreach ($langcodes as $langcode) {
      $translation = $node->getTranslation($langcode);
      $defaults = $this->getPageMetatagDefaults($translation);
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
      $this->assertNotEmpty($tags['title']['content'] ?? NULL, "The '$langcode' title meta tag has a value.");
      if (is_string($defaults['title'] ?? NULL) && str_contains($defaults['title'], '[node:title]')) {
        $this->assertStringContainsString($translation->getTitle(), $tags['title']['content'], "The '$langcode' title meta tag contains the page title in '$langcode'.");
      }

      $this->assertArrayHasKey('canonical_url', $tags, "The '$langcode' page has a canonical link.");
      $this->assertSame('canonical', $tags['canonical_url']['rel'] ?? NULL, "The '$langcode' canonical link is a rel=canonical link.");
      $href = (string) ($tags['canonical_url']['href'] ?? '');
      $this->assertMatchesRegularExpression('#^(https?://[^/\s]+(/\S*)?|/\S*)$#', $href, "The '$langcode' canonical link is an absolute URL or a path.");
      if (($defaults['canonical_url'] ?? NULL) === '[node:url]') {
        $this->assertSame($path, $this->getIcmsUrlPath($href), "The '$langcode' canonical link points to the page's own path in '$langcode'.");
      }

      // The hreflang alternates: one switch link per translation, the current
      // language active, each pointing at that translation's own path.
      $links = [];
      foreach ($route['languageSwitchLinks'] as $link) {
        $links[$link['language']['id']] = $link;
      }
      foreach ($langcodes as $alternate) {
        $this->assertArrayHasKey($alternate, $links, "The '$langcode' page offers the '$alternate' translation as an alternate.");
        $this->assertSame($this->getIcmsNodePath($node, $alternate), $this->getIcmsUrlPath($links[$alternate]['url']['path']), "The '$alternate' alternate of the '$langcode' page points to the '$alternate' translation.");
        $this->assertSame($alternate === $langcode, $links[$alternate]['active'], "Only the '$langcode' link is active on the '$langcode' page.");
      }
    }
  }

  /**
   * Returns the raw metatag values (tokens) that apply to a page.
   *
   * @return array<string, mixed>
   *   The tag values by tag id, from the page's own metatag field (if the
   *   project has one) and the merged defaults. Empty without global defaults.
   */
  protected function getPageMetatagDefaults(NodeInterface $node): array {
    return \Drupal::service('metatag.manager')->tagsFromEntityWithDefaults($node);
  }

}
