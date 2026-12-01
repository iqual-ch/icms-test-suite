<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Iqual\IcmsTestSuite\ExistingSite\IcmsExistingSiteBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the cache metadata headers of the decoupled caching contract.
 *
 * The Nuxt frontend derives the Cache-Control (s-maxage) and Cache-Tag
 * headers of its SSR responses from the X-Nuxt-Expires and cache tag
 * headers Drupal emits on GraphQL responses, and Varnish purges cached
 * objects via the tags in Purge-Cache-Tags (ICMS-86/ICMS-87, regression
 * ICMS-689). This test pins the Drupal side of that contract: the headers,
 * the entity tags a response carries — what a later save of the entity
 * invalidates — and the purge setup that turns the invalidation into a
 * Nuxt cache purge.
 */
#[Group('icms')]
class NuxtCacheHeadersTest extends IcmsExistingSiteBase {

  /**
   * GraphQL responses must carry the headers the frontend consumes.
   */
  public function testGraphqlResponseCarriesNuxtCacheHeaders(): void {
    $response = $this->graphqlRequest('{ __typename }');

    $this->assertSame(200, $response->getStatusCode());

    // The frontend reads X-Nuxt-Expires to compute s-maxage: 0 means
    // uncacheable, -1 permanent, anything else an expiry timestamp.
    $this->assertTrue($response->hasHeader('X-Nuxt-Expires'), 'X-Nuxt-Expires header is present');
    $expires = $response->getHeaderLine('X-Nuxt-Expires');
    $this->assertMatchesRegularExpression('/^(-1|\d+)$/', $expires);
    $this->assertNotSame('0', $expires, 'GraphQL response is cacheable');

    // Encoded tags for the frontend-internal data cache. Banned tags
    // (graphql_response, http_response) must have been filtered out.
    $this->assertTrue($response->hasHeader('X-Nuxt-Cache-Tags'), 'X-Nuxt-Cache-Tags header is present');
    $nuxtTags = explode(' ', $response->getHeaderLine('X-Nuxt-Cache-Tags'));
    $this->assertNotContains('graphql_response', $nuxtTags);
    $this->assertNotContains('http_response', $nuxtTags);

    // Raw tags for Varnish xkey purging (normalized to xkey in the VCL).
    $this->assertTrue($response->hasHeader('Purge-Cache-Tags'), 'Purge-Cache-Tags header is present');
    $purgeTags = explode(' ', $response->getHeaderLine('Purge-Cache-Tags'));
    $this->assertContains('graphql_response', $purgeTags);
  }

  /**
   * Any cacheable Drupal response must carry Purge-Cache-Tags for Varnish.
   */
  public function testDrupalPageCarriesPurgeCacheTags(): void {
    $this->visit('/' . $this->getLanguagePathPrefix($this->getDefaultLangcode()) . '/user/login');
    $this->assertSession()->statusCodeEquals(200);
    $headers = $this->getSession()->getResponseHeaders();
    $this->assertArrayHasKey('Purge-Cache-Tags', $headers);
  }

  /**
   * A GraphQL response carries the cache tag of every node it contains.
   *
   * Saving a node invalidates `node:N`; the purge queue turns that into a
   * purge of the frontend's caches (`X-Nuxt-Cache-Tags`, the encoded form)
   * and, where a project runs Varnish, a ban by the raw tag
   * (`Purge-Cache-Tags`). A response without the node's tag stays cached after
   * an edit — the stale-page class of ICMS-689.
   */
  public function testResponseCarriesTheCacheTagOfTheNodesItContains(): void {
    $node = $this->createIcmsNode();
    $tag = 'node:' . $node->id();

    $response = $this->graphqlRequest(
      'query ($uuid: String!) { entityByUuid(entityType: NODE, uuid: $uuid) { ... on Node { nid } } }',
      ['uuid' => $node->uuid()],
    );
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame($node->id(), (string) (json_decode((string) $response->getBody(), TRUE)['data']['entityByUuid']['nid'] ?? NULL), 'The page is part of the response.');

    $purgeTags = explode(' ', $response->getHeaderLine('Purge-Cache-Tags'));
    $this->assertContains($tag, $purgeTags, "Purge-Cache-Tags names the raw tag '$tag'.");

    // The encoding is nuxt_multi_cache's; without the module there is no
    // frontend data cache to purge (and the header test above fails).
    if (\Drupal::hasService('nuxt_multi_cache.cache_tag_helper')) {
      $encoded = \Drupal::service('nuxt_multi_cache.cache_tag_helper')->encodeTag($tag);
      $this->assertContains($encoded, explode(' ', $response->getHeaderLine('X-Nuxt-Cache-Tags')), "X-Nuxt-Cache-Tags names '$tag' (encoded '$encoded') for the frontend's data cache.");
    }
  }

  /**
   * The Nuxt purger is enabled and configured.
   *
   * Purging the frontend's caches is a call from Drupal to the Nuxt app's
   * multi-cache API (`endpoint`, shared `token`); a purger that is missing or
   * has no endpoint silently stops the invalidation. The `ban_tags` keep the
   * tags the headers must not expose (the filtering the header test relies
   * on). Where a project purges differently it skips this test.
   */
  public function testNuxtPurgerIsEnabledAndConfigured(): void {
    $this->requirePurge();
    $purgers = \Drupal::service('purge.purgers')->getPluginsEnabled();
    $this->assertContains('nuxt_multi_cache', $purgers, 'The nuxt_multi_cache purger is enabled (enabled purgers: ' . (implode(', ', $purgers) ?: 'none') . '). A project that purges the frontend differently skips this test in $settings[\'icms_test_suite\'].');

    $config = \Drupal::config('nuxt_multi_cache.settings');
    $this->assertNotEmpty($config->get('endpoint'), 'The purger has an endpoint to call (nuxt_multi_cache.settings:endpoint).');
    $banned = (array) $config->get('ban_tags');
    foreach (['graphql_response', 'http_response'] as $tag) {
      $this->assertContains($tag, $banned, "The tag '$tag' is kept out of the frontend's cache tags.");
    }
  }

  /**
   * Skips the test unless the purge and nuxt_multi_cache modules are installed.
   */
  protected function requirePurge(): void {
    if (!\Drupal::moduleHandler()->moduleExists('purge') || !\Drupal::moduleHandler()->moduleExists('nuxt_multi_cache')) {
      $this->markTestSkipped('The purge and nuxt_multi_cache modules are not both installed on this site, so there is no Nuxt purger to check.');
    }
  }

}
