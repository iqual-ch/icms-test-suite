<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Iqual\IcmsTestSuite\ExistingSite\IcmsSimpleContentBundleTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract of the product bundle: the shared content-bundle contract and the fields of its fragments.
 *
 * Skipped where icms_bundle_product_logic is not installed.
 */
#[Group('icms')]
#[Group('icms_bundle_product')]
class IcmsBundleProductTest extends IcmsSimpleContentBundleTestBase {

  protected const ICMS_BUNDLE = 'product';

}
