<?php

namespace WP_CLI\Tests\Tests;

use Behat\Gherkin\Node\TableNode;
use Exception;
use WP_CLI\ProcessRun;
use WP_CLI\Tests\Context\FeatureContext;
use WP_CLI\Tests\TestCase;

class TestThenCsvStep extends TestCase {

	public function test_failure_diff_preserves_last_expected_row(): void {
		$context = new class() extends FeatureContext {
			public function __construct() {}

			public function set_result( ProcessRun $result ): void {
				$this->result = $result;
			}
		};

		$context->variables = [
			'LAST_SLUG' => 'second',
		];
		$context->set_result(
			new ProcessRun(
				[
					'command'     => 'wp term list',
					'stdout'      => "name,slug\nOther,other\n",
					'stderr'      => '',
					'cwd'         => '',
					'env'         => [],
					'return_code' => 0,
					'run_time'    => 0.0,
				]
			)
		);

		$expected = new TableNode(
			[
				[ 'name', 'slug' ],
				[ 'First', 'first' ],
				[ 'Second', '{LAST_SLUG}' ],
			]
		);

		try {
			$context->then_stdout_should_be_csv_containing( $expected );
			$this->fail( 'Expected CSV mismatch to throw an exception.' );
		} catch ( Exception $exception ) {
			$message = $exception->getMessage();
			$this->assertStringContainsString( '-First,first', $message );
			$this->assertStringContainsString( '-Second,second', $message );
			$this->assertSame( 1, substr_count( $message, '-First,first' ) );
		}
	}
}
