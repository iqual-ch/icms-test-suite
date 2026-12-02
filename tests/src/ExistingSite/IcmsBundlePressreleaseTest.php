<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Iqual\IcmsTestSuite\ExistingSite\IcmsSimpleContentBundleTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract of the pressrelease bundle: shared contract and node fragment.
 *
 * Skipped where icms_bundle_pressrelease_logic is not installed.
 */
#[Group('icms')]
#[Group('icms_bundle_pressrelease')]
class IcmsBundlePressreleaseTest extends IcmsSimpleContentBundleTestBase {

  protected const ICMS_BUNDLE = 'pressrelease';

  /**
   * {@inheritdoc}
   *
   * The teaser shows the publication date, read from the creation date.
   */
  protected function getTeaserFields(): array {
    return parent::getTeaserFields() + ['createdRawField' => NULL];
  }

}
