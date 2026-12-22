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
		'WP_CLI_BIN_DIR',
		'WP_CLI_TEST_COVERAGE',
		'WP_CLI_TEST_COVERAGE_DIR',
		'WP_CLI_TEST_COVERAGE_ID',
		'WP_CLI_TEST_COVERAGE_FILTER_FILE',
		'WP_CLI_TEST_COVERAGE_RAW',
		'WP_CLI_TEST_PHP_TUNING',
		'XDEBUG_MODE',
		'XDEBUG_SESSION',
		'XDEBUG_CONFIG',
		'PHP_INI_SCAN_DIR',
		'XDEBUG_HANDLER_SETTINGS',
		'BEHAT_FEATURE_TITLE',
		'BEHAT_SCENARIO_TITLE',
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
	 * @param bool|null $driver_supports_pcov
	 * @return array<string, string|null>
	 */
	private function get_php_tuning_env_variables( ?bool $has_pcov = null, ?bool $driver_supports_pcov = null ): array {
		$get_variables = Closure::bind(
			static function ( ?bool $pcov, ?bool $driver_pcov ): array {
				return FeatureContext::get_php_tuning_env_variables( $pcov, $driver_pcov );
			},
			null,
			FeatureContext::class
		);

		return $get_variables( $has_pcov, $driver_supports_pcov );
	}

	/**
	 * @param Filter                $filter
	 * @param array<string, string> $driver_classes
	 * @return object
	 */
	private function create_coverage_driver( Filter $filter, array $driver_classes = [] ) {
		$factory = Closure::bind(
			static function ( Filter $flt, array $classes ) {
				return FeatureContext::create_coverage_driver( $flt, $classes );
			},
			null,
			FeatureContext::class
		);

		return $factory( $filter, $driver_classes );
	}

	private function load_generate_coverage_helpers(): void {
		putenv( 'BEHAT_FEATURE_TITLE' );
		putenv( 'BEHAT_SCENARIO_TITLE' );
		require_once dirname( __DIR__, 2 ) . '/utils/generate-coverage.php';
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
	 * @param callable|null $on_warning
	 * @return array<string, array<int, int>>
	 */
	private function aggregate_raw_coverage_files( array $raw_files, ?callable $on_warning = null ): array {
		$aggregator = Closure::bind(
			static function ( array $files, ?callable $warn ): array {
				return FeatureContext::aggregate_raw_coverage_files( $files, $warn );
			},
			null,
			FeatureContext::class
		);

		return $aggregator( $raw_files, $on_warning );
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
			/** @var \SplFileInfo $item */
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

		$env = $this->get_php_tuning_env_variables( true, true );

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

	public function test_php_tuning_is_skipped_when_coverage_driver_does_not_support_pcov(): void {
		putenv( 'WP_CLI_TEST_COVERAGE=true' );

		// Legacy php-code-coverage v7/v8 selects Xdebug even if PCOV is loaded, so tuning must stay off.
		$this->assertSame( [], $this->get_php_tuning_env_variables( true, false ) );
	}

	public function test_create_coverage_driver_supports_early_v9_and_legacy_v7_v8(): void {
		$filter = new Filter();

		$driver_factory_stub = new class() {
			/**
			 * @param Filter $filter
			 * @return object
			 */
			// phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches php-code-coverage Driver::forLineCoverage().
			public static function forLineCoverage( Filter $filter ) {
				return (object) [
					'source' => 'early-v9-factory',
					'filter' => $filter,
				];
			}
		};

		$xdebug_legacy_stub = new class() {
		};

		$driver_factory_class = get_class( $driver_factory_stub );
		$xdebug_legacy_class  = get_class( $xdebug_legacy_stub );

		// Early v9 (no Selector) delegates to Driver::forLineCoverage($filter),
		// which picks PCOV, Xdebug 3, Xdebug 2, or Phpdbg appropriately.
		$driver = $this->create_coverage_driver(
			$filter,
			[
				'selector'       => 'WP_CLI\Tests\MissingSelector',
				'driver_factory' => $driver_factory_class,
				'xdebug_legacy'  => $xdebug_legacy_class,
			]
		);
		$this->assertInstanceOf( \stdClass::class, $driver );
		$this->assertSame( 'early-v9-factory', $driver->source );
		$this->assertSame( $filter, $driver->filter );

		// Legacy v7/v8 (no Selector, no Driver::forLineCoverage) selects zero-arg Driver\Xdebug.
		$driver = $this->create_coverage_driver(
			$filter,
			[
				'selector'       => 'WP_CLI\Tests\MissingSelector',
				'driver_factory' => 'WP_CLI\Tests\MissingDriverFactory',
				'xdebug_legacy'  => $xdebug_legacy_class,
			]
		);
		$this->assertInstanceOf( $xdebug_legacy_class, $driver );
	}

	public function test_merge_coverage_reports_resets_cached_process_env_for_subsequent_suites(): void {
		$raw_data_class = $this->get_raw_coverage_data_class();
		if ( null === $raw_data_class ) {
			$this->markTestSkipped( 'Installed php-code-coverage does not provide RawCodeCoverageData.' );
		}

		$this->load_generate_coverage_helpers();

		$project_dir = $this->create_sample_project();
		$covered     = (string) realpath( "{$project_dir}/src/Covered.php" );
		$logs_dir    = "{$project_dir}/build/logs";

		putenv( 'WP_CLI_TEST_COVERAGE=true' );

		$save_and_reset = Closure::bind(
			static function ( string $proj ): array {
				$saved                                 = [
					FeatureContext::$behat_run_dir,
					FeatureContext::$coverage_run_dir,
					FeatureContext::$coverage_filter_file,
					FeatureContext::$process_env_variables,
				];
				FeatureContext::$behat_run_dir         = $proj;
				FeatureContext::$coverage_run_dir      = null;
				FeatureContext::$coverage_filter_file  = null;
				FeatureContext::$process_env_variables = null;
				return $saved;
			},
			null,
			FeatureContext::class
		);

		$restore = Closure::bind(
			static function ( array $saved ): void {
				list(
					FeatureContext::$behat_run_dir,
					FeatureContext::$coverage_run_dir,
					FeatureContext::$coverage_filter_file,
					FeatureContext::$process_env_variables
				) = $saved;
			},
			null,
			FeatureContext::class
		);

		$build_suite_env = Closure::bind(
			static function (): array {
				return FeatureContext::get_process_env_variables( true );
			},
			null,
			FeatureContext::class
		);

		$is_env_cached = Closure::bind(
			static function (): bool {
				return null !== FeatureContext::$process_env_variables;
			},
			null,
			FeatureContext::class
		);

		$saved = $save_and_reset( $project_dir );

		try {
			// Verify default binary discovery remains cached across repeated calls with WP_CLI_BIN_DIR unset.
			$bin_first  = FeatureContext::get_bin_path();
			$bin_second = FeatureContext::get_bin_path();
			$this->assertIsString( $bin_first );
			$this->assertNotSame( '', $bin_first );
			$this->assertSame( $bin_first, $bin_second );

			// Suite 1: shell-only (produces no coverage files), then merges & resets state.
			$suite1_env = $build_suite_env();
			$suite1_dir = (string) $suite1_env['WP_CLI_TEST_COVERAGE_DIR'];
			$this->assertTrue( $is_env_cached() );
			$this->assertDirectoryExists( $suite1_dir );

			FeatureContext::merge_coverage_reports( $this->createStub( Driver::class ) );

			$this->assertFalse( $is_env_cached(), 'merge_coverage_reports() must reset cached process env.' );
			$this->assertDirectoryDoesNotExist( $suite1_dir );
			$this->assertFileDoesNotExist( "{$logs_dir}/behat-coverage.xml" );

			// Suite 2: real get_process_env_variables() must succeed again and allocate a fresh directory.
			$suite2_env = $build_suite_env();
			$suite2_dir = (string) $suite2_env['WP_CLI_TEST_COVERAGE_DIR'];
			$this->assertNotSame( $suite1_dir, $suite2_dir );
			$this->assertDirectoryExists( $suite2_dir );
			$this->assertFileExists( (string) $suite2_env['WP_CLI_TEST_COVERAGE_FILTER_FILE'] );

			wp_cli_tests_coverage_append_raw_record(
				"{$suite2_dir}/raw.jsonl",
				[
					$covered => [
						8 => 1,
						9 => 1,
					],
				]
			);

			FeatureContext::merge_coverage_reports( $this->createStub( Driver::class ) );

			$this->assertFalse( $is_env_cached() );
			$this->assertDirectoryDoesNotExist( $suite2_dir );
			$this->assertFileExists( "{$logs_dir}/behat-coverage.xml" );
			$this->assertStringContainsString( $covered, (string) file_get_contents( "{$logs_dir}/behat-coverage.xml" ) );
		} finally {
			$restore( $saved );
		}
	}

	public function test_php_tuning_is_skipped_during_xdebug_coverage(): void {
		putenv( 'WP_CLI_TEST_COVERAGE=true' );

		$this->assertSame( [], $this->get_php_tuning_env_variables( false, true ) );
	}

	public function test_php_tuning_can_be_disabled_during_pcov_coverage(): void {
		putenv( 'WP_CLI_TEST_COVERAGE=1' );
		putenv( 'WP_CLI_TEST_PHP_TUNING=off' );

		$this->assertSame( [], $this->get_php_tuning_env_variables( true, true ) );
	}

	public function test_php_tuning_preserves_explicit_xdebug_mode_during_pcov_coverage(): void {
		putenv( 'WP_CLI_TEST_COVERAGE=1' );
		putenv( 'XDEBUG_MODE=debug' );

		$env = $this->get_php_tuning_env_variables( true, true );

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
					15 => -1,
				],
			],
			[
				'/proj/src/A.php' => [
					10 => 1,
					11 => -1,
					12 => -1,
					13 => -1,
					15 => -2,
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
					15 => -2,
					14 => -2,
				],
				'/proj/src/B.php' => [
					5 => 1,
				],
			],
			$merged
		);
	}

	public function test_dead_line_precedence_matches_php_report_clover_output(): void {
		$raw_data_class = $this->get_raw_coverage_data_class();
		if ( null === $raw_data_class ) {
			$this->markTestSkipped( 'Installed php-code-coverage does not provide RawCodeCoverageData.' );
		}

		$project_dir   = $this->create_sample_project();
		$covered       = (string) realpath( "{$project_dir}/src/Covered.php" );
		$project_files = $this->get_project_coverage_files( $project_dir );

		$process_runs = [
			[
				$covered => [
					8  => 1,
					9  => -1,
					12 => -2,
				],
			],
			[
				$covered => [
					8  => -2,
					9  => -2,
					12 => -1,
				],
			],
		];

		// Legacy PHPReport path.
		$cov_dir = $this->make_temp_dir( 'wp-cli-test-dead-legacy-' );
		foreach ( $process_runs as $index => $raw_lines ) {
			$proc_filter = new Filter();
			$proc_filter->includeFiles( $project_files );
			$proc_coverage = new CodeCoverage( $this->createStub( Driver::class ), $proc_filter );
			/** @var \SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData $raw_data */
			$raw_data = $raw_data_class::fromXdebugWithoutPathCoverage( $raw_lines );
			$proc_coverage->append( $raw_data, "Dead - {$index}" );
			( new PHPReport() )->process( $proc_coverage, "{$cov_dir}/run-{$index}.cov" );
		}

		$legacy_filter   = new Filter();
		$legacy_coverage = new CodeCoverage( $this->createStub( Driver::class ), $legacy_filter );
		$this->merge_coverage_directory( $legacy_coverage, $legacy_filter, $cov_dir, $project_dir );
		$legacy_xml = ( new Clover() )->process( $legacy_coverage );

		// Raw JSONL path.
		$raw_dir  = $this->make_temp_dir( 'wp-cli-test-dead-raw-' );
		$raw_file = "{$raw_dir}/raw.jsonl";
		foreach ( $process_runs as $raw_lines ) {
			file_put_contents( $raw_file, "\n" . json_encode( $raw_lines, JSON_UNESCAPED_SLASHES ) . "\n", FILE_APPEND | LOCK_EX );
		}

		$raw_filter   = new Filter();
		$raw_coverage = new CodeCoverage( $this->createStub( Driver::class ), $raw_filter );
		$this->merge_coverage_directory( $raw_coverage, $raw_filter, $raw_dir, $project_dir );
		$raw_xml = ( new Clover() )->process( $raw_coverage );

		$this->assertSame(
			$this->normalize_clover_xml( $legacy_xml ),
			$this->normalize_clover_xml( $raw_xml )
		);
	}

	public function test_truncated_raw_jsonl_record_preserves_subsequent_valid_record_and_reports_warning(): void {
		$this->load_generate_coverage_helpers();

		$dir      = $this->make_temp_dir( 'wp-cli-test-pcov-trunc-' );
		$raw_file = "{$dir}/raw.jsonl";

		// Simulate a process dying mid-write without a trailing newline.
		file_put_contents( $raw_file, '{"/proj/src/Truncated.php":{"1":1' );

		$write_warnings = [];
		$ok             = wp_cli_tests_coverage_append_raw_record(
			$raw_file,
			[
				'/proj/src/Valid.php' => [
					4 => 1,
					5 => -1,
				],
			],
			static function ( string $message ) use ( &$write_warnings ): void {
				$write_warnings[] = $message;
			}
		);

		$this->assertTrue( $ok );
		$this->assertSame( [], $write_warnings );

		$read_warnings = [];
		$merged        = $this->aggregate_raw_coverage_files(
			[ $raw_file ],
			static function ( string $message ) use ( &$read_warnings ): void {
				$read_warnings[] = $message;
			}
		);

		$this->assertSame(
			[
				'/proj/src/Valid.php' => [
					4 => 1,
					5 => -1,
				],
			],
			$merged
		);
		$this->assertCount( 1, $read_warnings );
		$this->assertStringContainsString( 'malformed raw coverage record', $read_warnings[0] );

		// Writing into a non-existent directory must report failure and emit a warning.
		$fail_warnings = [];
		$failed        = wp_cli_tests_coverage_append_raw_record(
			"{$dir}/missing/raw.jsonl",
			[ '/proj/src/Valid.php' => [ 4 => 1 ] ],
			static function ( string $message ) use ( &$fail_warnings ): void {
				$fail_warnings[] = $message;
			}
		);
		$this->assertFalse( $failed );
		$this->assertCount( 1, $fail_warnings );
		$this->assertStringContainsString( 'Failed to write raw coverage data', $fail_warnings[0] );
	}

	public function test_symlinked_source_file_matches_php_report_filtering_and_clover_output(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlink tests require elevated privileges on Windows.' );
		}

		$this->load_generate_coverage_helpers();

		$project_dir  = $this->create_sample_project();
		$external_dir = $this->make_temp_dir( 'wp-cli-test-pcov-ext-' );
		$external_php = "{$external_dir}/External.php";
		file_put_contents(
			$external_php,
			<<<'PHP'
<?php

function sample_external_linked(): int {
	$val = 7;
	return $val;
}

PHP
		);
		symlink( $external_php, "{$project_dir}/src/Linked.php" );

		$canonical_external = (string) realpath( $external_php );
		$ignored            = (string) realpath( "{$project_dir}/tests/Ignored.php" );

		$waiting = [ $canonical_external, $ignored ];

		// Test precomputed filter file path.
		$filter_file = "{$project_dir}/filter-files.json";
		file_put_contents( $filter_file, (string) json_encode( $this->get_project_coverage_files( $project_dir ), JSON_UNESCAPED_SLASHES ) );

		$this->assertSame(
			[ $canonical_external ],
			wp_cli_tests_coverage_filter_waiting_files( $waiting, $project_dir, $filter_file )
		);

		// Test standalone fallback discovery without precomputed filter file.
		$this->assertSame(
			[ $canonical_external ],
			wp_cli_tests_coverage_filter_waiting_files( $waiting, $project_dir )
		);

		$raw_data_class = $this->get_raw_coverage_data_class();
		if ( null === $raw_data_class ) {
			return;
		}

		$raw_lines = [
			$canonical_external => [
				4 => 1,
				5 => 1,
			],
		];

		$raw_dir = $this->make_temp_dir( 'wp-cli-test-pcov-sym-raw-' );
		wp_cli_tests_coverage_append_raw_record( "{$raw_dir}/raw.jsonl", $raw_lines );

		$raw_filter   = new Filter();
		$raw_coverage = new CodeCoverage( $this->createStub( Driver::class ), $raw_filter );
		$this->merge_coverage_directory( $raw_coverage, $raw_filter, $raw_dir, $project_dir );
		$raw_xml = ( new Clover() )->process( $raw_coverage );

		$this->assertStringContainsString( $canonical_external, $raw_xml );
		$line_coverage = $raw_coverage->getData()->lineCoverage();
		$this->assertArrayHasKey( $canonical_external, $line_coverage );
		$this->assertIsArray( $line_coverage[ $canonical_external ][4] );
		$this->assertNotSame( [], $line_coverage[ $canonical_external ][4] );
	}

	public function test_empty_project_filter_retains_all_waiting_files_like_pcov_driver(): void {
		$this->load_generate_coverage_helpers();

		// Project with no php/, src/, or *-command.php files.
		$project_dir = $this->make_temp_dir( 'wp-cli-test-pcov-empty-proj-' );
		mkdir( "{$project_dir}/lib", 0777, true );
		$custom_file = "{$project_dir}/lib/Custom.php";
		file_put_contents(
			$custom_file,
			<<<'PHP'
<?php

function sample_custom_lib(): bool {
	return true;
}

PHP
		);
		$canonical_custom = (string) realpath( $custom_file );

		$this->assertSame( [], $this->get_project_coverage_files( $project_dir ) );

		// Both precomputed empty filter JSON and standalone discovery must retain all waiting files.
		$filter_file = "{$project_dir}/filter-files.json";
		file_put_contents( $filter_file, '[]' );

		$this->assertSame(
			[ $canonical_custom ],
			wp_cli_tests_coverage_filter_waiting_files( [ $canonical_custom ], $project_dir, $filter_file )
		);
		$this->assertSame(
			[ $canonical_custom ],
			wp_cli_tests_coverage_filter_waiting_files( [ $canonical_custom ], $project_dir )
		);

		$raw_data_class = $this->get_raw_coverage_data_class();
		if ( null === $raw_data_class ) {
			return;
		}

		$raw_dir = $this->make_temp_dir( 'wp-cli-test-pcov-empty-raw-' );
		wp_cli_tests_coverage_append_raw_record(
			"{$raw_dir}/raw.jsonl",
			[
				$canonical_custom => [
					4 => 1,
				],
			]
		);

		$raw_filter   = new Filter();
		$raw_coverage = new CodeCoverage( $this->createStub( Driver::class ), $raw_filter );
		$this->merge_coverage_directory( $raw_coverage, $raw_filter, $raw_dir, $project_dir );
		$raw_xml = ( new Clover() )->process( $raw_coverage );

		$this->assertStringContainsString( $canonical_custom, $raw_xml );
	}

	public function test_interrupted_run_artifacts_do_not_contaminate_subsequent_run(): void {
		$raw_data_class = $this->get_raw_coverage_data_class();
		if ( null === $raw_data_class ) {
			$this->markTestSkipped( 'Installed php-code-coverage does not provide RawCodeCoverageData.' );
		}

		$this->load_generate_coverage_helpers();

		$project_dir = $this->create_sample_project();
		$covered     = (string) realpath( "{$project_dir}/src/Covered.php" );
		$logs_dir    = "{$project_dir}/build/logs";

		// Simulate artifacts left behind by an earlier aborted run (both root and orphaned run dir).
		mkdir( "{$logs_dir}/run-99999-aborted", 0777, true );
		wp_cli_tests_coverage_append_raw_record(
			"{$logs_dir}/raw.jsonl",
			[
				$covered => [
					21 => 1,
				],
			]
		);
		wp_cli_tests_coverage_append_raw_record(
			"{$logs_dir}/run-99999-aborted/raw.jsonl",
			[
				$covered => [
					21 => 1,
				],
			]
		);

		putenv( 'WP_CLI_TEST_COVERAGE=true' );

		$setup_run = Closure::bind(
			static function ( string $proj ): array {
				$prev_behat_dir                   = FeatureContext::$behat_run_dir;
				$prev_run_dir                     = FeatureContext::$coverage_run_dir;
				$prev_filter_file                 = FeatureContext::$coverage_filter_file;
				FeatureContext::$behat_run_dir    = $proj;
				FeatureContext::$coverage_run_dir = null;
				$run_dir                          = FeatureContext::get_coverage_run_dir( $proj, true );
				$filter_file                      = FeatureContext::write_coverage_filter_file( $proj, $run_dir );
				return [ $run_dir, $filter_file, $prev_behat_dir, $prev_run_dir, $prev_filter_file ];
			},
			null,
			FeatureContext::class
		);

		$restore_run = Closure::bind(
			static function ( $prev_behat_dir, $prev_run_dir, $prev_filter_file ): void {
				FeatureContext::$behat_run_dir        = $prev_behat_dir;
				FeatureContext::$coverage_run_dir     = $prev_run_dir;
				FeatureContext::$coverage_filter_file = $prev_filter_file;
			},
			null,
			FeatureContext::class
		);

		list( $run_dir, $filter_file, $prev_behat_dir, $prev_run_dir, $prev_filter_file ) = $setup_run( $project_dir );

		try {
			$this->assertNotSame( $logs_dir, $run_dir );
			$this->assertDirectoryExists( $run_dir );
			$this->assertNotNull( $filter_file );
			$this->assertFileExists( (string) $filter_file );

			// Verify generate-coverage's dir resolver honors WP_CLI_TEST_COVERAGE_DIR.
			putenv( "WP_CLI_TEST_COVERAGE_DIR={$run_dir}" );
			$this->assertSame( $run_dir, wp_cli_tests_coverage_resolve_dir( $project_dir ) );

			// Current run only covers line 8-9, NOT line 21 from the aborted run.
			wp_cli_tests_coverage_append_raw_record(
				"{$run_dir}/raw.jsonl",
				[
					$covered => [
						8  => 1,
						9  => 1,
						12 => -1,
						21 => -1,
					],
				]
			);

			FeatureContext::merge_coverage_reports( $this->createStub( Driver::class ) );

			$report = "{$logs_dir}/behat-coverage.xml";
			$this->assertFileExists( $report );
			$this->assertDirectoryDoesNotExist( $run_dir );

			$xml = (string) file_get_contents( $report );
			$this->assertNotSame( '', $xml );
			$doc = new DOMDocument();
			$doc->loadXML( $xml );

			$covered_counts = [];
			foreach ( $doc->getElementsByTagName( 'file' ) as $file_node ) {
				if ( $file_node->getAttribute( 'name' ) === $covered ) {
					foreach ( $file_node->getElementsByTagName( 'line' ) as $line_node ) {
						$covered_counts[ (int) $line_node->getAttribute( 'num' ) ] = (int) $line_node->getAttribute( 'count' );
					}
				}
			}

			$this->assertSame( 1, $covered_counts[8] ?? null );
			$this->assertSame( 0, $covered_counts[21] ?? null );
		} finally {
			$restore_run( $prev_behat_dir, $prev_run_dir, $prev_filter_file );
		}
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
		$this->assertIsArray( $raw_line_coverage[ $covered ][8] );
		$this->assertNotSame( [], $raw_line_coverage[ $covered ][8] );
		$this->assertIsArray( $raw_line_coverage[ $covered ][12] );
		$this->assertNotSame( [], $raw_line_coverage[ $covered ][12] );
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
		$this->assertIsArray( $line_coverage[ $covered ][8] );
		$this->assertNotSame( [], $line_coverage[ $covered ][8] );
		$this->assertIsArray( $line_coverage[ $covered ][9] );
		$this->assertNotSame( [], $line_coverage[ $covered ][9] );
		$this->assertIsArray( $line_coverage[ $covered ][21] );
		$this->assertNotSame( [], $line_coverage[ $covered ][21] );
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
		$this->assertNotSame( '', $xml );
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
