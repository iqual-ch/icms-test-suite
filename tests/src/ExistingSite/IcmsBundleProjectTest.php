<?php

declare(strict_types=1);

namespace Iqual\IcmsTestSuite\Tests\ExistingSite;

use Iqual\IcmsTestSuite\ExistingSite\IcmsSimpleContentBundleTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contract of the project bundle: the shared content-bundle contract and the fields of its fragments.
 *
 * Skipped where icms_bundle_project_logic is not installed.
 */
#[Group('icms')]
#[Group('icms_bundle_project')]
class IcmsBundleProjectTest extends IcmsSimpleContentBundleTestBase {

  protected const ICMS_BUNDLE = 'project';

}
