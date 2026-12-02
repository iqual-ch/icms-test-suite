<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Iqual\IcmsTestSuite\ExistingSite\IcmsSimpleContentBundleTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract of the news bundle: the shared contract and its node fragment.
 *
 * Skipped where icms_bundle_news_logic is not installed.
 */
#[Group('icms')]
#[Group('icms_bundle_news')]
class IcmsBundleNewsTest extends IcmsSimpleContentBundleTestBase {

  protected const ICMS_BUNDLE = 'news';

  /**
   * {@inheritdoc}
   *
   * The teaser shows the publication date, read from the creation date.
   */
  protected function getTeaserFields(): array {
    return parent::getTeaserFields() + ['createdRawField' => NULL];
  }

}
