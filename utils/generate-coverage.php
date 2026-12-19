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
 * directly from PCOV and append a compact JSON line to a per-worker `raw.jsonl` file, which
 * FeatureContext::merge_coverage_reports() aggregates in memory once at the end of the worker.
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

		$use_raw = (
			class_exists( 'SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData' )
			&& method_exists( 'SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData', 'fromXdebugWithoutPathCoverage' )
		) || (
			class_exists( 'SebastianBergmann\CodeCoverage\RawCodeCoverageData' )
			&& method_exists( 'SebastianBergmann\CodeCoverage\RawCodeCoverageData', 'fromXdebugWithoutPathCoverage' )
		);
	}
}

if ( $use_raw ) {
	\pcov\start();

	register_shutdown_function(
		static function () use ( $project_dir ) {
			\pcov\stop();

			$waiting = \pcov\waiting();
			$matched = [];

			if ( is_array( $waiting ) && ! empty( $waiting ) ) {
				$is_windows   = '\\' === DIRECTORY_SEPARATOR;
				$project_root = realpath( $project_dir );
				if ( false === $project_root ) {
					$project_root = $project_dir;
				}
				$project_root = rtrim( str_replace( '\\', '/', $project_root ), '/' );
				$root_prefix  = $project_root . '/';
				$root_len     = strlen( $root_prefix );

				$dir_prefixes = [];
				foreach ( [ 'php', 'src' ] as $sub_dir ) {
					$resolved = realpath( $project_dir . DIRECTORY_SEPARATOR . $sub_dir );
					if ( false !== $resolved && is_dir( $resolved ) ) {
						$dir_prefixes[] = rtrim( str_replace( '\\', '/', $resolved ), '/' ) . '/';
					}
				}

				foreach ( $waiting as $file ) {
					if ( ! is_string( $file ) ) {
						continue;
					}

					$candidate  = realpath( $file );
					$normalized = str_replace( '\\', '/', false !== $candidate ? $candidate : $file );

					if ( '.php' === substr( $normalized, -4 ) ) {
						foreach ( $dir_prefixes as $prefix ) {
							$matches_prefix = $is_windows
								? 0 === strncasecmp( $normalized, $prefix, strlen( $prefix ) )
								: 0 === strncmp( $normalized, $prefix, strlen( $prefix ) );

							if ( $matches_prefix ) {
								$matched[] = $file;
								continue 2;
							}
						}
					}

					$matches_root = $is_windows
						? 0 === strncasecmp( $normalized, $root_prefix, $root_len )
						: 0 === strncmp( $normalized, $root_prefix, $root_len );

					if ( $matches_root ) {
						$relative = substr( $normalized, $root_len );
						if ( false === strpos( $relative, '/' ) && false !== strpos( $relative, '-command.php' ) ) {
							$matched[] = $file;
						}
					}
				}
			}

			$collected = ! empty( $matched ) ? \pcov\collect( \pcov\inclusive, $matched ) : [];
			\pcov\clear();

			// Parallel workers each collect into a directory of their own, see FeatureContext::merge_coverage_reports().
			$coverage_id  = preg_replace( '/[^A-Za-z0-9_-]+/', '-', (string) getenv( 'WP_CLI_TEST_COVERAGE_ID' ) );
			$coverage_dir = '' !== $coverage_id ? "$project_dir/build/logs/behat-$coverage_id" : "$project_dir/build/logs";
			$raw_file     = "$coverage_dir/raw.jsonl";

			if ( empty( $collected ) && file_exists( $raw_file ) ) {
				return;
			}

			if ( ! is_dir( $coverage_dir ) && ! @mkdir( $coverage_dir, 0777, true ) && ! is_dir( $coverage_dir ) ) {
				return;
			}

			$encoded = json_encode( empty( $collected ) ? new stdClass() : $collected, JSON_UNESCAPED_SLASHES );
			if ( false !== $encoded ) {
				file_put_contents( $raw_file, $encoded . "\n", FILE_APPEND | LOCK_EX );
			}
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

$filtered_items = new CallbackFilterIterator(
	new DirectoryIterator( $project_dir ),
	function ( $file ) {
		// Allow directories named "php" or "src"
		if ( $file->isDir() && in_array( $file->getFilename(), [ 'php', 'src' ], true ) ) {
			return true;
		}

		// Allow top-level files ending in "-command.php"
		if ( $file->isFile() && false !== strpos( $file->getFilename(), '-command.php' ) ) {
			return true;
		}

		return false;
	}
);

$files = [];

foreach ( $filtered_items as $item ) {
	if ( $item->isDir() ) {
		foreach (
			new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $item->getPathname(), RecursiveDirectoryIterator::SKIP_DOTS )
			) as $file
		) {
			if ( $file->isFile() && $file->getExtension() === 'php' ) {
				$files[] = $file->getPathname();
			}
		}
	} else {
		$files[] = $item->getPathname();
	}
}

$filter = new Filter();

if ( method_exists( $filter, 'includeFiles' ) ) {
	$filter->includeFiles( $files );
} else {
	$filter->addFilesToWhitelist( $files );
}

$coverage = new CodeCoverage(
	// Selector class was only added in v9.1 of the php-code-coverage library.
	class_exists( Selector::class ) ? ( new Selector() )->forLineCoverage( $filter ) : ( new Xdebug() ),
	$filter
);

$coverage->start( $name );

register_shutdown_function(
	static function () use ( $coverage, $feature, $scenario, $step_line, $name, $project_dir ) {
		$coverage->stop();

		$feature_suffix  = preg_replace( '/[^a-z0-9]+/', '-', strtolower( $feature ) );
		$scenario_suffix = preg_replace( '/[^a-z0-9]+/', '-', strtolower( $scenario ) );
		$db_type         = strtolower( getenv( 'WP_CLI_TEST_DBTYPE' ) );
		// Parallel workers each collect into a directory of their own, see FeatureContext::merge_coverage_reports().
		$coverage_id  = preg_replace( '/[^A-Za-z0-9_-]+/', '-', (string) getenv( 'WP_CLI_TEST_COVERAGE_ID' ) );
		$coverage_dir = '' !== $coverage_id ? "$project_dir/build/logs/behat-$coverage_id" : "$project_dir/build/logs";
		$destination  = "$coverage_dir/$feature_suffix-$scenario_suffix-$step_line-$db_type.cov";

		$dir = dirname( $destination );
		if ( ! file_exists( $dir ) ) {
			mkdir( $dir, 0777, true /*recursive*/ );
		}

		( new PHPReport() )->process( $coverage, $destination );
	}
);
