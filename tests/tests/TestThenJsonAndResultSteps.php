<?php

namespace WP_CLI\Tests\Tests;

use Behat\Gherkin\Node\PyStringNode;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_CLI\ProcessRun;
use WP_CLI\Tests\Context\FeatureContext;
use WP_CLI\Tests\TestCase;

class TestThenJsonAndResultSteps extends TestCase {

	private function create_context( ?ProcessRun $result = null ): FeatureContext {
		$context = new class() extends FeatureContext {
			public function __construct() {}

			public function set_result( ProcessRun $result ): void {
				$this->result = $result;
			}
		};

		if ( null !== $result ) {
			$context->set_result( $result );
		}

		return $context;
	}

	private function create_result( string $stdout ): ProcessRun {
		return new ProcessRun(
			[
				'command'     => 'wp eval "echo 1;"',
				'stdout'      => $stdout,
				'stderr'      => '',
				'cwd'         => '',
				'env'         => [],
				'return_code' => 0,
				'run_time'    => 0.0,
			]
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function data_non_array_json(): array {
		return [
			'object'       => [ '{"a":1}' ],
			'empty object' => [ '{}' ],
			'string'       => [ '"hello"' ],
			'number'       => [ '123' ],
			'boolean'      => [ 'true' ],
			'null'         => [ 'null' ],
			'invalid json' => [ 'not json' ],
			'empty string' => [ '' ],
		];
	}

	/**
	 * @dataProvider data_non_array_json
	 */
	#[DataProvider( 'data_non_array_json' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_json_array_step_rejects_non_array_stdout( string $json ): void {
		$result  = $this->create_result( $json );
		$context = $this->create_context( $result );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( (string) $result );

		$context->then_stdout_should_be_a_json_array_containing( new PyStringNode( [ '["a"]' ], 1 ) );
	}

	/**
	 * @dataProvider data_non_array_json
	 */
	#[DataProvider( 'data_non_array_json' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_json_array_step_rejects_non_array_expected( string $json ): void {
		$result  = $this->create_result( '["a"]' );
		$context = $this->create_context( $result );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( (string) $result );

		$context->then_stdout_should_be_a_json_array_containing( new PyStringNode( [ $json ], 1 ) );
	}

	public function test_json_array_step_accepts_empty_expected_array(): void {
		$this->expectNotToPerformAssertions();

		$this->create_context( $this->create_result( '[]' ) )
			->then_stdout_should_be_a_json_array_containing( new PyStringNode( [ '[]' ], 1 ) );

		$this->create_context( $this->create_result( '["a"]' ) )
			->then_stdout_should_be_a_json_array_containing( new PyStringNode( [ '[]' ], 1 ) );
	}

	public function test_json_array_step_rejects_missing_item_from_empty_array(): void {
		$context = $this->create_context( $this->create_result( '[]' ) );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( '-    "a"' );

		$context->then_stdout_should_be_a_json_array_containing( new PyStringNode( [ '["a"]' ], 1 ) );
	}

	public function test_json_array_step_requires_previous_command(): void {
		$context = $this->create_context();

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'No previous command.' );

		$context->then_stdout_should_be_a_json_array_containing( new PyStringNode( [ '["a"]' ], 1 ) );
	}

	public function test_stdout_not_empty_step_requires_previous_command(): void {
		$context = $this->create_context();

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'No previous command.' );

		$context->then_stdout_stderr_should_not_be_empty( 'STDOUT' );
	}

	public function test_return_code_step_requires_previous_command(): void {
		$context = $this->create_context();

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'No previous command.' );

		$context->then_the_return_code_should_be( false, '0' );
	}
}
