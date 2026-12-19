<?php

/**
 * This script is added via the `WP_CLI_REQUIRE` environment variable to the WP-CLI commands executed by the Behat test runner.
 * It starts coverage collection right away and registers a shutdown hook to complete it
 * after the respective WP-CLI command has finished.
 */

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Driver\Selector;
use SebastianBergmann\CodeCoverage\Driver\Xdebug;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Report\PHP as PHPReport;

if ( ! function_exists( 'wp_cli_tests_coverage_resolve_dir' ) ) {
	/**
	 * Resolve the directory where intermediate coverage files should be written.
	 *
	 * Prefers the unique per-run directory provided via `WP_CLI_TEST_COVERAGE_DIR`
	 * so that interrupted runs cannot contaminate subsequent runs.
	 *
	 * @param string $project_dir Project root directory.
	 * @return string
	 */
	function wp_cli_tests_coverage_resolve_dir( string $project_dir ): string {
		$coverage_dir = (string) getenv( 'WP_CLI_TEST_COVERAGE_DIR' );
		if ( '' !== $coverage_dir ) {
			return $coverage_dir;
		}

		// Parallel workers each collect into a directory of their own, see FeatureContext::merge_coverage_reports().
		$coverage_id = preg_replace( '/[^A-Za-z0-9_-]+/', '-', (string) getenv( 'WP_CLI_TEST_COVERAGE_ID' ) );
		return '' !== $coverage_id ? "{$project_dir}/build/logs/behat-{$coverage_id}" : "{$project_dir}/build/logs";
	}
}

if ( ! function_exists( 'wp_cli_tests_coverage_discover_project_files' ) ) {
	/**
	 * Discover canonical project file paths matching the coverage filter.
	 *
	 * Matches `FeatureContext::get_project_coverage_files()` and
	 * `SebastianBergmann\CodeCoverage\Filter::includeFiles()`.
	 *
	 * @param string $project_dir Project root directory.
	 * @return list<string>
	 */
	function wp_cli_tests_coverage_discover_project_files( string $project_dir ): array {
		if ( '' === $project_dir || ! is_dir( $project_dir ) ) {
			return [];
		}

		$canonical = [];

		foreach ( new DirectoryIterator( $project_dir ) as $item ) {
			if ( $item->isDir() && in_array( $item->getFilename(), [ 'php', 'src' ], true ) ) {
				foreach (
					new RecursiveIteratorIterator(
						new RecursiveDirectoryIterator( $item->getPathname(), RecursiveDirectoryIterator::SKIP_DOTS )
					) as $file
				) {
					if ( $file->isFile() && 'php' === $file->getExtension() ) {
						$resolved = realpath( $file->getPathname() );
						if ( false !== $resolved ) {
							$canonical[ $resolved ] = true;
						}
					}
				}
			} elseif ( $item->isFile() && false !== strpos( $item->getFilename(), '-command.php' ) ) {
				$resolved = realpath( $item->getPathname() );
				if ( false !== $resolved ) {
					$canonical[ $resolved ] = true;
				}
			}
		}

		return array_keys( $canonical );
	}
}

if ( ! function_exists( 'wp_cli_tests_coverage_filter_waiting_files' ) ) {
	/**
	 * Filter the list of files returned by `pcov\waiting()` to match `PcovDriver::stop()`.
	 *
	 * Uses a precomputed canonical file list when provided via `$filter_file` to avoid
	 * walking the project tree on every command invocation. When the project filter is empty,
	 * all waiting files are retained, matching `php-code-coverage`'s `PcovDriver::stop()`.
	 *
	 * @param array<mixed> $waiting     Paths returned by `pcov\waiting()`.
	 * @param string       $project_dir Project root directory (used if `$filter_file` is absent/unreadable).
	 * @param string       $filter_file Optional path to JSON file containing canonical allowed file paths.
	 * @return list<string>
	 */
	function wp_cli_tests_coverage_filter_waiting_files( array $waiting, string $project_dir, string $filter_file = '' ): array {
		if ( empty( $waiting ) ) {
			return [];
		}

		$allowed_files = null;
		if ( '' !== $filter_file && is_file( $filter_file ) ) {
			$contents = @file_get_contents( $filter_file );
			if ( false !== $contents ) {
				$decoded = json_decode( $contents, true );
				if ( is_array( $decoded ) ) {
					$allowed_files = $decoded;
				}
			}
		}

		if ( null === $allowed_files ) {
			$allowed_files = wp_cli_tests_coverage_discover_project_files( $project_dir );
		}

		$matched = [];

		if ( empty( $allowed_files ) ) {
			// Match php-code-coverage's PcovDriver::stop(): an empty Filter collects all waiting files.
			foreach ( $waiting as $file ) {
				if ( is_string( $file ) ) {
					$matched[] = $file;
				}
			}
			return $matched;
		}

		$is_windows     = '\\' === DIRECTORY_SEPARATOR;
		$allowed_lookup = [];

		foreach ( $allowed_files as $allowed ) {
			if ( ! is_string( $allowed ) || '' === $allowed ) {
				continue;
			}
			$key                    = $is_windows ? strtolower( str_replace( '\\', '/', $allowed ) ) : $allowed;
			$allowed_lookup[ $key ] = true;
		}

		foreach ( $waiting as $file ) {
			if ( ! is_string( $file ) ) {
				continue;
			}

			$direct_key = $is_windows ? strtolower( str_replace( '\\', '/', $file ) ) : $file;
			if ( isset( $allowed_lookup[ $direct_key ] ) ) {
				$matched[] = $file;
				continue;
			}

			$candidate = realpath( $file );
			if ( false !== $candidate ) {
				$resolved_key = $is_windows ? strtolower( str_replace( '\\', '/', $candidate ) ) : $candidate;
				if ( isset( $allowed_lookup[ $resolved_key ] ) ) {
					$matched[] = $file;
				}
			}
		}

		return $matched;
	}
}

if ( ! function_exists( 'wp_cli_tests_coverage_append_raw_record' ) ) {
	/**
	 * Append a raw PCOV coverage map as a newline-delimited JSON record.
	 *
	 * Prefixes and suffixes the record with a newline so that a truncated prior write
	 * cannot corrupt the next appended record.
	 *
	 * @param string                       $raw_file   Destination JSONL file path.
	 * @param array<string,array<int,int>> $collected  Collected line-coverage map.
	 * @param callable|null                $on_warning Optional warning callback; defaults to STDERR.
	 * @return bool True on successful write, false on encoding or I/O failure.
	 */
	function wp_cli_tests_coverage_append_raw_record( string $raw_file, array $collected, ?callable $on_warning = null ): bool {
		$warn = null !== $on_warning
			? $on_warning
			: static function ( string $message ): void {
				fwrite( STDERR, $message . "\n" );
			};

		$encoded = json_encode( empty( $collected ) ? new stdClass() : $collected, JSON_UNESCAPED_SLASHES );
		if ( false === $encoded ) {
			$warn( "WP-CLI tests warning: Failed to encode raw coverage data for {$raw_file}." );
			return false;
		}

		$payload = "\n" . $encoded . "\n";
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Write failure is checked below and reported via warning.
		$written = @file_put_contents( $raw_file, $payload, FILE_APPEND | LOCK_EX );
		if ( false === $written || strlen( $payload ) !== $written ) {
			$warn( "WP-CLI tests warning: Failed to write raw coverage data to {$raw_file}." );
			return false;
		}

		return true;
	}
}

/*
 * The names of the current feature and scenario are passed on from the Behat test runner
 * to this script through environment variables.
 */
$feature   = getenv( 'BEHAT_FEATURE_TITLE' );
$scenario  = getenv( 'BEHAT_SCENARIO_TITLE' );
$step_line = (int) getenv( 'BEHAT_STEP_LINE' );
$name      = "{$feature} - {$scenario} - {$step_line}";

/*
 * Do not run coverage if they are empty, which means we are running some command
 * during test preparation, e.g. the `wp core download` in `FeatureContext::prepare()`.
 */
if ( empty( $feature ) || empty( $scenario ) ) {
	return;
}

$project_dir = (string) getenv( 'TEST_RUN_DIR' );

/*
 * Fast path for PCOV: avoid loading phpunit/php-code-coverage, scanning the project tree,
 * and running PHPReport::process() on every `wp` invocation. Instead, collect raw line hits
 * directly from PCOV and append a compact JSON line to a per-run `raw.jsonl` file, which
 * FeatureContext::merge_coverage_reports() aggregates in memory once at the end of the worker.
 *
 * Raw aggregation records binary line coverage (`count="1"` per covered line in Clover XML
 * rather than per-step hit counts). Set `WP_CLI_TEST_COVERAGE_RAW=0` to fall back to
 * per-command `.cov` serialization via PHPReport.
 */
$pcov_active = extension_loaded( 'pcov' )
	&& filter_var( ini_get( 'pcov.enabled' ), FILTER_VALIDATE_BOOLEAN )
	&& function_exists( 'pcov\start' )
	&& function_exists( 'pcov\stop' )
	&& function_exists( 'pcov\waiting' )
	&& function_exists( 'pcov\collect' )
	&& function_exists( 'pcov\clear' )
	&& defined( 'pcov\inclusive' );

$raw_mode = getenv( 'WP_CLI_TEST_COVERAGE_RAW' );
$use_raw  = false;

if ( $pcov_active && '0' !== $raw_mode ) {
	if ( '1' === $raw_mode ) {
		$use_raw = true;
	} else {
		if ( ! class_exists( 'SebastianBergmann\CodeCoverage\Filter' ) ) {
			if ( ! file_exists( $project_dir . '/vendor/autoload.php' ) ) {
				die( 'Could not load dependencies for generating code coverage' );
			}
			require "{$project_dir}/vendor/autoload.php";
		}

		$driver_supports_pcov = class_exists( Selector::class )
			|| class_exists( 'SebastianBergmann\CodeCoverage\Driver\PcovDriver' );

		$use_raw = $driver_supports_pcov && (
			(
				class_exists( 'SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData' )
				&& method_exists( 'SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData', 'fromXdebugWithoutPathCoverage' )
			) || (
				class_exists( 'SebastianBergmann\CodeCoverage\RawCodeCoverageData' )
				&& method_exists( 'SebastianBergmann\CodeCoverage\RawCodeCoverageData', 'fromXdebugWithoutPathCoverage' )
			)
		);
	}
}

if ( $use_raw ) {
	\pcov\start();

	register_shutdown_function(
		static function () use ( $project_dir ) {
			\pcov\stop();

			$waiting     = \pcov\waiting();
			$filter_file = (string) getenv( 'WP_CLI_TEST_COVERAGE_FILTER_FILE' );
			$matched     = is_array( $waiting )
				? wp_cli_tests_coverage_filter_waiting_files( $waiting, $project_dir, $filter_file )
				: [];

			$collected = ! empty( $matched ) ? \pcov\collect( \pcov\inclusive, $matched ) : [];
			\pcov\clear();

			$coverage_dir = wp_cli_tests_coverage_resolve_dir( $project_dir );
			$raw_file     = "{$coverage_dir}/raw.jsonl";

			if ( empty( $collected ) && file_exists( $raw_file ) ) {
				return;
			}

			if ( ! is_dir( $coverage_dir ) && ! @mkdir( $coverage_dir, 0777, true ) && ! is_dir( $coverage_dir ) ) {
				fwrite( STDERR, "WP-CLI tests warning: Could not create coverage directory {$coverage_dir}.\n" );
				return;
			}

			wp_cli_tests_coverage_append_raw_record( $raw_file, is_array( $collected ) ? $collected : [] );
		}
	);

	return;
}

if ( ! class_exists( 'SebastianBergmann\CodeCoverage\Filter' ) ) {
	if ( ! file_exists( $project_dir . '/vendor/autoload.php' ) ) {
		die( 'Could not load dependencies for generating code coverage' );
	}
	require "{$project_dir}/vendor/autoload.php";
}

$files = wp_cli_tests_coverage_discover_project_files( $project_dir );

$filter = new Filter();

if ( method_exists( $filter, 'includeFiles' ) ) {
	$filter->includeFiles( $files );
} else {
	$filter->addFilesToWhitelist( $files );
}

if ( class_exists( Selector::class ) ) {
	$driver = ( new Selector() )->forLineCoverage( $filter );
} elseif ( $pcov_active && class_exists( 'SebastianBergmann\CodeCoverage\Driver\PcovDriver' ) ) {
	$pcov_driver_class = 'SebastianBergmann\CodeCoverage\Driver\PcovDriver';
	$driver            = new $pcov_driver_class( $filter );
} else {
	$driver = null;
	foreach (
		[
			'SebastianBergmann\CodeCoverage\Driver\Xdebug3Driver',
			'SebastianBergmann\CodeCoverage\Driver\Xdebug2Driver',
			'SebastianBergmann\CodeCoverage\Driver\XdebugDriver',
		] as $xdebug_driver_class
	) {
		if ( class_exists( $xdebug_driver_class ) ) {
			$driver = new $xdebug_driver_class( $filter );
			break;
		}
	}

	if ( null === $driver ) {
		$driver = new Xdebug();
	}
}

$coverage = new CodeCoverage( $driver, $filter );

$coverage->start( $name );

register_shutdown_function(
	static function () use ( $coverage, $feature, $scenario, $step_line, $name, $project_dir ) {
		$coverage->stop();

		$feature_suffix  = preg_replace( '/[^a-z0-9]+/', '-', strtolower( $feature ) );
		$scenario_suffix = preg_replace( '/[^a-z0-9]+/', '-', strtolower( $scenario ) );
		$db_type         = strtolower( (string) getenv( 'WP_CLI_TEST_DBTYPE' ) );
		$coverage_dir    = wp_cli_tests_coverage_resolve_dir( $project_dir );
		$destination     = "{$coverage_dir}/{$feature_suffix}-{$scenario_suffix}-{$step_line}-{$db_type}.cov";

		$dir = dirname( $destination );
		if ( ! file_exists( $dir ) && ! @mkdir( $dir, 0777, true ) && ! is_dir( $dir ) ) {
			fwrite( STDERR, "WP-CLI tests warning: Could not create coverage directory {$dir}.\n" );
			return;
		}

		( new PHPReport() )->process( $coverage, $destination );
	}
);
