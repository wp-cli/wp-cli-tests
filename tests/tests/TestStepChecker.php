<?php

namespace WP_CLI\Tests\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use WP_CLI\Tests\StepChecker;
use WP_CLI\Tests\TestCase;

class TestStepChecker extends TestCase {

	private const LISTING = <<<'LISTING'
default | Given an empty directory
default | Given /^an? ("[^"]+"|[^\s]+) (file|cache file):$/
default | Given a WP install(ation) in :subdir
default | When /^I (run|try) `([^`]+)`$/
default | Then /^the return code should( not)? be (\d+)$/
default | Then /^(STDOUT|STDERR) should( strictly)? (be|contain|not contain):$/
default | Then /^(STDOUT|STDERR) should be empty$/
default | Then the HTTP status code should be :code
default | Then /^STDOUT should be JSON containing:$/
LISTING;

	/**
	 * @return array<int, array{label: string, regex: string}>
	 */
	private function definitions(): array {
		return StepChecker::parse_definitions( self::LISTING );
	}

	public function test_parses_every_definition(): void {
		$this->assertCount( 9, $this->definitions() );
		$this->assertSame( 'Given an empty directory', $this->definitions()[0]['label'] );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function data_defined_steps(): array {
		return [
			'plain turnip'            => [ 'Given an empty directory' ],
			'regex with alternatives' => [ 'And a wp-cli.yml file:' ],
			'turnip optional part'    => [ 'Given a WP installation in subdir' ],
			'turnip without it'       => [ "Given a WP install in 'foo bar'" ],
			'regex with backticks'    => [ 'When I try `wp cli version --debug`' ],
			'optional regex group'    => [ 'Then the return code should not be 1' ],
			'turnip placeholder'      => [ 'Then the HTTP status code should be 200' ],
			'but keyword'             => [ 'But STDERR should be empty' ],
			'star keyword'            => [ '* STDOUT should strictly contain:' ],
		];
	}

	/**
	 * @dataProvider data_defined_steps
	 */
	#[DataProvider( 'data_defined_steps' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_defined_steps_are_not_reported( string $step ): void {
		$this->assertSame( [], StepChecker::find_undefined_steps( "Feature: X\n  Scenario: Y\n    {$step}\n", $this->definitions() ) );
	}

	public function test_reports_undefined_steps_with_their_line(): void {
		$feature = implode(
			"\n",
			[
				'Feature: X',
				'  Scenario Outline: Y',
				'    Given an empty directory',
				'    Then STDOUT should equal:',
				'      """',
				'      Then this line is not a step',
				'      """',
				'    And the exit code should be 0',
				'    And the return code should be <code>',
				'    | not | a step |',
			]
		);

		$this->assertSame(
			[
				4 => 'Then STDOUT should equal:',
				8 => 'And the exit code should be 0',
			],
			StepChecker::find_undefined_steps( $feature, $this->definitions() )
		);
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function data_suggestions(): array {
		return [
			'wrong verb'    => [ 'Then STDOUT should equal:', 'Then /^(STDOUT|STDERR) should( strictly)? (be|contain|not contain):$/' ],
			'wrong noun'    => [ 'And the exit code should be 0', 'Then /^the return code should( not)? be (\d+)$/' ],
			'wrong article' => [ 'Given the empty directory', 'Given an empty directory' ],
			'missing colon' => [ 'Then STDOUT should be JSON containing', 'Then /^STDOUT should be JSON containing:$/' ],
		];
	}

	/**
	 * @dataProvider data_suggestions
	 */
	#[DataProvider( 'data_suggestions' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_suggests_the_closest_definition_first( string $step, string $expected ): void {
		$this->assertSame( $expected, StepChecker::suggest( $step, $this->definitions() )[0] );
	}
}
