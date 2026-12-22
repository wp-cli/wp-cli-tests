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
default | Given I have (some) apples
default | Given ~^a widget named (\w+)$~i
default | Then {^the cache should( not)? be warm$}
default | Given a file named ":name"
LISTING;

	/**
	 * @return array<int, array{label: string, regex: string}>
	 */
	private function definitions(): array {
		return StepChecker::parse_definitions( self::LISTING );
	}

	public function test_parses_every_definition(): void {
		$this->assertCount( 13, $this->definitions() );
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
			'turnip other case'       => [ 'Given An Empty Directory' ],
			'optional word left out'  => [ 'Given I have apples' ],
			'optional word written'   => [ 'Given I have some apples' ],
			'tilde regex'             => [ 'Given A widget named foo' ],
			'brace regex'             => [ 'Then the cache should not be warm' ],
			'quoted placeholder word' => [ 'Given a file named "foo"' ],
			'quoted placeholder text' => [ 'Given a file named "foo bar"' ],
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
				'  Scenario: Y',
				'    Given an empty directory',
				'    Then STDOUT should equal:',
				'      """',
				'      Then this line is not a step',
				'      """',
				'    And the exit code should be 0',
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

	public function test_outline_steps_are_checked_per_example(): void {
		$feature = implode(
			"\n",
			[
				'Feature: X',
				'  Scenario Outline: Y',
				'    Then the return code should be <code>',
				'    And the <noun> code should be 0',
				'',
				'    Examples:',
				'      | code | noun   |',
				'      | 0    | return |',
				'      | 1    | exit   |',
			]
		);

		$this->assertSame( [ 4 => 'And the exit code should be 0' ], StepChecker::find_undefined_steps( $feature, $this->definitions() ) );
	}

	public function test_tags_and_names_select_scenarios_like_behat(): void {
		$feature = implode(
			"\n",
			[
				'Feature: X',
				'',
				'  @wip',
				'  Scenario: Unfinished',
				'    Given a step that does not exist yet',
				'',
				'  Scenario: Finished',
				'    Given another missing step',
			]
		);

		$this->assertSame( [ 5, 8 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions() ) ) );
		$this->assertSame( [ 8 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions(), null, [ '~@wip&&~@broken' ] ) ) );
		$this->assertSame( [], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions(), null, [ '~@wip', '@wip' ] ) ) );
		$this->assertSame( [ 5 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions(), null, [], [ 'Unfinished' ] ) ) );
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

	public function test_doc_strings_may_carry_a_content_type(): void {
		$feature = implode(
			"\n",
			[
				'Feature: X',
				'  Scenario: Y',
				'    Given a wp-cli.yml file:',
				'      ```yaml',
				'      Then this line is not a step',
				'      ```',
				'    And the exit code should be 0',
			]
		);

		$this->assertSame( [ 7 => 'And the exit code should be 0' ], StepChecker::find_undefined_steps( $feature, $this->definitions() ) );
	}

	public function test_selected_lines_check_only_their_scenarios_and_the_background(): void {
		$feature = implode(
			"\n",
			[
				'Feature: X',            // 1
				'  Background:',         // 2
				'    Given no such step', // 3
				'',                      // 4
				'  Scenario: Selected',  // 5
				'    Given another missing step', // 6
				'',                      // 7
				'  @tag',                // 8
				'  Scenario: Not selected', // 9
				'    Given a third missing step', // 10
			]
		);

		$this->assertSame( [ 3, 6, 10 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions() ) ) );
		$this->assertSame( [ 3, 6 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions(), [ [ 5, 5 ] ] ) ) );
		$this->assertSame( [ 3, 10 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions(), [ [ 9, PHP_INT_MAX ] ] ) ) );
		$this->assertSame( [ 3, 6, 10 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions(), [ [ 5, 5 ], [ 9, 9 ] ] ) ) );
		$this->assertSame( [], StepChecker::find_undefined_steps( $feature, $this->definitions(), [ [ 6, 6 ] ] ) );

		$outline = implode(
			"\n",
			[
				'Feature: X',                         // 1
				'  Scenario Outline: Codes',          // 2
				'    Then the return code should be <code>', // 3
				'',                                   // 4
				'    Examples:',                      // 5
				'      | code |',                     // 6
				'      | many |',                     // 7
				'      | 0    |',                     // 8
			]
		);

		// Two paths that select different examples of one outline both count.
		$this->assertSame( [ 3 ], array_keys( StepChecker::find_undefined_steps( $outline, $this->definitions(), [ [ 7, 7 ], [ 8, 8 ] ] ) ) );
		$this->assertSame( [], StepChecker::find_undefined_steps( $outline, $this->definitions(), [ [ 8, 8 ] ] ) );
	}

	public function test_a_rule_background_applies_only_to_the_scenarios_of_its_rule(): void {
		if ( ! class_exists( 'Behat\\Gherkin\\GherkinCompatibilityMode' ) ) {
			$this->markTestSkipped( 'This version of behat/gherkin cannot parse rules.' );
		}

		$feature = implode(
			"\n",
			[
				'Feature: X',
				'',
				'  Rule: First',
				'    Background:',
				'      Given a step that does not exist yet',
				'',
				'    Scenario: In the first rule',
				'      Given I have apples',
				'',
				'  Rule: Second',
				'    Scenario: In the second rule',
				'      Given another missing step',
			]
		);

		$expected = [
			5  => 'Given a step that does not exist yet',
			12 => 'Given another missing step',
		];
		$this->assertSame( $expected, StepChecker::find_undefined_steps( $feature, $this->definitions() ) );
		$this->assertSame( [ 12 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions(), [ [ 11, 11 ] ] ) ) );
		$this->assertSame( [ 12 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions(), null, [], [ 'second' ] ) ) );
		$this->assertSame( [ 5 ], array_keys( StepChecker::find_undefined_steps( $feature, $this->definitions(), [ [ 7, 7 ] ] ) ) );

		$outline = implode(
			"\n",
			[
				'Feature: X',
				'',
				'  Rule: With examples',
				'    Background:',
				'      Given I have <amount> apples',
				'',
				'    Scenario Outline: Counting',
				'      Given I have apples',
				'',
				'      Examples:',
				'        | amount |',
				'        | some   |',
				'        | many   |',
			]
		);

		// Behat 3 parses in the legacy mode by default, which reads the rule as part of the description,
		// so that its background becomes the background of the feature, which an outline does not fill in.
		$behat_3  = version_compare( (string) \Composer\InstalledVersions::getVersion( 'behat/behat' ), '4', '<' );
		$expected = $behat_3 ? 'Given I have <amount> apples' : 'Given I have many apples';
		$this->assertSame( [ 5 => $expected ], StepChecker::find_undefined_steps( $outline, $this->definitions() ) );

		// A project on Behat 3 may parse like recent cucumber/gherkin versions, which fills in the examples.
		$defined = str_replace( '| many   |', '| some   |', $outline );
		$this->assertSame( [], StepChecker::find_undefined_steps( $defined, $this->definitions() ) );
	}

	public function test_option_values_are_not_paths_and_the_configuration_is_kept(): void {
		$this->assertSame(
			[
				'paths'  => [ 'features/a.feature:10' ],
				'config' => [ '--profile', 'ci', '-cbehat.yml' ],
				'tags'   => [ '~@broken', '@smoke' ],
				'names'  => [ 'install' ],
				'skip'   => false,
			],
			StepChecker::split_args( [ '--tags=~@broken', '--tags', '@smoke', '--name=install', '--profile', 'ci', '-cbehat.yml', '--format=progress', 'features/a.feature:10' ] )
		);
	}

	/**
	 * @return array<string, array{string[]}>
	 */
	public static function data_unfollowed_selections(): array {
		return [
			'tag expression'            => [ [ '--tag-expression', 'not @wip' ] ],
			'role'                      => [ [ '--role=admin', 'features/a.feature' ] ],
			'profile without paths'     => [ [ '-p', 'ci' ] ],
			'suite without paths'       => [ [ '--suite=core' ] ],
			'config file without paths' => [ [ '--config=custom.yml' ] ],
		];
	}

	/**
	 * @dataProvider data_unfollowed_selections
	 *
	 * @param string[] $args
	 */
	#[DataProvider( 'data_unfollowed_selections' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_selections_it_cannot_follow_skip_the_check( array $args ): void {
		$this->assertTrue( StepChecker::split_args( $args )['skip'] );
	}

	public function test_filters_in_the_configuration_skip_the_check(): void {
		$dir = sys_get_temp_dir() . '/wp-cli-step-checker-config-' . uniqid();
		mkdir( $dir );
		file_put_contents( $dir . '/behat.yml', "default:\n  suites:\n    default:\n      paths:\n        - features\n" );
		file_put_contents( $dir . '/filtered.yml', "default:\n  suites:\n    default:\n      filters:\n        tags: '~@broken'\n" );

		try {
			$this->assertFalse( StepChecker::config_may_filter( [], $dir, '' ) );
			$this->assertFalse( StepChecker::config_may_filter( [ '-p', 'default' ], $dir, '{"suites":{"default":{"paths":["features"]}}}' ) );
			$this->assertTrue( StepChecker::config_may_filter( [], $dir, '{"suites":{"default":{"filters":{"tags":"~@broken"}}}}' ) );
			$this->assertTrue( StepChecker::config_may_filter( [ '-c', 'filtered.yml' ], $dir, '' ) );
			$this->assertTrue( StepChecker::config_may_filter( [ '--config=' . $dir . '/filtered.yml' ], '/nonexistent', '' ) );

			file_put_contents( $dir . '/behat.yml', "imports:\n  - filtered.yml\n" );
			$this->assertTrue( StepChecker::config_may_filter( [], $dir, '' ) );
		} finally {
			$files = glob( $dir . '/*' );
			array_map( 'unlink', false !== $files ? $files : [] );
			rmdir( $dir );
		}
	}

	public function test_feature_files_keep_the_selected_lines(): void {
		$dir = sys_get_temp_dir() . '/wp-cli-step-checker-' . uniqid();
		mkdir( $dir . '/sub', 0777, true );
		touch( $dir . '/a.feature' );
		touch( $dir . '/sub/b.feature' );
		touch( $dir . '/sub/notes.txt' );

		try {
			$this->assertSame(
				[
					$dir . '/a.feature' => [ [ 10, 10 ], [ 20, 30 ] ],
					$dir . '/sub' . DIRECTORY_SEPARATOR . 'b.feature' => null,
				],
				StepChecker::feature_files( [ $dir . '/a.feature:10', $dir . '/a.feature:20-30', $dir . '/sub', $dir . '/missing.feature' ] )
			);
			$this->assertSame( [ $dir . '/a.feature' => null ], StepChecker::feature_files( [ $dir . '/a.feature:5-*', $dir . '/a.feature' ] ) );
			$this->assertSame( [ [ 5, PHP_INT_MAX ] ], StepChecker::feature_files( [ $dir . '/a.feature:5-*' ] )[ $dir . '/a.feature' ] );

			$features_folder = getenv( 'BEHAT_FEATURES_FOLDER' );
			putenv( 'BEHAT_FEATURES_FOLDER=' . $dir . '/sub' );
			$this->assertSame( [ $dir . '/sub' . DIRECTORY_SEPARATOR . 'b.feature' => null ], StepChecker::feature_files( [] ) );
		} finally {
			if ( isset( $features_folder ) ) {
				putenv( false === $features_folder ? 'BEHAT_FEATURES_FOLDER' : 'BEHAT_FEATURES_FOLDER=' . $features_folder );
			}
			unlink( $dir . '/a.feature' );
			unlink( $dir . '/sub/b.feature' );
			unlink( $dir . '/sub/notes.txt' );
			rmdir( $dir . '/sub' );
			rmdir( $dir );
		}
	}
}
