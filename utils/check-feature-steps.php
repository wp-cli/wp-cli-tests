<?php
/**
 * Reports steps in feature files that no step definition matches, with the
 * closest existing steps, before any scenario has to be set up.
 *
 * Usage: php check-feature-steps.php [<behat option or path> ...]
 *
 * Expects to run from the package root with BEHAT_PARAMS set the way
 * run-behat-tests sets it. Exits with 1 if it finds an undefined step, with 2
 * if the definitions cannot be listed, and with 0 otherwise.
 */

namespace WP_CLI\Tests;

if ( is_file( 'vendor/autoload.php' ) ) {
	require_once 'vendor/autoload.php';
}
if ( ! class_exists( StepChecker::class ) ) {
	require_once __DIR__ . '/../src/StepChecker.php';
}

/**
 * @param string[] $args Command-line arguments, options included.
 * @return int Exit status.
 */
function check_feature_steps( array $args ) {
	if ( ! is_file( 'vendor/bin/behat' ) ) {
		return 0;
	}

	$args = StepChecker::split_args( $args );
	if ( $args['skip'] || StepChecker::config_may_filter( $args['config'], (string) getcwd(), (string) getenv( 'BEHAT_PARAMS' ) ) ) {
		return 0;
	}

	// A worker of a parallel run gets a list of the scenarios to run, all of which were checked before.
	foreach ( $args['paths'] as $path ) {
		if ( is_file( $path ) && '.feature' !== substr( $path, -8 ) ) {
			return 0;
		}
	}

	$listing = [];
	exec( escapeshellarg( PHP_BINARY ) . ' vendor/bin/behat --definitions=l --no-colors ' . implode( ' ', array_map( 'escapeshellarg', $args['config'] ) ) . ' 2>/dev/null', $listing, $status );
	if ( 0 !== $status ) {
		// Some of the definitions may be missing, which run-behat-tests does not take for a finding.
		fwrite( STDERR, "Could not list the step definitions (exit status {$status}).\n" );
		return 2;
	}

	$definitions = StepChecker::parse_definitions( implode( "\n", $listing ) );
	if ( empty( $definitions ) ) {
		return 0;
	}

	$found = 0;
	foreach ( StepChecker::feature_files( $args['paths'] ) as $file => $lines ) {
		foreach ( StepChecker::find_undefined_steps( (string) file_get_contents( $file ), $definitions, $lines, $args['tags'], $args['names'] ) as $line => $step ) {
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

exit( check_feature_steps( array_slice( $argv ?? [], 1 ) ) );
