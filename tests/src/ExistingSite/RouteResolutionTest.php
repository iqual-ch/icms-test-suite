<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Drupal\redirect\Entity\Redirect;
use Iqual\IcmsTestSuite\ExistingSite\IcmsExistingSiteBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the frontend's `route(path:)` query resolves pages and redirects.
 *
 * Every page view of the Nuxt frontend starts with `route(path:)`: the path
 * from the browser URL (language prefix and alias included) is resolved to an
 * entity — or to a redirect the frontend answers with. This pins the chain
 * behind it: the path alias pathauto generates, the language prefix
 * negotiation, the redirect module and the routing schema extension. Each
 * language is requested through its own `/{lang}/graphql` endpoint, exactly
 * like Nuxt does, because the alias lookup depends on the negotiated language.
 *
 * Content comes from the site's own configuration: the languages, the
 * default-language content creation defaults (`$settings['icms_test_suite']
 * ['content']`, e.g. the Domain Access field on multidomain projects).
 */
#[Group('icms')]
#[Group('icms_routing')]
class RouteResolutionTest extends IcmsExistingSiteBase {

  /**
   * The query as vuepal sends it, reduced to the entity and redirect parts.
   */
  protected const ROUTE_QUERY = <<<'GQL'
query route($path: String!) {
  route(path: $path) {
    __typename
    path
    ... on EntityUrl {
      routeName
      entity {
        uuid
        entityBundle
        entityTypeId
        ... on Node { langcode }
      }
    }
    ... on RedirectUrl {
      redirect { statusCode }
    }
  }
}
GQL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $extensions = $this->getGraphqlServer()->get('schema_configuration')['core_composable']['extensions'] ?? [];
    if (empty($extensions['routing'])) {
      $this->markTestSkipped("The GraphQL server does not enable the 'routing' schema extension.");
    }
  }

  /**
   * A page resolves to its entity in every language it is translated into.
   */
  public function testPageResolvesInEveryLanguage(): void {
    $this->requireLanguagePathPrefixes();
    $node = $this->createIcmsNodeWithTranslations();

    foreach ($this->getIcmsNodeLangcodes($node) as $langcode) {
      $path = $this->getIcmsNodePath($node, $langcode);
      $route = $this->graphqlQuery(static::ROUTE_QUERY, ['path' => $path], $langcode)['route'] ?? NULL;

      $this->assertNotNull($route, "The path '$path' resolves.");
      $this->assertSame('EntityCanonicalUrl', $route['__typename'], "The path '$path' resolves to the page itself, not to a redirect.");
      $this->assertSame('entity.node.canonical', $route['routeName'], $path);
      $this->assertSame($node->uuid(), $route['entity']['uuid'] ?? NULL, "The path '$path' resolves to the page.");
      $this->assertSame('node', $route['entity']['entityTypeId'] ?? NULL, $path);
      $this->assertSame($node->bundle(), $route['entity']['entityBundle'] ?? NULL, $path);
      $this->assertSame($langcode, $route['entity']['langcode'] ?? NULL, "The path '$path' resolves to the '$langcode' translation.");
    }
  }

  /**
   * A page gets a path alias in every language where pathauto has a pattern.
   *
   * The frontend serves pages under their alias; without one the URL is
   * `/node/N` and every link, sitemap entry and redirect is wrong.
   */
  public function testPageGetsAnAlias(): void {
    if (!\Drupal::moduleHandler()->moduleExists('pathauto')) {
      $this->markTestSkipped('Pathauto is not installed on this site.');
    }
    $node = $this->createIcmsNodeWithTranslations();
    $generator = \Drupal::service('pathauto.generator');
    $checked = 0;
    foreach ($this->getIcmsNodeLangcodes($node) as $langcode) {
      $translation = $node->getTranslation($langcode);
      // A project may exempt a type or language from pathauto; there is no
      // alias to assert then.
      if ($generator->createEntityAlias($translation, 'return') === NULL) {
        continue;
      }
      $path = $this->getIcmsNodePath($node, $langcode);
      $this->assertStringNotContainsString('/node/' . $node->id(), $path, "The '$langcode' translation is served under an alias.");
      $checked++;
    }
    if (!$checked) {
      $this->markTestSkipped('No pathauto pattern applies to pages (icms_page) in any language of this site, so pages get no generated alias.');
    }
  }

  /**
   * A redirect resolves as a redirect with its configured status code.
   *
   * The frontend answers a `RedirectUrl` with the status code and target
   * path from the query. Redirects are stored without language prefix; the
   * request carries it.
   */
  public function testRedirectResolvesWithStatusCode(): void {
    $this->requireRedirectModule();
    $this->requireLanguagePathPrefixes();
    $node = $this->createIcmsNodeWithTranslations();
    $source = 'icms-test-redirect-' . strtolower($this->randomMachineName(8));

    foreach ($this->getIcmsNodeLangcodes($node) as $langcode) {
      $redirect = Redirect::create();
      $redirect->setSource($source . '-' . $langcode);
      $redirect->setRedirect('/node/' . $node->id());
      $redirect->setLanguage($langcode);
      $redirect->setStatusCode(302);
      $redirect->save();
      $this->markEntityForCleanup($redirect);

      $prefix = $this->getLanguagePathPrefix($langcode);
      $requested = ($prefix !== '' ? "/$prefix" : '') . '/' . $source . '-' . $langcode;
      $route = $this->graphqlQuery(static::ROUTE_QUERY, ['path' => $requested], $langcode)['route'] ?? NULL;

      $this->assertNotNull($route, "The redirect source '$requested' resolves.");
      $this->assertSame('RedirectUrl', $route['__typename'], "The redirect source '$requested' resolves to a redirect.");
      $this->assertSame(302, $route['redirect']['statusCode'] ?? NULL, "The redirect '$requested' keeps its configured status code.");
      $this->assertSame($this->getIcmsNodePath($node, $langcode), $this->getIcmsUrlPath($route['path']), "The redirect '$requested' points to the page in '$langcode'.");
    }
  }

  /**
   * A redirect for all languages applies below every language prefix.
   */
  public function testRedirectForAllLanguagesResolvesInEveryLanguage(): void {
    $this->requireRedirectModule();
    $this->requireLanguagePathPrefixes();
    // Only the redirect is looked up per language, so one translation will do.
    $node = $this->createIcmsNode();
    $source = 'icms-test-redirect-' . strtolower($this->randomMachineName(8));

    $redirect = Redirect::create();
    $redirect->setSource($source);
    $redirect->setRedirect('/node/' . $node->id());
    $redirect->setLanguage('und');
    $redirect->setStatusCode(301);
    $redirect->save();
    $this->markEntityForCleanup($redirect);

    foreach ($this->getSiteLangcodes() as $langcode) {
      $prefix = $this->getLanguagePathPrefix($langcode);
      $requested = ($prefix !== '' ? "/$prefix" : '') . '/' . $source;
      $route = $this->graphqlQuery(static::ROUTE_QUERY, ['path' => $requested], $langcode)['route'] ?? NULL;

      $this->assertSame('RedirectUrl', $route['__typename'] ?? NULL, "The language-neutral redirect resolves below '$requested'.");
      $this->assertSame(301, $route['redirect']['statusCode'] ?? NULL, $requested);
    }
  }

  /**
   * Skips the test unless the redirect module is installed.
   */
  protected function requireRedirectModule(): void {
    if (!\Drupal::moduleHandler()->moduleExists('redirect')) {
      $this->markTestSkipped('The redirect module is not installed on this site.');
    }
  }

  /**
   * Skips the test unless every language has its own GraphQL endpoint.
   */
  protected function requireLanguagePathPrefixes(): void {
    if (!$this->hasLanguagePathPrefixes()) {
      $this->markTestSkipped('The site does not negotiate languages by URL path prefix (language.negotiation:url.source), so there is no /{prefix}/graphql endpoint per language to request.');
    }
  }

}
