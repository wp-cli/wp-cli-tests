<?php

declare(strict_types=1);

namespace WP_CLI\Tests\Tests\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use WP_CLI\Tests\PHPStan\TestCaseParentRule;

/**
 * @extends RuleTestCase<TestCaseParentRule>
 */
class TestTestCaseParentRule extends RuleTestCase {

	protected function getRule(): Rule {
		return new TestCaseParentRule();
	}

	public function testRule(): void {
		$this->analyse(
			[ __DIR__ . '/../../data/test_case_parent.php' ],
			[
				[
					'Test class ExtendsPHPUnitTestCase extends PHPUnit\Framework\TestCase directly. Extend WP_CLI\Tests\TestCase instead, so the test runs on every supported PHPUnit version.',
					25,
				],
				[
					'Test class ExtendsPHPUnitTestCaseFullyQualified extends PHPUnit\Framework\TestCase directly. Extend WP_CLI\Tests\TestCase instead, so the test runs on every supported PHPUnit version.',
					29,
				],
			]
		);
	}
}
