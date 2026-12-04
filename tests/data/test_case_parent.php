<?php

/**
 * Test data for TestCaseParentRule.
 */

declare(strict_types=1);

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- Several cases for one rule.

namespace WP_CLI\Tests\Tests\PHPStan;

use PHPUnit\Framework\TestCase;
use WP_CLI\Tests\TestCase as WPCliTestCase;

// Valid: the WP-CLI base test case.
class ExtendsWPCliTestCase extends WPCliTestCase {
}

// Valid: an indirect subclass of PHPUnit's TestCase.
class ExtendsAnotherTestCase extends ExtendsWPCliTestCase {
}

// Invalid: PHPUnit's TestCase through a use statement.
class ExtendsPHPUnitTestCase extends TestCase {
}

// Invalid: PHPUnit's TestCase by its fully qualified name.
class ExtendsPHPUnitTestCaseFullyQualified extends \PHPUnit\Framework\TestCase {
}

// Valid: not a test case at all.
class NoParent {
}
