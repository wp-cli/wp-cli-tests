<?php

declare(strict_types=1);

namespace WP_CLI\Tests\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function sprintf;
use function strtolower;

/**
 * Reports test classes that extend PHPUnit's TestCase directly.
 *
 * WP_CLI\Tests\TestCase adds the PHPUnit Polyfills, so the same test runs on
 * every PHPUnit version that the supported PHP versions need.
 *
 * @implements Rule<Class_>
 */
final class TestCaseParentRule implements Rule {

	public function getNodeType(): string {
		return Class_::class;
	}

	public function processNode( Node $node, Scope $scope ): array {
		if ( null === $node->extends ) {
			return [];
		}

		$parent = $scope->resolveName( $node->extends );

		if ( 'phpunit\\framework\\testcase' !== strtolower( $parent ) ) {
			return [];
		}

		return [
			RuleErrorBuilder::message(
				sprintf(
					'Test class %s extends %s directly. Extend WP_CLI\\Tests\\TestCase instead, so the test runs on every supported PHPUnit version.',
					null !== $node->name ? $node->name->toString() : 'class@anonymous',
					$parent
				)
			)
				->identifier( 'wpcli.testCaseParent' )
				->build(),
		];
	}
}
