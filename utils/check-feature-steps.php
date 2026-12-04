<?php
/**
 * Reports steps in feature files that no step definition matches, with the
 * closest existing steps, before any scenario has to be set up.
 *
 * Usage: php check-feature-steps.php [<path>[:<line>] ...]
 *
 * Expects to run from the package root with BEHAT_PARAMS set the way
 * run-behat-tests sets it. Exits with 1 if it finds an undefined step, and
 * with 0 if it does not, or if the definitions cannot be listed.
 */

namespace WP_CLI\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once __DIR__ . '/../src/StepChecker.php';

/**
 * Lists the feature files that the given Behat path arguments point to.
 *
 * @param string[] $args Command-line arguments, options included.
 * @return string[]
 */
function feature_files_from_args( array $args ) {
	$paths = [];
	foreach ( $args as $arg ) {
		if ( '' === $arg || '-' === $arg[0] ) {
			continue;
		}
		$paths[] = (string) preg_replace( '/:\d+(?:-\d+)?$/', '', $arg );
	}
	if ( empty( $paths ) ) {
		$paths = [ 'features' ];
	}

	$files = [];
	foreach ( $paths as $path ) {
		if ( is_file( $path ) && '.feature' === substr( $path, -8 ) ) {
			$files[] = $path;
		} elseif ( is_dir( $path ) ) {
			$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( '.feature' === substr( $file->getFilename(), -8 ) ) {
					$files[] = $file->getPathname();
				}
			}
		}
	}
	sort( $files );

	return $files;
}

/**
 * @param string[] $args Command-line arguments, options included.
 * @return int Exit status.
 */
function check_feature_steps( array $args ) {
	if ( ! is_file( 'vendor/bin/behat' ) ) {
		return 0;
	}

	$listing     = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' vendor/bin/behat --definitions=l --no-colors 2>/dev/null' );
	$definitions = StepChecker::parse_definitions( $listing );
	if ( empty( $definitions ) ) {
		return 0;
	}

	$found = 0;
	foreach ( feature_files_from_args( $args ) as $file ) {
		foreach ( StepChecker::find_undefined_steps( (string) file_get_contents( $file ), $definitions ) as $line => $step ) {
			++$found;
			echo "{$file}:{$line}: No step definition matches \"{$step}\". Closest existing steps:\n";
			foreach ( StepChecker::suggest( $step, $definitions ) as $suggestion ) {
				echo "    {$suggestion}\n";
			}
		}
	}

	if ( 0 === $found ) {
		return 0;
	}

	echo "\n{$found} undefined " . ( 1 === $found ? 'step' : 'steps' ) . ". Use an existing step rather than defining a new one; `composer behat -- --definitions=l` lists them all.\n";

	return 1;
}

exit( check_feature_steps( array_slice( $argv, 1 ) ) );
