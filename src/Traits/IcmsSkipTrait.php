<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Traits;

use Drupal\Core\Site\Settings;

/**
 * Lets a project skip suite tests it deliberately deviates from.
 *
 * The suite asserts the ICMS contract as shipped. A project that intentionally
 * customizes part of that contract documents the deviation in its settings
 * (settings.local.php is the file both DDEV and CI load) instead of turning
 * the suite red:
 *
 * @code
 * $settings['icms_test_suite']['skip'] = [
 *   // Whole groups (`#[Group]` attributes of the suite's tests).
 *   'groups' => [
 *     'icms_search' => 'Search is provided by Algolia, not search_api (PROJ-12).',
 *     'icms_bundle_news' => 'The news bundle is heavily customized (PROJ-34).',
 *   ],
 *   // Individual test classes, or single methods as `Class::method`.
 *   'tests' => [
 *     'Iqual\IcmsTestSuite\Tests\ExistingSite\NuxtCacheHeadersTest' => 'No Varnish in front of this site.',
 *     'Iqual\IcmsTestSuite\Tests\ExistingSite\GraphQlSmokeTest::testEntityCanBeQueried' => 'PROJ-56',
 *   ],
 * ];
 * @endcode
 *
 * Every entry needs a reason — it is printed with the skip, so the CI output
 * documents why a part of the contract is not verified on this project.
 *
 * Tests also skip themselves where a project changed or removed what they
 * check (skipDeviation()). On the product as shipped, the ICMS monorepo, such
 * a deviation is a regression; there `$settings['icms_test_suite']['strict']`
 * is TRUE and turns those skips into failures. Projects leave it off.
 */
trait IcmsSkipTrait {

  /**
   * Whether the site is the product as shipped, see skipDeviation().
   */
  protected function isStrictMode(): bool {
    return !empty(Settings::get('icms_test_suite', [])['strict']);
  }

  /**
   * Skips the test where the site deviates from the product; fails in strict mode.
   *
   * For what a project may have customized on purpose: an index field, a
   * pathauto pattern, a workflow, an editor role. Skips that hold on the
   * product as well call markTestSkipped() instead: a bundle or module that is
   * not installed, a single language, the environment, the product's own
   * opt-outs and known defects.
   *
   * @param string $message
   *   What deviates and what to do if that is not intended.
   */
  protected function skipDeviation(string $message): never {
    if ($this->isStrictMode()) {
      $this->fail("$message (Strict mode, \$settings['icms_test_suite']['strict']: this site is the product as shipped, so the deviation is a regression.)");
    }
    $this->markTestSkipped($message);
  }

  /**
   * Skips the current test if the project's settings opt out of it.
   *
   * Call this after the Drupal kernel has booted (i.e. after parent::setUp()).
   */
  protected function skipIfExcludedBySettings(): void {
    $skip = Settings::get('icms_test_suite', [])['skip'] ?? [];
    $reason = $this->getSettingsSkipReason($skip);
    if ($reason !== NULL) {
      $this->markTestSkipped("Skipped by \$settings['icms_test_suite']: $reason");
    }
  }

  /**
   * Returns the configured skip reason for the current test, if any.
   *
   * @param array $skip
   *   The `skip` section of `$settings['icms_test_suite']`.
   *
   * @return string|null
   *   The reason, or NULL if the test is not excluded.
   */
  protected function getSettingsSkipReason(array $skip): ?string {
    $tests = $skip['tests'] ?? [];
    foreach ([static::class . '::' . $this->name(), static::class] as $key) {
      if (isset($tests[$key])) {
        return $this->formatSkipReason($tests[$key]);
      }
    }

    $groups = $skip['groups'] ?? [];
    foreach ($this->groups() as $group) {
      if (isset($groups[$group])) {
        return $this->formatSkipReason($groups[$group]) . " (group '$group')";
      }
    }

    return NULL;
  }

  /**
   * Falls back to a placeholder when an entry carries no reason string.
   */
  private function formatSkipReason(mixed $reason): string {
    return is_string($reason) && $reason !== '' ? $reason : 'no reason given';
  }

}
