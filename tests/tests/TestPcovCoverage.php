<?php

namespace WP_CLI\Tests\Tests;

use Closure;
use DOMDocument;
use DOMElement;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Driver\Driver;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Report\Clover;
use SebastianBergmann\CodeCoverage\Report\PHP as PHPReport;
use stdClass;
use WP_CLI\Tests\Context\FeatureContext;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

class TestPcovCoverage extends TestCase {

	const VARIABLES = [
		'WP_CLI_TEST_COVERAGE',
		'WP_CLI_TEST_PHP_TUNING',
		'XDEBUG_MODE',
		'XDEBUG_SESSION',
		'XDEBUG_CONFIG',
		'PHP_INI_SCAN_DIR',
		'XDEBUG_HANDLER_SETTINGS',
	];

	/**
	 * @var array<string, string|false>
	 */
	private $original_env = [];

	/**
	 * @var array<string>
	 */
	private $temp_dirs = [];

	protected function set_up(): void {
		parent::set_up();

		foreach ( self::VARIABLES as $name ) {
			$this->original_env[ $name ] = getenv( $name );
			putenv( $name );
		}
	}

	protected function tear_down(): void {
		foreach ( $this->original_env as $name => $value ) {
			putenv( false === $value ? $name : "{$name}={$value}" );
		}

		foreach ( $this->temp_dirs as $dir ) {
			$this->remove_dir( $dir );
		}
		$this->temp_dirs = [];

		parent::tear_down();
	}

	/**
	 * @param bool|null $has_pcov
	 * @return array<string, string|null>
	 */
	private function get_php_tuning_env_variables( ?bool $has_pcov = null ): array {
		$get_variables = Closure::bind(
			static function ( ?bool $pcov ): array {
				return FeatureContext::get_php_tuning_env_variables( $pcov );
			},
			null,
			FeatureContext::class
		);

		return $get_variables( $has_pcov );
	}

	/**
	 * @param array<string>|null $candidates
	 * @return class-string|null
	 */
	private function get_raw_coverage_data_class( ?array $candidates = null ): ?string {
		$resolver = Closure::bind(
			static function ( ?array $classes ): ?string {
				return null === $classes
					? FeatureContext::get_raw_coverage_data_class()
					: FeatureContext::get_raw_coverage_data_class( $classes );
			},
			null,
			FeatureContext::class
		);

		return $resolver( $candidates );
	}

	/**
	 * @param string $project_dir
	 * @return list<string>
	 */
	private function get_project_coverage_files( string $project_dir ): array {
		$collector = Closure::bind(
			static function ( string $dir ): array {
				return FeatureContext::get_project_coverage_files( $dir );
			},
			null,
			FeatureContext::class
		);

		return $collector( $project_dir );
	}

	/**
	 * @param array<string> $raw_files
	 * @return array<string, array<int, int>>
	 */
	private function aggregate_raw_coverage_files( array $raw_files ): array {
		$aggregator = Closure::bind(
			static function ( array $files ): array {
				return FeatureContext::aggregate_raw_coverage_files( $files );
			},
			null,
			FeatureContext::class
		);

		return $aggregator( $raw_files );
	}

	private function merge_coverage_directory( CodeCoverage $coverage, Filter $filter, string $source_dir, string $project_dir ): void {
		$merger = Closure::bind(
			static function ( CodeCoverage $cov, Filter $flt, string $src, string $proj ): void {
				FeatureContext::merge_coverage_directory( $cov, $flt, $src, $proj );
			},
			null,
			FeatureContext::class
		);

		$merger( $coverage, $filter, $source_dir, $project_dir );
	}

	private function make_temp_dir( string $prefix ): string {
		$dir = Utils\get_temp_dir() . uniqid( $prefix, true );
		mkdir( $dir, 0777, true );
		$this->temp_dirs[] = $dir;

		return (string) realpath( $dir );
	}

	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() );
			} else {
				unlink( $item->getPathname() );
			}
		}

		rmdir( $dir );
	}

	public function test_php_tuning_stays_enabled_during_pcov_coverage(): void {
		putenv( 'WP_CLI_TEST_COVERAGE=true' );

		$env = $this->get_php_tuning_env_variables( true );

		$this->assertArrayHasKey( 'XDEBUG_MODE', $env );
		$this->assertSame( 'off', $env['XDEBUG_MODE'] );

		if ( ! Utils\is_windows() ) {
			$this->assertArrayHasKey( 'PHP_INI_SCAN_DIR', $env );
			$scan_dirs  = explode( PATH_SEPARATOR, (string) $env['PHP_INI_SCAN_DIR'] );
			$config_dir = end( $scan_dirs );
			$ini_file   = "{$config_dir}/wp-cli-tests.ini";

			$this->assertFileExists( $ini_file );
			$ini_contents = (string) file_get_contents( $ini_file );
			$this->assertStringContainsString( 'opcache.enable_cli=1', $ini_contents );
			$this->assertStringContainsString( 'opcache.file_cache_only=1', $ini_contents );
			$this->assertStringContainsString( 'opcache.optimization_level=0', $ini_contents );
		}
	}

	public function test_php_tuning_is_skipped_during_xdebug_coverage(): void {
		putenv( 'WP_CLI_TEST_COVERAGE=true' );

		$this->assertSame( [], $this->get_php_tuning_env_variables( false ) );
	}

	public function test_php_tuning_can_be_disabled_during_pcov_coverage(): void {
		putenv( 'WP_CLI_TEST_COVERAGE=1' );
		putenv( 'WP_CLI_TEST_PHP_TUNING=off' );

		$this->assertSame( [], $this->get_php_tuning_env_variables( true ) );
	}

	public function test_php_tuning_preserves_explicit_xdebug_mode_during_pcov_coverage(): void {
		putenv( 'WP_CLI_TEST_COVERAGE=1' );
		putenv( 'XDEBUG_MODE=debug' );

		$env = $this->get_php_tuning_env_variables( true );

		$this->assertArrayNotHasKey( 'XDEBUG_MODE', $env );

		if ( ! Utils\is_windows() ) {
			$this->assertArrayHasKey( 'PHP_INI_SCAN_DIR', $env );
		}
	}

	public function test_pcov_uses_separate_opcache_directory(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'OPcache file cache tuning is not enabled on Windows.' );
		}

		$without_pcov = $this->get_php_tuning_env_variables( false );
		$with_pcov    = $this->get_php_tuning_env_variables( true );

		$this->assertNotSame( $without_pcov['PHP_INI_SCAN_DIR'], $with_pcov['PHP_INI_SCAN_DIR'] );
	}

	public function test_get_raw_coverage_data_class_resolves_and_falls_back(): void {
		$this->assertNull(
			$this->get_raw_coverage_data_class(
				[
					'WP_CLI\Tests\NonExistentRawCodeCoverageData',
					stdClass::class,
				]
			)
		);

		$resolved = $this->get_raw_coverage_data_class();
		if ( class_exists( 'SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData' ) ) {
			$this->assertSame( 'SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData', $resolved );
		} elseif ( class_exists( 'SebastianBergmann\CodeCoverage\RawCodeCoverageData' ) ) {
			$this->assertSame( 'SebastianBergmann\CodeCoverage\RawCodeCoverageData', $resolved );
		} else {
			$this->assertNull( $resolved );
		}
	}

	public function test_get_project_coverage_files_matches_expected_paths(): void {
		$project_dir = $this->create_sample_project();
		mkdir( "{$project_dir}/src/Nested", 0777, true );
		file_put_contents( "{$project_dir}/src/Nested/Deep.php", "<?php\n" );
		file_put_contents( "{$project_dir}/src/README.md", "# docs\n" );

		$files = array_map( 'realpath', $this->get_project_coverage_files( $project_dir ) );
		sort( $files );

		$expected = array_map(
			'realpath',
			[
				"{$project_dir}/php/helper.php",
				"{$project_dir}/sample-command.php",
				"{$project_dir}/src/Covered.php",
				"{$project_dir}/src/Nested/Deep.php",
				"{$project_dir}/src/Uncovered.php",
			]
		);
		sort( $expected );

		$this->assertSame( $expected, $files );
	}

	public function test_aggregate_raw_coverage_files_takes_highest_line_status(): void {
		$dir        = $this->make_temp_dir( 'wp-cli-test-pcov-agg-' );
		$jsonl_file = "{$dir}/raw.jsonl";
		$pcov_file  = "{$dir}/extra.pcov.json";

		$records = [
			[
				'/proj/src/A.php' => [
					10 => -1,
					11 => 1,
					12 => -2,
					13 => -2,
				],
			],
			[
				'/proj/src/A.php' => [
					10 => 1,
					11 => -1,
					12 => -1,
					13 => -2,
				],
				'/proj/src/B.php' => [
					5 => -1,
				],
			],
		];

		file_put_contents(
			$jsonl_file,
			json_encode( $records[0] ) . "\n\n{}\n[]\n" . json_encode( $records[1] ) . "\n"
		);

		file_put_contents(
			$pcov_file,
			(string) json_encode(
				[
					'/proj/src/A.php' => [
						12 => 1,
						14 => -2,
					],
					'/proj/src/B.php' => [
						5 => 1,
					],
				]
			)
		);

		$merged = $this->aggregate_raw_coverage_files( [ $jsonl_file, $pcov_file ] );

		$this->assertSame(
			[
				'/proj/src/A.php' => [
					10 => 1,
					11 => 1,
					12 => 1,
					13 => -2,
					14 => -2,
				],
				'/proj/src/B.php' => [
					5 => 1,
				],
			],
			$merged
		);
	}

	public function test_raw_pcov_merging_matches_php_report_clover_output(): void {
		$raw_data_class = $this->get_raw_coverage_data_class();
		if ( null === $raw_data_class ) {
			$this->markTestSkipped( 'Installed php-code-coverage does not provide RawCodeCoverageData.' );
		}

		$project_dir = $this->create_sample_project();
		$covered     = (string) realpath( "{$project_dir}/src/Covered.php" );
		$uncovered   = (string) realpath( "{$project_dir}/src/Uncovered.php" );
		$helper      = (string) realpath( "{$project_dir}/php/helper.php" );
		$command     = (string) realpath( "{$project_dir}/sample-command.php" );
		$ignored     = (string) realpath( "{$project_dir}/tests/Ignored.php" );

		$process_runs = [
			// Process 1: exercises first branch of Covered::compute() and sample-command.php.
			[
				$covered => [
					8  => 1,
					9  => 1,
					12 => -1,
					16 => -1,
					17 => -1,
					21 => -1,
				],
				$command => [
					4 => 1,
					5 => 1,
				],
				$ignored => [
					4 => 1,
				],
			],
			// Process 2: exercises second branch of Covered::compute(), Covered::secondary(), and php/helper.php.
			[
				$covered => [
					8  => 1,
					9  => -1,
					12 => 1,
					16 => 1,
					17 => 1,
					21 => -1,
				],
				$helper  => [
					4 => 1,
					5 => 1,
					8 => -1,
				],
			],
			// Process 3: no lines executed in project files.
			[],
		];

		// Path A: legacy PHPReport serialization + CodeCoverage::merge().
		$cov_dir       = $this->make_temp_dir( 'wp-cli-test-cov-legacy-' );
		$project_files = $this->get_project_coverage_files( $project_dir );

		foreach ( $process_runs as $index => $raw_lines ) {
			$proc_filter = new Filter();
			$proc_filter->includeFiles( $project_files );
			$proc_coverage = new CodeCoverage( $this->createStub( Driver::class ), $proc_filter );

			if ( ! empty( $raw_lines ) ) {
				/** @var \SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData $raw_data */
				$raw_data = $raw_data_class::fromXdebugWithoutPathCoverage( $raw_lines );
				$proc_coverage->append( $raw_data, "Feature - Scenario - {$index}" );
			}

			( new PHPReport() )->process( $proc_coverage, "{$cov_dir}/run-{$index}.cov" );
		}

		$legacy_filter   = new Filter();
		$legacy_coverage = new CodeCoverage( $this->createStub( Driver::class ), $legacy_filter );
		$this->merge_coverage_directory( $legacy_coverage, $legacy_filter, $cov_dir, $project_dir );
		$legacy_xml = ( new Clover() )->process( $legacy_coverage );

		// Path B: new raw PCOV JSONL append + single-pass aggregation.
		$raw_dir  = $this->make_temp_dir( 'wp-cli-test-cov-raw-' );
		$raw_file = "{$raw_dir}/raw.jsonl";

		foreach ( $process_runs as $raw_lines ) {
			$encoded = json_encode( empty( $raw_lines ) ? new stdClass() : $raw_lines, JSON_UNESCAPED_SLASHES );
			file_put_contents( $raw_file, $encoded . "\n", FILE_APPEND | LOCK_EX );
		}

		$raw_filter   = new Filter();
		$raw_coverage = new CodeCoverage( $this->createStub( Driver::class ), $raw_filter );
		$this->merge_coverage_directory( $raw_coverage, $raw_filter, $raw_dir, $project_dir );
		$raw_xml = ( new Clover() )->process( $raw_coverage );

		// Both directories must have been cleaned of intermediate files.
		$this->assertFileDoesNotExist( $raw_file );
		$this->assertSame( [], glob( "{$cov_dir}/*.cov" ) );

		// Normalized Clover XML (ignoring timestamps and clamping hit counts > 1 to 1) must be identical.
		$this->assertSame(
			$this->normalize_clover_xml( $legacy_xml ),
			$this->normalize_clover_xml( $raw_xml )
		);

		// Sanity check that covered, uncovered, and ignored files behaved as expected.
		$this->assertStringContainsString( $covered, $raw_xml );
		$this->assertStringContainsString( $helper, $raw_xml );
		$this->assertStringContainsString( $command, $raw_xml );
		$this->assertStringContainsString( $uncovered, $raw_xml );
		$this->assertStringNotContainsString( $ignored, $raw_xml );

		// Ensure coverage hits were actually recorded (not all uncovered).
		$raw_line_coverage = $raw_coverage->getData()->lineCoverage();
		$this->assertArrayHasKey( $covered, $raw_line_coverage );
		$this->assertNotEmpty( $raw_line_coverage[ $covered ][8] );
		$this->assertNotEmpty( $raw_line_coverage[ $covered ][12] );
		$this->assertSame( [], $raw_line_coverage[ $covered ][21] );
	}

	public function test_mixed_raw_jsonl_and_cov_files_merge_together(): void {
		$raw_data_class = $this->get_raw_coverage_data_class();
		if ( null === $raw_data_class ) {
			$this->markTestSkipped( 'Installed php-code-coverage does not provide RawCodeCoverageData.' );
		}

		$project_dir   = $this->create_sample_project();
		$covered       = (string) realpath( "{$project_dir}/src/Covered.php" );
		$source_dir    = $this->make_temp_dir( 'wp-cli-test-cov-mixed-' );
		$project_files = $this->get_project_coverage_files( $project_dir );

		// Raw JSONL covers Covered::compute() lines 8-9.
		file_put_contents(
			"{$source_dir}/raw.jsonl",
			json_encode(
				[
					$covered => [
						8  => 1,
						9  => 1,
						12 => -1,
						16 => -1,
						17 => -1,
						21 => -1,
					],
				],
				JSON_UNESCAPED_SLASHES
			) . "\n"
		);

		// A .cov file covers Covered::never_called() line 21.
		$cov_filter = new Filter();
		$cov_filter->includeFiles( $project_files );
		$cov_instance = new CodeCoverage( $this->createStub( Driver::class ), $cov_filter );
		/** @var \SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData $cov_raw */
		$cov_raw = $raw_data_class::fromXdebugWithoutPathCoverage(
			[
				$covered => [
					8  => -1,
					9  => -1,
					12 => -1,
					16 => -1,
					17 => -1,
					21 => 1,
				],
			]
		);
		$cov_instance->append( $cov_raw, 'Legacy - Scenario - 10' );
		( new PHPReport() )->process( $cov_instance, "{$source_dir}/legacy.cov" );

		$merged_filter   = new Filter();
		$merged_coverage = new CodeCoverage( $this->createStub( Driver::class ), $merged_filter );
		$this->merge_coverage_directory( $merged_coverage, $merged_filter, $source_dir, $project_dir );

		$this->assertFileDoesNotExist( "{$source_dir}/raw.jsonl" );
		$this->assertFileDoesNotExist( "{$source_dir}/legacy.cov" );

		$line_coverage = $merged_coverage->getData()->lineCoverage();
		$this->assertArrayHasKey( $covered, $line_coverage );
		$this->assertNotEmpty( $line_coverage[ $covered ][8] );
		$this->assertNotEmpty( $line_coverage[ $covered ][9] );
		$this->assertNotEmpty( $line_coverage[ $covered ][21] );
		$this->assertSame( [], $line_coverage[ $covered ][12] );
	}

	private function create_sample_project(): string {
		$project_dir = $this->make_temp_dir( 'wp-cli-test-pcov-proj-' );
		mkdir( "{$project_dir}/src", 0777, true );
		mkdir( "{$project_dir}/php", 0777, true );
		mkdir( "{$project_dir}/tests", 0777, true );

		file_put_contents(
			"{$project_dir}/src/Covered.php",
			<<<'PHP'
<?php

namespace SampleProject;

class Covered {
	public function compute( bool $flag ): int {
		if ( $flag ) {
			$value = 1;
			return $value;
		}

		return 2;
	}

	public function secondary(): string {
		$text = 'ok';
		return $text;
	}

	public function never_called(): int {
		return 0;
	}
}

PHP
		);

		file_put_contents(
			"{$project_dir}/src/Uncovered.php",
			<<<'PHP'
<?php

namespace SampleProject;

class Uncovered {
	public function unused(): bool {
		return false;
	}
}

PHP
		);

		file_put_contents(
			"{$project_dir}/php/helper.php",
			<<<'PHP'
<?php

function sample_project_helper( bool $run ): string {
	if ( $run ) {
		return 'yes';
	}

	return 'no';
}

PHP
		);

		file_put_contents(
			"{$project_dir}/sample-command.php",
			<<<'PHP'
<?php

if ( true ) {
	$loaded = true;
	unset( $loaded );
}

PHP
		);

		file_put_contents(
			"{$project_dir}/tests/Ignored.php",
			<<<'PHP'
<?php

function sample_project_ignored(): int {
	return 42;
}

PHP
		);

		return $project_dir;
	}

	/**
	 * Normalize Clover XML timestamps and clamp positive line/method hit counts to 1
	 * so binary line-coverage equivalence can be asserted directly.
	 */
	private function normalize_clover_xml( string $xml ): string {
		$doc = new DOMDocument();
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOMDocument property.
		$doc->preserveWhiteSpace = false;
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOMDocument property.
		$doc->formatOutput = true;
		$doc->loadXML( $xml );

		$coverage = $doc->getElementsByTagName( 'coverage' )->item( 0 );
		if ( $coverage instanceof DOMElement ) {
			$coverage->setAttribute( 'generated', '0' );
		}

		$project = $doc->getElementsByTagName( 'project' )->item( 0 );
		if ( $project instanceof DOMElement ) {
			$project->setAttribute( 'timestamp', '0' );
		}

		foreach ( $doc->getElementsByTagName( 'line' ) as $line ) {
			if ( (int) $line->getAttribute( 'count' ) > 0 ) {
				$line->setAttribute( 'count', '1' );
			}
		}

		return (string) $doc->saveXML();
	}
}
