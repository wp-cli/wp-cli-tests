<?php
/**
 * Run the Behat scenarios of a project in several parallel workers.
 *
 * Used by `run-behat-tests` when WP_CLI_TEST_PARALLEL is set to a number of workers greater than 1.
 *
 * Every worker but the first gets its own temporary directory, and with it its own home directory,
 * caches and run directories, as well as its own test database. The first worker runs with the
 * environment as it is, and takes all scenarios that rely on resources shared across the system,
 * such as fixed ports or fixed paths in the system's temporary directory.
 *
 * Independent scenarios are ordered heaviest-first, grouped into adaptive chunks, and claimed
 * dynamically from a shared flock()-coordinated queue so that workers finish at about the same
 * time even when actual scenario durations diverge from estimates. The scenarios that failed are
 * recorded, so that `rerun-behat-tests` can run exactly those again.
 *
 * Usage: php behat-parallel.php <workers> <behat arguments> -- <arguments passed to run-behat-tests>
 */

use Behat\Gherkin\Filter\TagFilter;
use Behat\Gherkin\Keywords\CachedArrayKeywords;
use Behat\Gherkin\Lexer;
use Behat\Gherkin\Node\FeatureNode;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\ScenarioInterface;
use Behat\Gherkin\Node\TableNode;
use Behat\Gherkin\Parser;

/**
 * Scenarios whose steps match this are run by the first worker, one after the other.
 *
 * They use fixed ports, background processes, the scaffold test database or fixed paths in the
 * system's temporary directory, any of which would clash between workers.
 */
const WP_CLI_TESTS_SHARED_RESOURCES = '#localhost:\d+|127\.0\.0\.1:\d+|built-in web server|launch in the background|\bwp server\b|_scaffold\b|install-wp-tests|/tmp/#';

/**
 * Directory in which the database container of a Docker worker puts its socket, in both of its containers.
 */
const WP_CLI_TESTS_DOCKER_SOCKET_DIR = '/run/wp-cli-tests-mysqld';

/**
 * Default image repository for the prebuilt Docker worker images.
 */
const WP_CLI_TESTS_DOCKER_IMAGE_PREFIX = 'ghcr.io/wp-cli/wp-cli-tests-php';

/**
 * Get the file that holds the scenarios which failed in the last parallel run.
 *
 * @return string
 */
function wp_cli_tests_failures_file() {
	return rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'wp-cli-test-parallel-failures.scenarios';
}

/**
 * Get the null device path for the current operating system.
 *
 * @param bool|null $is_windows Optional. Override Windows detection for testing.
 * @return string
 */
function wp_cli_tests_null_device( $is_windows = null ) {
	if ( null === $is_windows ) {
		$is_windows = DIRECTORY_SEPARATOR === '\\';
	}

	return $is_windows ? 'NUL' : '/dev/null';
}

/**
 * Determine whether Behat should run directly in the current process instead of
 * going through parallel workers, Docker containers, or sharding.
 *
 * @param int                  $workers
 * @param bool                 $docker
 * @param array{int, int}|null $shard
 * @param bool                 $selects_scenarios
 * @param array<string>|null   $rerun_paths
 * @return bool
 */
function wp_cli_tests_should_run_directly( $workers, $docker, $shard, $selects_scenarios, $rerun_paths ) {
	return ( $workers < 2 && ! $docker && null === $shard )
		|| ( $selects_scenarios && null === $rerun_paths && ! $docker );
}

/**
 * Build the environment variables for a parallel worker.
 *
 * Every worker gets its own coverage report ID. Every worker beyond the first
 * also gets its own temporary directory (across TMPDIR, TEMP and TMP so both
 * Unix and Windows pick it up) and its own test database name.
 *
 * @param array<string, string> $base_env   Starting environment, such as from getenv().
 * @param int                   $index      Zero-based worker index.
 * @param string                $base_dir   Base directory for worker temp directories.
 * @param string                $db_name    Base test database name.
 * @param array{int, int}|null  $shard      Shard tuple [index, total], or null.
 * @param bool|null             $is_windows Optional. Override Windows detection for testing.
 * @return array<string, string>
 */
function wp_cli_tests_worker_env( array $base_env, $index, $base_dir, $db_name, $shard = null, $is_windows = null ) {
	if ( null === $is_windows ) {
		$is_windows = DIRECTORY_SEPARATOR === '\\';
	}

	$overrides = [
		'WP_CLI_TEST_COVERAGE_ID' => ( null !== $shard ? "shard-{$shard[0]}-" : '' ) . "worker-{$index}",
	];

	if ( $index > 0 ) {
		$separator                       = $is_windows ? '\\' : '/';
		$worker_tmp                      = rtrim( $base_dir, '/\\' ) . $separator . "worker-{$index}";
		$overrides['TMPDIR']             = $worker_tmp;
		$overrides['TEMP']               = $worker_tmp;
		$overrides['TMP']                = $worker_tmp;
		$overrides['WP_CLI_TEST_DBNAME'] = "{$db_name}_{$index}";
	}

	if ( $is_windows ) {
		// Windows environment variable names are case-insensitive; drop any
		// differently-cased duplicates before applying overrides so the child
		// process does not see stale values such as `Temp` alongside `TEMP`.
		$override_keys = array_map( 'strtoupper', array_keys( $overrides ) );
		foreach ( array_keys( $base_env ) as $key ) {
			if ( in_array( strtoupper( (string) $key ), $override_keys, true ) ) {
				unset( $base_env[ $key ] );
			}
		}
	}

	return array_merge( $base_env, $overrides );
}

/**
 * Get whether the scenarios run in Docker containers, as set through WP_CLI_TEST_DOCKER.
 *
 * @return string "auto" to run them without Docker where it cannot be used, "force" to fail
 *                instead, or an empty string to run them without Docker.
 */
function wp_cli_tests_docker_mode() {
	$value = strtolower( (string) getenv( 'WP_CLI_TEST_DOCKER' ) );

	if ( in_array( $value, [ 'auto', 'force' ], true ) ) {
		return $value;
	}

	return in_array( $value, [ '1', 'yes', 'true', 'on' ], true ) ? 'force' : '';
}

/**
 * Report that Docker cannot be used, and fail if it is required.
 *
 * @param string $reason
 */
function wp_cli_tests_without_docker( $reason ) {
	if ( 'force' === wp_cli_tests_docker_mode() ) {
		fwrite( STDERR, "Error: {$reason} Set WP_CLI_TEST_DOCKER to \"auto\" to run the scenarios without Docker in that case.\n" );
		exit( 1 );
	}

	fwrite( STDERR, "{$reason} Running the scenarios without Docker.\n" );
}

/**
 * Start the run over without Docker and exit with its exit code.
 *
 * The database check and the scenario selection were made for the containers,
 * so run-behat-tests has to make them again for the host.
 *
 * @param array<string>      $user_args
 * @param array<string>|null $rerun_paths Scenarios of a rerun, which are put back for it.
 */
function wp_cli_tests_restart_without_docker( array $user_args, $rerun_paths ) {
	if ( null !== $rerun_paths ) {
		file_put_contents( wp_cli_tests_failures_file(), implode( "\n", $rerun_paths ) . "\n" );
		$user_args[] = '--rerun';
	}

	$wp_version = getenv( 'WP_CLI_TEST_REQUESTED_WP_VERSION' );
	putenv( false === $wp_version || '' === $wp_version ? 'WP_VERSION' : "WP_VERSION={$wp_version}" );
	putenv( 'WP_CLI_TEST_DOCKER=0' );
	passthru( escapeshellarg( dirname( __DIR__ ) . '/bin/run-behat-tests' ) . ' ' . implode( ' ', array_map( 'escapeshellarg', $user_args ) ), $exit_code );
	exit( $exit_code );
}

/**
 * Build the argument vector to run a PHP script with an optional worker temp override.
 *
 * When a worker temporary directory is provided, `-d sys_temp_dir="<dir>"` is
 * passed to PHP so `sys_get_temp_dir()` resolves to that directory even when
 * php.ini sets `sys_temp_dir` (which otherwise overrides TMPDIR/TEMP/TMP) or
 * the path contains INI-special characters like `;`, `!`, `&`, or parentheses.
 *
 * @param array<string> $args       Script and arguments to pass to PHP.
 * @param string|null   $worker_tmp Optional. Worker-specific temporary directory.
 * @param bool          $quote_ini  Optional. Double-quote the INI value (disable only for Windows PHP < 7.4 escapeshellarg).
 * @return array<string>
 */
function wp_cli_tests_php_command_args( array $args, $worker_tmp = null, $quote_ini = true ) {
	$command = [ PHP_BINARY ];

	if ( null !== $worker_tmp && '' !== $worker_tmp ) {
		$command[] = '-d';
		$command[] = $quote_ini
			? 'sys_temp_dir="' . str_replace( [ '\\', '"' ], [ '\\\\', '\\"' ], $worker_tmp ) . '"'
			: 'sys_temp_dir=' . $worker_tmp;
	}

	return array_merge( $command, $args );
}

/**
 * Build the command for proc_open() to run a PHP script with the given arguments.
 *
 * On PHP 7.4+, returns an argument array so proc_open() invokes the executable
 * directly (via CreateProcessW on Windows) without going through cmd.exe or
 * escapeshellarg() (which replaces `"`, `%`, and `!` with spaces on Windows).
 * On PHP < 7.4, falls back to a quoted shell string prepared for proc_open().
 *
 * @param array<string> $args        Script and arguments to pass to PHP.
 * @param string|null   $worker_tmp  Optional. Worker-specific temporary directory.
 * @param bool|null     $is_windows  Optional. Override Windows detection for testing.
 * @param string|null   $php_version Optional. Override PHP version for testing.
 * @return array<string>|string
 */
function wp_cli_tests_php_command( array $args, $worker_tmp = null, $is_windows = null, $php_version = null ) {
	$windows = null === $is_windows ? 'Windows' === PHP_OS_FAMILY : $is_windows;
	$version = null === $php_version ? PHP_VERSION : $php_version;

	if ( version_compare( $version, '7.4', '>=' ) ) {
		return wp_cli_tests_php_command_args( $args, $worker_tmp, true );
	}

	// On Windows PHP < 7.4, escapeshellarg() replaces double quotes with spaces, so leave
	// the INI value unquoted on that legacy fallback path.
	$command_args = wp_cli_tests_php_command_args( $args, $worker_tmp, ! $windows );
	$command      = implode( ' ', array_map( 'escapeshellarg', $command_args ) );

	return wp_cli_tests_proc_open_command( $command, $windows, $version );
}

/**
 * Build the argument vector to run Behat with the given arguments.
 *
 * @param array<string> $args       Arguments to pass to Behat.
 * @param string|null   $worker_tmp Optional. Worker-specific temporary directory.
 * @param bool          $quote_ini  Optional. Double-quote the INI value (disable only for Windows PHP < 7.4 escapeshellarg).
 * @return array<string>
 */
function wp_cli_tests_behat_command_args( array $args, $worker_tmp = null, $quote_ini = true ) {
	return wp_cli_tests_php_command_args( array_merge( [ 'vendor/bin/behat' ], $args ), $worker_tmp, $quote_ini );
}

/**
 * Build the command for proc_open() to run Behat with the given arguments.
 *
 * @param array<string> $args        Arguments to pass to Behat.
 * @param string|null   $worker_tmp  Optional. Worker-specific temporary directory.
 * @param bool|null     $is_windows  Optional. Override Windows detection for testing.
 * @param string|null   $php_version Optional. Override PHP version for testing.
 * @return array<string>|string
 */
function wp_cli_tests_behat_command( array $args, $worker_tmp = null, $is_windows = null, $php_version = null ) {
	return wp_cli_tests_php_command( array_merge( [ 'vendor/bin/behat' ], $args ), $worker_tmp, $is_windows, $php_version );
}

/**
 * Prepare a command string for proc_open().
 *
 * On Windows with PHP < 8.0, proc_open() passes string commands to `cmd.exe /c`
 * without `/s`, which strips the first and last double quote when multiple
 * quoted arguments are present. Wrapping the command in an extra pair of double
 * quotes ensures `cmd.exe` strips only the outer wrapper. PHP 8.0+ uses
 * `cmd.exe /s /c "..."` automatically.
 *
 * @param string      $command     Shell command string.
 * @param bool|null   $is_windows  Optional. Override Windows detection for testing.
 * @param string|null $php_version Optional. Override PHP version for testing.
 * @return string
 */
function wp_cli_tests_proc_open_command( $command, $is_windows = null, $php_version = null ) {
	if ( null === $is_windows ) {
		$is_windows = 'Windows' === PHP_OS_FAMILY;
	}

	if ( null === $php_version ) {
		$php_version = PHP_VERSION;
	}

	if ( $is_windows && version_compare( $php_version, '8.0', '<' ) ) {
		return '"' . $command . '"';
	}

	return $command;
}

/**
 * Normalize a worker exit code so a signaled or otherwise abnormally terminated
 * worker (which PHP reports as -1) still causes the parallel runner to fail.
 *
 * @param int $code Exit code from proc_get_status().
 * @return int Non-negative exit code.
 */
function wp_cli_tests_normalize_exit_code( $code ) {
	return $code < 0 ? 1 : $code;
}

/**
 * Run Behat in the current process' environment and exit with its exit code.
 *
 * Uses proc_open() with wp_cli_tests_behat_command() (array command on PHP 7.4+,
 * wrapped string command on Windows PHP < 7.4) rather than passthru() so Windows
 * `cmd.exe /c` does not strip quotes or mangle special characters.
 *
 * @param array<string> $args
 */
function wp_cli_tests_run_behat_and_exit( array $args ) {
	// Pass an empty descriptor spec so the child inherits stdin/stdout/stderr
	// directly; passing the STDOUT resource rewinds fd 1 to offset 0 when stdout
	// is redirected to a file, overwriting earlier output such as shard headers.
	$proc = proc_open( wp_cli_tests_behat_command( $args ), [], $pipes );
	if ( ! is_resource( $proc ) ) {
		exit( 1 );
	}
	exit( proc_close( $proc ) );
}

/**
 * Load the Gherkin parser of the Behat installation.
 *
 * @return Parser
 */
function wp_cli_tests_gherkin_parser() {
	if ( method_exists( CachedArrayKeywords::class, 'withDefaultKeywords' ) ) {
		$keywords = CachedArrayKeywords::withDefaultKeywords();
	} else {
		// Older versions of behat/gherkin ship the keywords file in their root folder.
		$dir = dirname( (string) ( new ReflectionClass( CachedArrayKeywords::class ) )->getFileName() );
		while ( ! file_exists( $dir . '/i18n.php' ) && dirname( $dir ) !== $dir ) {
			$dir = dirname( $dir );
		}
		$keywords = new CachedArrayKeywords( $dir . '/i18n.php' );
	}

	return new Parser( new Lexer( $keywords ) );
}

/**
 * Get the text of a list of steps, including their arguments.
 *
 * @param array<\Behat\Gherkin\Node\StepNode> $steps
 * @return string
 */
function wp_cli_tests_steps_text( array $steps ) {
	$text = '';
	foreach ( $steps as $step ) {
		$text .= $step->getText() . "\n";
		foreach ( $step->getArguments() as $argument ) {
			if ( $argument instanceof PyStringNode ) {
				$text .= $argument->getRaw() . "\n";
			} elseif ( $argument instanceof TableNode ) {
				$text .= $argument->getTableAsString() . "\n";
			}
		}
	}
	return $text;
}

/**
 * Estimate additional cost for expensive operations inside a shell command string.
 *
 * @param string $command
 * @return int
 */
function wp_cli_tests_estimate_command_extra_cost( $command ) {
	$extra = 0;

	if ( preg_match_all( '/\bwp\s+(\S+)\s+generate\b([^\n`;&|]*)/', $command, $matches, PREG_SET_ORDER ) ) {
		foreach ( $matches as $match ) {
			$entity = strtolower( $match[1] );
			if ( preg_match( '/--count(?:=|\s+)(\d+)/', $match[2], $count_match ) ) {
				$count = (int) $count_match[1];
			} else {
				$count = 'site' === $entity ? 10 : 100;
			}
			// Generating users hashes a password per user (bcrypt in WP 6.8+); generating sites creates full table sets.
			if ( 'user' === $entity ) {
				$extra += min( 1500, max( 10, $count * 2 ) );
			} elseif ( 'site' === $entity ) {
				$extra += min( 300, max( 10, $count * 2 ) );
			} elseif ( 'post' === $entity ) {
				$extra += min( 300, max( 5, (int) floor( $count / 5 ) ) );
			} else {
				$extra += min( 300, max( 5, (int) floor( $count / 10 ) ) );
			}
		}
	}

	$extra += 15 * (int) preg_match_all( '/\bwp\s+(?:plugin|theme)\s+install\b/', $command );
	$extra += 10 * (int) preg_match_all( '/\bwp\s+core\s+(?:download|install|multisite-install|install-network|update)\b/', $command );
	$extra += 40 * (int) preg_match_all( '/\b(?:composer\s+(?:require|install|update)|wp\s+package\s+install)\b/', $command );

	return $extra;
}

/**
 * Estimate the relative cost of executing a scenario's steps.
 *
 * Weights actual process spawns and heavy setup operations rather than raw lines, so multi-line
 * STDOUT/file docstrings do not inflate estimates while bulk generation, multisite setup,
 * extension installs, Composer, and Phar builds are weighted appropriately.
 *
 * @param array<\Behat\Gherkin\Node\StepNode> $steps
 * @return int
 */
function wp_cli_tests_estimate_scenario_cost( array $steps ) {
	$cost = 0;

	foreach ( $steps as $step ) {
		$step_text = $step->getText();

		if ( 'these setup commands:' === $step_text ) {
			$rows = 0;
			foreach ( $step->getArguments() as $argument ) {
				if ( $argument instanceof TableNode ) {
					$hash  = $argument->getHash();
					$rows += count( $hash );
					foreach ( $hash as $row ) {
						if ( isset( $row['command'] ) ) {
							$cost += wp_cli_tests_estimate_command_extra_cost( $row['command'] );
						}
					}
				}
			}
			$cost += 3 + $rows;
			continue;
		}

		if ( preg_match( '/^(?:only )?these installed (?:and active )?(?:plugins|themes):$/', $step_text ) ) {
			$extensions = 0;
			foreach ( $step->getArguments() as $argument ) {
				if ( $argument instanceof PyStringNode ) {
					$lines       = array_filter( array_map( 'trim', explode( "\n", $argument->getRaw() ) ) );
					$extensions += count( $lines );
				}
			}
			$cost += 15 * max( 1, $extensions );
			continue;
		}

		if ( 'download:' === $step_text ) {
			$rows = 0;
			foreach ( $step->getArguments() as $argument ) {
				if ( $argument instanceof TableNode ) {
					$rows += count( $argument->getHash() );
				}
			}
			$cost += 5 * max( 1, $rows );
			continue;
		}

		if ( preg_match( '/^I (?:run|try) |^I launch in the background /', $step_text ) ) {
			$cost += 2 + wp_cli_tests_estimate_command_extra_cost( $step_text );
			continue;
		}

		if ( preg_match( '/^a WP multisite\b.*install/', $step_text ) ) {
			$cost += 20;
			continue;
		}

		if ( preg_match( '/^a WP .*install/', $step_text ) ) {
			$cost += 10;
			if ( preg_match( '/^a WP .*install.* with Composer/', $step_text ) ) {
				$cost += 40;
			}
			continue;
		}

		if ( preg_match( '/^a dependency on current wp-cli|^a (?:new|downloaded) Phar/', $step_text ) ) {
			$cost += 40;
			continue;
		}

		if ( preg_match( '/^(?:WP files|wp-config\.php)$/', $step_text ) ) {
			$cost += 3;
			continue;
		}

		if ( 0 === strpos( $step_text, 'a PHP built-in web server' ) ) {
			$cost += 5;
			continue;
		}
	}

	return max( 1, $cost );
}

/**
 * Recursively discover `.feature` files beneath `$features_folder`, skipping vendor/VCS trees.
 *
 * @param string $features_folder Root directory to search.
 * @return array<string> Sorted relative paths to `.feature` files.
 */
function wp_cli_tests_find_feature_files( $features_folder ) {
	$root = rtrim( (string) $features_folder, '/\\' );
	if ( '' === $root || ! is_dir( $root ) ) {
		return [];
	}

	$dir_iterator = new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS );
	$filter       = new \RecursiveCallbackFilterIterator(
		$dir_iterator,
		static function ( \SplFileInfo $current ) {
			if ( $current->isDir() ) {
				if ( $current->isLink() ) {
					return false;
				}
				$name = $current->getFilename();
				return ! in_array( $name, [ '.git', 'vendor', 'node_modules' ], true );
			}
			return $current->isFile() && '.feature' === substr( $current->getFilename(), -8 );
		}
	);

	$files    = [];
	$iterator = new \RecursiveIteratorIterator( $filter );
	foreach ( $iterator as $file ) {
		/** @var \SplFileInfo $file */
		$path = str_replace( '\\', '/', $file->getPathname() );
		if ( 0 === strpos( $path, './' ) ) {
			$path = substr( $path, 2 );
		}
		$files[] = $path;
	}

	sort( $files );

	return $files;
}

/**
 * Collect the scenarios to run, with their expected cost and whether they need the first worker.
 *
 * @param string               $features_folder
 * @param string|array<string> $tags            Behat tag expression(s), without the --tags= prefix.
 * @return array<array{path: string, cost: int, shared: bool}>
 */
function wp_cli_tests_collect_scenarios( $features_folder, $tags ) {
	$parser  = wp_cli_tests_gherkin_parser();
	$filters = [];
	foreach ( is_array( $tags ) ? $tags : [ $tags ] as $expression ) {
		if ( '' !== $expression ) {
			$filters[] = new TagFilter( $expression );
		}
	}
	$scenarios = [];

	// With code coverage, building a Phar of the bundle itself rewrites its Composer autoloader
	// for the duration of the build, which would break the scenarios of the other workers.
	$phar_shared = in_array( (string) getenv( 'WP_CLI_TEST_COVERAGE' ), [ 'true', '1' ], true )
		&& ! file_exists( 'vendor/wp-cli/wp-cli-bundle/utils/make-phar.php' )
		&& file_exists( 'utils/make-phar.php' );

	$files = wp_cli_tests_find_feature_files( $features_folder );

	foreach ( $files as $file ) {
		$feature = $parser->parse( (string) file_get_contents( $file ), (string) realpath( $file ) );

		if ( ! $feature instanceof FeatureNode ) {
			continue;
		}

		$background_steps = $feature->hasBackground() ? $feature->getBackground()->getSteps() : [];
		$background       = wp_cli_tests_steps_text( $background_steps );

		foreach ( $feature->getScenarios() as $scenario ) {
			/** @var ScenarioInterface $scenario */
			foreach ( $filters as $filter ) {
				if ( ! $filter->isScenarioMatch( $feature, $scenario ) ) {
					continue 2;
				}
			}

			$text = $background . wp_cli_tests_steps_text( $scenario->getSteps() );

			if ( $scenario instanceof \Behat\Gherkin\Node\OutlineNode ) {
				$examples = $scenario->getExamples();
				if ( $examples ) {
					$cost = 0;
					foreach ( $examples as $example ) {
						$cost += wp_cli_tests_estimate_scenario_cost( array_merge( $background_steps, $example->getSteps() ) );
					}
				} else {
					$cost = wp_cli_tests_estimate_scenario_cost( array_merge( $background_steps, $scenario->getSteps() ) );
				}
			} else {
				$cost = wp_cli_tests_estimate_scenario_cost( array_merge( $background_steps, $scenario->getSteps() ) );
			}

			$scenarios[] = [
				'path'   => $file . ':' . $scenario->getLine(),
				'cost'   => $cost,
				'shared' => (bool) preg_match( WP_CLI_TESTS_SHARED_RESOURCES, $text )
					|| ( $phar_shared && preg_match( '/^a new Phar/m', $text ) ),
			];
		}
	}

	return $scenarios;
}

/**
 * Distribute the scenarios over the workers, the most expensive first.
 *
 * @param array<array{path: string, cost: int, shared: bool}> $scenarios
 * @param int $workers
 * @return array<int, array<string>> Scenario paths per worker.
 */
function wp_cli_tests_distribute( array $scenarios, $workers ) {
	$shards = array_fill( 0, $workers, [] );
	$load   = array_fill( 0, $workers, 0 );

	foreach ( $scenarios as $scenario ) {
		if ( $scenario['shared'] ) {
			$shards[0][] = $scenario['path'];
			$load[0]    += $scenario['cost'];
		}
	}

	$independent = array_values(
		array_filter(
			$scenarios,
			static function ( $scenario ) {
				return ! $scenario['shared'];
			}
		)
	);

	usort(
		$independent,
		static function ( $a, $b ) {
			return $b['cost'] - $a['cost'];
		}
	);

	foreach ( $independent as $scenario ) {
		$worker              = (int) array_search( min( $load ), $load, true );
		$shards[ $worker ][] = $scenario['path'];
		$load[ $worker ]    += $scenario['cost'];
	}

	return $shards;
}

/**
 * Group scenarios into shared scenarios for worker 0 and adaptive chunks for dynamic work-stealing.
 *
 * Independent scenarios are sorted heaviest-first. The heaviest outliers are isolated into size-1
 * chunks so they start immediately on separate workers; remaining scenarios are grouped using a
 * decaying cost budget (guided self-scheduling) so middle chunks amortize Behat startup overhead
 * while tail chunks stay small enough to bound finish-time skew.
 *
 * @param array<array{path: string, cost: int, shared: bool}> $scenarios
 * @param int                                                 $workers
 * @return array{shared: array<string>, chunks: array<int, array<string>>}
 */
function wp_cli_tests_create_chunks( array $scenarios, $workers ) {
	$shared      = [];
	$independent = [];

	foreach ( $scenarios as $idx => $scenario ) {
		if ( $scenario['shared'] ) {
			$shared[] = $scenario['path'];
		} else {
			$independent[] = [
				'index' => $idx,
				'path'  => $scenario['path'],
				'cost'  => max( 1, (int) $scenario['cost'] ),
			];
		}
	}

	usort(
		$independent,
		static function ( $a, $b ) {
			return ( $b['cost'] - $a['cost'] ) ?: ( $a['index'] - $b['index'] );
		}
	);

	if ( empty( $independent ) ) {
		return [
			'shared' => $shared,
			'chunks' => [],
		];
	}

	if ( $workers <= 1 ) {
		return [
			'shared' => $shared,
			'chunks' => [ array_column( $independent, 'path' ) ],
		];
	}

	if ( count( $independent ) <= $workers ) {
		$chunks = [];
		foreach ( $independent as $item ) {
			$chunks[] = [ $item['path'] ];
		}

		return [
			'shared' => $shared,
			'chunks' => $chunks,
		];
	}

	$total_cost = array_sum( array_column( $independent, 'cost' ) );
	$avg_cost   = $total_cost / count( $independent );
	$head_limit = min( 2 * $workers, count( $independent ) );
	$outlier    = max( 40, (int) ceil( 3 * $avg_cost ) );
	$chunks     = [];
	$i          = 0;

	while ( $i < $head_limit && ( $i < $workers || $independent[ $i ]['cost'] >= $outlier ) ) {
		$chunks[] = [ $independent[ $i ]['path'] ];
		++$i;
	}

	$remaining = array_slice( $independent, $i );
	if ( empty( $remaining ) ) {
		return [
			'shared' => $shared,
			'chunks' => $chunks,
		];
	}

	$remaining_cost = array_sum( array_column( $remaining, 'cost' ) );
	$max_budget     = max( 1, (int) ceil( $remaining_cost / ( 3 * $workers ) ) );
	$tail_cost      = $remaining[ count( $remaining ) - 1 ]['cost'];
	$min_budget     = max( 1, (int) ceil( $remaining_cost / ( 16 * $workers ) ), min( $max_budget, 2 * $tail_cost ) );

	$offset = 0;
	$count  = count( $remaining );

	while ( $offset < $count ) {
		$guided = (int) floor( $remaining_cost / ( 2 * $workers ) );
		$budget = max( $min_budget, min( $max_budget, $guided ) );

		$chunk      = [];
		$chunk_cost = 0;

		while ( $offset < $count ) {
			$item_cost = $remaining[ $offset ]['cost'];
			if ( ! empty( $chunk ) && $chunk_cost + $item_cost > $budget ) {
				break;
			}
			$chunk[]         = $remaining[ $offset ]['path'];
			$chunk_cost     += $item_cost;
			$remaining_cost -= $item_cost;
			++$offset;
		}

		$chunks[] = $chunk;
	}

	return [
		'shared' => $shared,
		'chunks' => $chunks,
	];
}

/**
 * Atomically claim the next chunk index from a shared append-only claim journal.
 *
 * Uses an exclusive flock() and appends one newline-terminated integer per claimed chunk without
 * truncating, so a crash mid-write cannot reset the queue or duplicate earlier claims.
 *
 * @param string $cursor_file  Path to the append-only claim journal file.
 * @param int    $total_chunks Total number of chunks in the queue.
 * @return int|null|false Zero-based chunk index, null when exhausted, or false on queue error.
 */
function wp_cli_tests_claim_next_chunk( $cursor_file, $total_chunks ) {
	if ( $total_chunks <= 0 ) {
		return null;
	}

	// Require the pre-created journal to exist so a deleted journal never restarts claims from 0.
	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Callers inspect the false return value.
	$handle = @fopen( $cursor_file, 'r+' );
	if ( false === $handle ) {
		return false;
	}

	if ( ! flock( $handle, LOCK_EX ) ) {
		fclose( $handle );
		return false;
	}

	if ( ! rewind( $handle ) ) {
		flock( $handle, LOCK_UN );
		fclose( $handle );
		return false;
	}

	$contents = stream_get_contents( $handle );
	if ( false === $contents ) {
		flock( $handle, LOCK_UN );
		fclose( $handle );
		return false;
	}

	// A valid journal is empty or holds newline-terminated sequential integers (0, 1, 2, ...).
	if ( '' !== $contents && "\n" !== substr( $contents, -1 ) ) {
		flock( $handle, LOCK_UN );
		fclose( $handle );
		return false;
	}

	$lines = '' === $contents ? [] : preg_split( '/\r?\n/', $contents );
	if ( false === $lines ) {
		flock( $handle, LOCK_UN );
		fclose( $handle );
		return false;
	}

	$claimed    = 0;
	$last_index = count( $lines ) - 1;
	foreach ( $lines as $index => $line ) {
		if ( '' === $line && $index === $last_index ) {
			continue;
		}
		if ( ! preg_match( '/^\d+$/', $line ) || (int) $line !== $claimed ) {
			flock( $handle, LOCK_UN );
			fclose( $handle );
			return false;
		}
		++$claimed;
	}

	if ( $claimed >= $total_chunks ) {
		flock( $handle, LOCK_UN );
		fclose( $handle );
		return null;
	}

	if ( 0 !== fseek( $handle, 0, SEEK_END ) ) {
		flock( $handle, LOCK_UN );
		fclose( $handle );
		return false;
	}

	$entry   = "{$claimed}\n";
	$written = fwrite( $handle, $entry );
	if ( false === $written || strlen( $entry ) !== $written || ! fflush( $handle ) ) {
		flock( $handle, LOCK_UN );
		fclose( $handle );
		return false;
	}

	flock( $handle, LOCK_UN );
	fclose( $handle );

	return $claimed;
}

/**
 * Extract all --tags expressions from Behat arguments and user arguments.
 *
 * @param array<string> $behat_args Arguments generated by run-behat-tests.
 * @param array<string> $user_args  Arguments supplied by the user.
 * @param bool          $docker     Whether scenarios will execute inside Docker containers.
 * @return array<string>
 */
function wp_cli_tests_extract_tag_expressions( array $behat_args, array $user_args, $docker = false ) {
	$expressions = [];

	foreach ( $behat_args as $arg ) {
		if ( 0 === strpos( $arg, '--tags=' ) ) {
			$tags = substr( $arg, strlen( '--tags=' ) );
			// Containers check for PHP extensions and versions themselves, as theirs can differ from the host's.
			if ( $docker ) {
				$tags = (string) preg_replace( '/(^|&&)~@(require-extension-[A-Za-z0-9_]+|(require|less-than)-php-[0-9.]+)/', '', $tags );
				$tags = trim( $tags, '&' );
			}
			if ( '' !== $tags ) {
				$expressions[] = $tags;
			}
		}
	}

	$expect_tag_value = false;
	foreach ( $user_args as $arg ) {
		if ( $expect_tag_value ) {
			$expect_tag_value = false;
			if ( '' !== $arg ) {
				$expressions[] = $arg;
			}
			continue;
		}
		if ( '--tags' === $arg ) {
			$expect_tag_value = true;
		} elseif ( 0 === strpos( $arg, '--tags=' ) ) {
			$tags = substr( $arg, strlen( '--tags=' ) );
			if ( '' !== $tags ) {
				$expressions[] = $tags;
			}
		}
	}

	return $expressions;
}

/**
 * Determine whether Behat exited non-zero solely because every scenario in a chunk was excluded
 * by an active filter (such as container-side PHP tags in Docker mode, --tag-expression, --role,
 * or suite-configured filters in behat.yml).
 *
 * Matches only the untranslated WrongPathsException message (normalizing console line wrapping)
 * so localized runs (e.g. `--lang=fr`) and `--strict` mode are handled accurately across Behat
 * versions without using `--allow-no-tests` (which suppresses the exception while still exiting 1
 * under `--strict`).
 *
 * @param string      $output        Combined STDOUT/STDERR of a single Behat chunk invocation.
 * @param string|null $scenario_file Optional scenario list file path passed to Behat.
 * @return bool
 */
function wp_cli_tests_is_filtered_empty_chunk( $output, $scenario_file = null ) {
	$normalized = (string) preg_replace( '/\s+/', ' ', $output );
	if ( false === strpos( $normalized, 'No specifications found at path(s) `' ) ) {
		return false;
	}

	if ( null !== $scenario_file && '' !== $scenario_file ) {
		$compact      = (string) preg_replace( '/\s+/', '', $output );
		$compact_file = (string) preg_replace( '/\s+/', '', $scenario_file );
		return false !== strpos( $compact, '`' . $compact_file . '`' );
	}

	return true;
}

/**
 * Write a file completely or abort the runner with a clear error.
 *
 * @param string $path
 * @param string $contents
 */
function wp_cli_tests_write_file_or_exit( $path, $contents ) {
	$written = file_put_contents( $path, $contents );
	if ( false === $written || strlen( $contents ) !== $written ) {
		fwrite( STDERR, "Error: Could not write {$path}.\n" );
		exit( 1 );
	}
}

/**
 * Recursively remove a temporary run directory (best effort).
 *
 * @param string $dir
 */
function wp_cli_tests_remove_dir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	$items = scandir( $dir );
	if ( is_array( $items ) ) {
		foreach ( array_diff( $items, [ '.', '..' ] ) as $item ) {
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				wp_cli_tests_remove_dir( $path );
			} else {
				// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup.
				@unlink( $path );
			}
		}
	}

	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort cleanup.
	@rmdir( $dir );
}

/**
 * Extract failed scenario paths from Behat output.
 *
 * @param string $output
 * @return array<string>
 */
function wp_cli_tests_extract_failed_scenarios( $output ) {
	// Behat numbers the failed scenarios and examples, followed by their path and line.
	// Older versions list them below a "Failed scenarios" heading instead.
	if ( preg_match_all( '/^\d+ [^#\n]*#\s*(\S+:\d+)\s*$/m', $output, $matches ) ) {
		return $matches[1];
	}

	if ( preg_match( '/--- Failed scenarios:\s*\r?\n((?:[ \t]+\S+:\d+.*\r?\n?)+)/', $output, $matches ) ) {
		$lines = preg_split( '/\r?\n/', trim( $matches[1] ) );
		if ( is_array( $lines ) ) {
			return (array) preg_replace( '/^\s*(\S+:\d+).*$/', '$1', $lines );
		}
	}

	return [];
}

/**
 * Run a single chunk of scenarios inside a worker process.
 *
 * @param array<string> $command_prefix    Command and arguments before the scenario list file.
 * @param string        $scenario_file     Path to the chunk's .scenarios file.
 * @param string        $coverage_id       Unique WP_CLI_TEST_COVERAGE_ID for this chunk.
 * @param string        $chunk_output_file Temporary file for capturing this chunk's output.
 * @param string|null   $worker_tmp        Optional. Worker-specific temporary directory for `-d sys_temp_dir`.
 * @return array{exit_code: int, output: string}
 */
function wp_cli_tests_run_worker_chunk( array $command_prefix, $scenario_file, $coverage_id, $chunk_output_file, $worker_tmp = null ) {
	if ( isset( $command_prefix[0], $command_prefix[1] ) && PHP_BINARY === $command_prefix[0] && 'vendor/bin/behat' === $command_prefix[1] ) {
		$command = wp_cli_tests_behat_command( array_merge( array_slice( $command_prefix, 2 ), [ $scenario_file ] ), $worker_tmp );
	} else {
		$command_args = array_merge( $command_prefix, [ $scenario_file ] );
		$command      = version_compare( PHP_VERSION, '7.4', '>=' )
			? $command_args
			: wp_cli_tests_proc_open_command( implode( ' ', array_map( 'escapeshellarg', $command_args ) ) );
	}

	$env = getenv();
	if ( '' !== $coverage_id ) {
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			foreach ( array_keys( $env ) as $key ) {
				if ( 'WP_CLI_TEST_COVERAGE_ID' === strtoupper( (string) $key ) ) {
					unset( $env[ $key ] );
				}
			}
		}
		$env['WP_CLI_TEST_COVERAGE_ID'] = $coverage_id;
	}

	$log_handle = fopen( $chunk_output_file, 'wb' );
	if ( false === $log_handle ) {
		return [
			'exit_code' => 1,
			'output'    => '',
		];
	}

	$proc = proc_open(
		$command,
		[
			0 => [ 'file', wp_cli_tests_null_device(), 'r' ],
			1 => $log_handle,
			2 => $log_handle,
		],
		$pipes,
		null,
		$env
	);
	fclose( $log_handle );

	if ( ! is_resource( $proc ) ) {
		return [
			'exit_code' => 1,
			'output'    => '',
		];
	}

	$exit_code = proc_close( $proc );
	$output    = is_file( $chunk_output_file ) ? (string) file_get_contents( $chunk_output_file ) : '';
	if ( is_file( $chunk_output_file ) ) {
		unlink( $chunk_output_file );
	}

	return [
		'exit_code' => wp_cli_tests_normalize_exit_code( $exit_code ),
		'output'    => $output,
	];
}

/**
 * Worker loop: run any shared scenarios assigned to worker 0, then dynamically claim and execute
 * chunks from the shared flock()-coordinated queue until exhausted.
 *
 * Runs identically on the host and inside a persistent Docker worker container.
 *
 * @param string $config_file  Path to queue-config.json.
 * @param int    $worker_index Zero-based worker index.
 * @return int Highest exit code across all chunks run by this worker.
 */
function wp_cli_tests_run_worker( $config_file, $worker_index ) {
	$config = json_decode( (string) file_get_contents( $config_file ), true );
	if ( ! is_array( $config ) ) {
		fwrite( STDERR, "Error: Could not read worker queue configuration {$config_file}.\n" );
		return 1;
	}

	$base_dir           = isset( $config['base_dir'] ) ? (string) $config['base_dir'] : '';
	$run_dir            = isset( $config['run_dir'] ) ? (string) $config['run_dir'] : $base_dir;
	$cursor_file        = (string) $config['cursor_file'];
	$chunks             = isset( $config['chunks'] ) && is_array( $config['chunks'] ) ? $config['chunks'] : [];
	$shared_file        = isset( $config['shared_file'] ) && is_string( $config['shared_file'] ) ? $config['shared_file'] : null;
	$command_prefix     = isset( $config['command_prefix'] ) && is_array( $config['command_prefix'] ) ? $config['command_prefix'] : [];
	$coverage_prefix    = isset( $config['coverage_prefix'] ) ? (string) $config['coverage_prefix'] : '';
	$allow_empty_chunks = ! empty( $config['allow_empty_chunks'] );
	$worker_tmp         = ( ! empty( $config['isolate_worker_tmp'] ) && $worker_index > 0 && '' !== $base_dir )
		? rtrim( $base_dir, '/\\' ) . DIRECTORY_SEPARATOR . "worker-{$worker_index}"
		: null;

	$state_file        = rtrim( $run_dir, '/\\' ) . DIRECTORY_SEPARATOR . "worker-{$worker_index}.state.json";
	$chunk_output_file = rtrim( $run_dir, '/\\' ) . DIRECTORY_SEPARATOR . "worker-{$worker_index}-chunk.out";

	$exit_code       = 0;
	$chunks_run      = 0;
	$executed_chunks = 0;
	$empty_chunks    = 0;
	$ran_paths       = [];
	$failed_paths    = [];

	$write_state = static function () use ( $state_file, &$chunks_run, &$executed_chunks, &$empty_chunks, &$ran_paths, &$failed_paths ) {
		file_put_contents(
			$state_file,
			(string) json_encode(
				[
					'scenarios'       => count( $ran_paths ),
					'chunks'          => $chunks_run,
					'executed_chunks' => $executed_chunks,
					'empty_chunks'    => $empty_chunks,
					'ran'             => $ran_paths,
					'failed'          => array_values( array_unique( $failed_paths ) ),
				]
			)
		);
	};

	$run_scenario_file = static function (
		$scenario_file,
		$chunk_suffix
	) use (
		$command_prefix,
		$coverage_prefix,
		$allow_empty_chunks,
		$worker_index,
		$worker_tmp,
		$chunk_output_file,
		&$exit_code,
		&$chunks_run,
		&$executed_chunks,
		&$empty_chunks,
		&$ran_paths,
		&$failed_paths,
		$write_state
	) {
		$raw_paths = preg_split( '/\r?\n/', (string) file_get_contents( $scenario_file ) );
		$paths     = is_array( $raw_paths ) ? array_values( array_filter( $raw_paths ) ) : [];
		if ( empty( $paths ) ) {
			return;
		}

		$coverage_id = "{$coverage_prefix}worker-{$worker_index}-{$chunk_suffix}";
		$result      = wp_cli_tests_run_worker_chunk( $command_prefix, $scenario_file, $coverage_id, $chunk_output_file, $worker_tmp );
		$chunk_code  = $result['exit_code'];

		if ( 0 !== $chunk_code && $allow_empty_chunks && wp_cli_tests_is_filtered_empty_chunk( $result['output'], $scenario_file ) ) {
			$chunk_code = 0;
			++$empty_chunks;
		} else {
			++$executed_chunks;
			if ( $chunks_run > 0 && '' !== $result['output'] ) {
				echo "\n";
			}
			if ( '' !== $result['output'] ) {
				echo rtrim( $result['output'] ) . "\n";
			}
		}

		++$chunks_run;
		$ran_paths = array_merge( $ran_paths, $paths );
		$exit_code = max( $exit_code, $chunk_code );

		if ( 0 !== $chunk_code ) {
			$found_failures = wp_cli_tests_extract_failed_scenarios( $result['output'] );
			if ( $found_failures ) {
				$failed_paths = array_merge( $failed_paths, $found_failures );
			} else {
				// Without a parsed failure list, rerun every scenario from this chunk.
				$failed_paths = array_merge( $failed_paths, $paths );
			}
		}

		$write_state();
	};

	if ( 0 === $worker_index && null !== $shared_file ) {
		if ( ! is_file( $shared_file ) ) {
			fwrite( STDERR, "Error: Worker {$worker_index} could not find shared scenario list {$shared_file}.\n" );
			$exit_code = max( $exit_code, 1 );
			$write_state();
		} else {
			$run_scenario_file( $shared_file, 'shared' );
		}
	}

	$total_chunks = count( $chunks );
	while ( true ) {
		$chunk_id = wp_cli_tests_claim_next_chunk( $cursor_file, $total_chunks );
		if ( null === $chunk_id ) {
			break;
		}
		if ( false === $chunk_id ) {
			fwrite( STDERR, "Error: Worker {$worker_index} failed to claim the next chunk from {$cursor_file}.\n" );
			$exit_code = max( $exit_code, 1 );
			$write_state();
			break;
		}
		if ( ! isset( $chunks[ $chunk_id ] ) || ! is_file( $chunks[ $chunk_id ] ) ) {
			fwrite( STDERR, "Error: Worker {$worker_index} claimed missing chunk {$chunk_id}.\n" );
			$exit_code = max( $exit_code, 1 );
			$write_state();
			continue;
		}
		$run_scenario_file( $chunks[ $chunk_id ], "c{$chunk_id}" );
	}

	if ( 0 === $chunks_run ) {
		$write_state();
	}

	return $exit_code;
}

/**
 * Get the share of the scenarios to run, as set through WP_CLI_TEST_SHARD to "<index>/<total>".
 *
 * @return array{int, int}|null One-based index and total number of shards, or null to run all of them.
 */
function wp_cli_tests_shard() {
	$value = trim( (string) getenv( 'WP_CLI_TEST_SHARD' ) );

	if ( '' === $value ) {
		return null;
	}

	if ( ! preg_match( '#^(\d+)/(\d+)$#', $value, $matches ) || (int) $matches[1] < 1 || (int) $matches[1] > (int) $matches[2] ) {
		fwrite( STDERR, "Warning: WP_CLI_TEST_SHARD is not of the form <index>/<total>, like 2/3, running all scenarios.\n" );
		return null;
	}

	return [ (int) $matches[1], (int) $matches[2] ];
}

/**
 * Pick one shard of the scenarios, out of a cost-balanced distribution over all shards.
 *
 * Scenarios that rely on shared resources are spread over the shards as well, as every shard runs
 * on a machine of its own. The distribution only depends on the scenarios, so every shard computes
 * the same one and together they run every scenario exactly once.
 *
 * @param array<array{path: string, cost: int, shared: bool}> $scenarios
 * @param int $index One-based.
 * @param int $total
 * @return array<array{path: string, cost: int, shared: bool}>
 */
function wp_cli_tests_pick_shard( array $scenarios, $index, $total ) {
	$order = array_keys( $scenarios );

	usort(
		$order,
		static function ( $a, $b ) use ( $scenarios ) {
			return ( $scenarios[ $b ]['cost'] - $scenarios[ $a ]['cost'] ) ?: ( $a - $b );
		}
	);

	$load   = array_fill( 0, $total, 0 );
	$picked = [];

	foreach ( $order as $key ) {
		$shard           = (int) array_search( min( $load ), $load, true );
		$load[ $shard ] += $scenarios[ $key ]['cost'];
		if ( $shard === $index - 1 ) {
			$picked[ $key ] = $scenarios[ $key ];
		}
	}

	ksort( $picked );

	return array_values( $picked );
}

/**
 * Get the Docker image of the database server the tests run against on the host, so that the
 * containers test against the same type and version of database server.
 *
 * @return string|null Image name, or null if the server could not be identified.
 */
function wp_cli_tests_docker_db_image() {
	$image = getenv( 'WP_CLI_TEST_DOCKER_DB' );
	if ( is_string( $image ) && '' !== $image ) {
		return $image;
	}

	$host  = getenv( 'WP_CLI_TEST_DBHOST' ) ?: 'localhost';
	$parts = explode( ':', $host );
	$args  = '-h' . escapeshellarg( $parts[0] );
	if ( isset( $parts[1] ) ) {
		$args .= is_numeric( $parts[1] ) ? ' --port=' . escapeshellarg( $parts[1] ) . ' --protocol=tcp' : ' --socket=' . escapeshellarg( $parts[1] );
	}
	$pass  = getenv( 'WP_CLI_TEST_DBROOTPASS' );
	$args .= ' -u' . escapeshellarg( getenv( 'WP_CLI_TEST_DBROOTUSER' ) ?: 'root' ) . ( false !== $pass && '' !== $pass ? ' -p' . escapeshellarg( $pass ) : '' );

	foreach ( [ 'mysql', 'mariadb' ] as $client ) {
		$version = (string) exec( "{$client} {$args} --skip-column-names -e 'SELECT VERSION()' 2>/dev/null" );
		if ( preg_match( '/^(\d+\.\d+)/', $version, $matches ) ) {
			return ( false !== stripos( $version, 'mariadb' ) ? 'mariadb:' : 'mysql:' ) . $matches[1];
		}
	}

	return null;
}

/**
 * Get the extra options a database server image needs to accept the test user's password.
 *
 * @param string $image
 * @return string
 */
function wp_cli_tests_docker_db_options( $image ) {
	// Throwaway databases do not need to wait for their writes to reach the disk.
	$options = '--innodb-flush-log-at-trx-commit=0 --sync-binlog=0';

	if ( preg_match( '/^mysql:(\d+)\.(\d+)/', $image, $matches ) && (int) $matches[1] >= 8 ) {
		$options .= version_compare( "{$matches[1]}.{$matches[2]}", '8.4', '>=' )
			? ' --mysql-native-password=ON --authentication-policy=mysql_native_password'
			: ' --default-authentication-plugin=mysql_native_password';
	}

	return $options;
}

/**
 * Get the PHP version the workers run, which is the host's unless WP_CLI_TEST_DOCKER_PHP sets another one.
 *
 * @return string Major and minor version.
 */
function wp_cli_tests_docker_php_version() {
	$host    = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
	$version = getenv( 'WP_CLI_TEST_DOCKER_PHP' );

	if ( ! is_string( $version ) || '' === $version ) {
		return $host;
	}

	if ( ! preg_match( '/^\d+\.\d+$/', $version ) ) {
		fwrite( STDERR, "Warning: WP_CLI_TEST_DOCKER_PHP is not a PHP version like 7.4, running PHP {$host} in the containers.\n" );
		return $host;
	}

	return $version;
}

/**
 * Hash the files in the Docker build context so that any change to the image definition
 * produces a distinct tag.
 *
 * @param string|null $docker_dir Directory holding the Docker build context. Defaults to utils/docker.
 * @return string First 12 hex characters of the SHA-256 hash.
 */
function wp_cli_tests_docker_context_hash( $docker_dir = null ) {
	$dir = null !== $docker_dir ? $docker_dir : __DIR__ . '/docker';
	$dir = rtrim( $dir, '/\\' );

	$files = [];
	if ( is_dir( $dir ) ) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $item ) {
			/** @var SplFileInfo $item */
			if ( ! $item->isFile() ) {
				continue;
			}
			$path     = $item->getPathname();
			$relative = str_replace( '\\', '/', substr( $path, strlen( $dir ) + 1 ) );
			$files[]  = $relative;
		}
	}

	sort( $files, SORT_STRING );

	$context = hash_init( 'sha256' );
	foreach ( $files as $relative ) {
		$file_hash = (string) hash_file( 'sha256', $dir . '/' . $relative );
		hash_update( $context, $relative . "\0" . $file_hash . "\n" );
	}

	return substr( hash_final( $context ), 0, 12 );
}

/**
 * Get the image repository prefix for prebuilt Docker worker images.
 *
 * Set WP_CLI_TEST_DOCKER_IMAGE_PREFIX to override the default repository, or to an empty
 * string to disable pulling prebuilt images and build locally instead.
 *
 * @return string Repository prefix, or an empty string when remote pulls are disabled.
 */
function wp_cli_tests_docker_image_prefix() {
	$prefix = getenv( 'WP_CLI_TEST_DOCKER_IMAGE_PREFIX' );
	if ( false === $prefix ) {
		return WP_CLI_TESTS_DOCKER_IMAGE_PREFIX;
	}

	return rtrim( trim( $prefix ), '/' );
}

/**
 * Get the local and remote Docker image tags for a PHP version and Docker build context.
 *
 * @param string      $version    PHP version.
 * @param string|null $docker_dir Directory holding the Docker build context. Defaults to utils/docker.
 * @return array{local: string, remote: string|null}
 */
function wp_cli_tests_docker_php_image_tags( $version, $docker_dir = null ) {
	$hash   = wp_cli_tests_docker_context_hash( $docker_dir );
	$tag    = "{$version}-{$hash}";
	$prefix = wp_cli_tests_docker_image_prefix();

	return [
		'local'  => "wp-cli-tests-php:{$tag}",
		'remote' => '' !== $prefix ? "{$prefix}:{$tag}" : null,
	];
}

/**
 * Get the OCI architecture reported by the local Docker daemon (for example `amd64` or `arm64`).
 *
 * @return string|null Architecture identifier, or null when unavailable.
 */
function wp_cli_tests_docker_server_arch() {
	$output = [];
	exec( "docker version --format '{{.Server.Arch}}' 2>/dev/null", $output, $code );
	if ( 0 !== $code || empty( $output ) ) {
		return null;
	}

	$arch = trim( (string) $output[0] );
	return '' !== $arch && 1 === preg_match( '/^[a-z0-9_.-]+$/i', $arch ) ? $arch : null;
}

/**
 * Check whether an image exists locally and matches the Docker daemon's architecture.
 *
 * @param string      $image       Docker image reference.
 * @param string|null $server_arch Expected OCI architecture, or null to skip architecture check.
 * @return bool
 */
function wp_cli_tests_docker_image_matches_arch( $image, $server_arch ) {
	$inspect_output = [];
	exec( "docker image inspect --format '{{.Architecture}}' " . escapeshellarg( $image ) . ' 2>/dev/null', $inspect_output, $inspect_code );
	if ( 0 !== $inspect_code ) {
		return false;
	}

	if ( null === $server_arch ) {
		return true;
	}

	$image_arch = isset( $inspect_output[0] ) ? trim( (string) $inspect_output[0] ) : '';
	return '' === $image_arch || $image_arch === $server_arch;
}

/**
 * Get the image the workers run in, pulling a prebuilt one when available and building locally otherwise.
 *
 * @param string      $version    PHP version.
 * @param string|null $docker_dir Directory holding the Docker build context. Defaults to utils/docker.
 * @return string|null Image name, or null if it could not be pulled or built.
 */
function wp_cli_tests_docker_php_image( $version, $docker_dir = null ) {
	$dir         = null !== $docker_dir ? $docker_dir : __DIR__ . '/docker';
	$tags        = wp_cli_tests_docker_php_image_tags( $version, $dir );
	$server_arch = wp_cli_tests_docker_server_arch();

	$candidates = [ $tags['local'] ];
	if ( null !== $tags['remote'] ) {
		$candidates[] = $tags['remote'];
	}

	foreach ( $candidates as $candidate ) {
		if ( wp_cli_tests_docker_image_matches_arch( $candidate, $server_arch ) ) {
			return $candidate;
		}
	}

	if ( null !== $tags['remote'] ) {
		$platform_arg = null !== $server_arch ? ' --platform ' . escapeshellarg( "linux/{$server_arch}" ) : '';
		$pull_output  = [];
		exec( 'docker pull -q' . $platform_arg . ' ' . escapeshellarg( $tags['remote'] ) . ' > /dev/null 2>&1', $pull_output, $pull_code );
		if ( 0 === $pull_code && wp_cli_tests_docker_image_matches_arch( $tags['remote'], $server_arch ) ) {
			return $tags['remote'];
		}
	}

	$build_output = [];
	exec( 'docker build -q -t ' . escapeshellarg( $tags['local'] ) . ' --build-arg ' . escapeshellarg( "PHP_VERSION={$version}" ) . ' ' . escapeshellarg( $dir ) . ' 2>&1', $build_output, $exit_code );

	if ( 0 !== $exit_code ) {
		fwrite( STDERR, "Warning: Could not build the Docker image for PHP {$version}:\n" . implode( "\n", array_slice( $build_output, -5 ) ) . "\n" );
		return null;
	}

	return $tags['local'];
}

/**
 * Install the project's Composer dependencies for another PHP version than the host's, as the
 * versions installed for the host can require a newer PHP version or not support an older one.
 *
 * The dependencies are resolved the way CI does without a lock file, and refreshed once a day.
 *
 * @param string $php_image Image of the PHP version to install them for.
 * @param string $version   PHP version.
 * @return string|null Vendor directory, or null if the dependencies could not be installed.
 */
function wp_cli_tests_docker_vendor( $php_image, $version ) {
	$cwd  = (string) getcwd();
	$json = (string) file_get_contents( $cwd . '/composer.json' );
	$dir  = sys_get_temp_dir() . "/wp-cli-test-docker-vendor-{$version}-" . substr( md5( $cwd . "\n" . $json ), 0, 12 );

	// Installed dependencies can be linked to local checkouts, as in wp-cli/wp-cli-dev,
	// which a separate installation cannot use.
	$linked = glob( $cwd . '/vendor/*/*', GLOB_ONLYDIR ) ?: [];
	$linked = array_filter( $linked, 'is_link' );
	if ( $linked ) {
		fwrite( STDERR, "Warning: The containers running PHP {$version} use the published versions of the dependencies instead of the local checkouts they are linked to, for example " . substr( reset( $linked ), strlen( $cwd ) + 1 ) . ".\n" );
	}

	$marker = "{$dir}/installed";
	if ( file_exists( $marker ) && filemtime( $marker ) > time() - 86400 ) {
		return "{$dir}/vendor";
	}

	if ( ! is_dir( "{$dir}/vendor" ) ) {
		mkdir( "{$dir}/vendor", 0777, true );
	}
	file_put_contents( "{$dir}/composer.json", $json );

	$cache = getenv( 'COMPOSER_CACHE_DIR' ) ?: ( getenv( 'HOME' ) . '/.cache/composer' );

	fwrite( STDERR, "Installing the Composer dependencies for PHP {$version}...\n" );

	// The project is read-only, and Composer writes its lock file next to the copy of composer.json.
	$command = 'docker run --rm'
		. ' -u ' . escapeshellarg( getmyuid() . ':' . getmygid() )
		. ' -v ' . escapeshellarg( "{$cwd}:{$cwd}:ro" )
		. ' -v ' . escapeshellarg( "{$dir}:/wp-cli-tests-vendor" )
		. ' -v ' . escapeshellarg( "{$dir}/vendor:{$cwd}/vendor" )
		. ( is_dir( $cache ) ? ' -v ' . escapeshellarg( "{$cache}:/tmp/composer-cache" ) . ' -e COMPOSER_CACHE_DIR=/tmp/composer-cache' : '' )
		. ' -e HOME=/tmp -e COMPOSER=/wp-cli-tests-vendor/composer.json'
		. ' -w ' . escapeshellarg( $cwd )
		. ' ' . escapeshellarg( $php_image )
		. ' composer update --no-interaction --no-progress 2>&1';

	exec( $command, $output, $exit_code );

	if ( 0 !== $exit_code ) {
		fwrite( STDERR, "Warning: Could not install the Composer dependencies for PHP {$version}:\n" . implode( "\n", array_slice( $output, -5 ) ) . "\n" );
		return null;
	}

	touch( $marker );

	return "{$dir}/vendor";
}

/**
 * Get the directories a container needs to see at their usual paths.
 *
 * @param string      $base_dir
 * @param string|null $vendor Dependencies installed for the PHP version of the containers, if not the host's.
 * @return array<int|string, string> Paths to mount at the same path, and read-only sources keyed by source path.
 */
function wp_cli_tests_docker_mounts( $base_dir, $vendor = null ) {
	$cwd    = (string) getcwd();
	$mounts = [ $cwd, $base_dir ];

	// Dependencies can be symlinked from outside the project, as in wp-cli/wp-cli-dev,
	// in which case the closest directory holding both has to be visible.
	foreach ( null === $vendor ? [ $cwd . '/vendor/autoload.php' ] : [] as $path ) {
		$real = realpath( $path );
		if ( false === $real || 0 === strpos( $real . '/', $cwd . '/' ) ) {
			continue;
		}
		$common = $cwd;
		while ( 0 !== strpos( $real . '/', rtrim( $common, '/' ) . '/' ) && dirname( $common ) !== $common ) {
			$common = dirname( $common );
		}
		$mounts[] = '/' === $common ? dirname( $real ) : $common;
	}

	$mounts = array_values( array_unique( $mounts ) );

	if ( null !== $vendor ) {
		$mounts[ $vendor ] = $cwd . '/vendor';
	}

	// Download WordPress once for all containers, which only ever copy from it.
	$version = getenv( 'WP_VERSION' );
	if ( $version && ! getenv( 'WP_CLI_TEST_CORE_ZIP' ) ) {
		$cache = sys_get_temp_dir() . '/wp-cli-test-core-download-cache-' . $version;
		if ( ! is_readable( $cache . '/wp-includes/version.php' ) ) {
			exec( 'vendor/bin/wp core download --force --path=' . escapeshellarg( $cache ) . ' --version=' . escapeshellarg( $version ) . ' > /dev/null 2>&1' );
		}
		if ( is_readable( $cache . '/wp-includes/version.php' ) ) {
			$mounts[ $cache ] = '/tmp/wp-cli-test-core-download-cache-' . $version;
		}
	}

	// Give the containers the PHP settings of the host for how errors are reported, as test
	// outcomes depend on them. WP-CLI, for example, only reports deprecations while testing
	// when error_reporting is exactly E_ALL, which a missing php.ini leads to, but not -1.
	// They take the place of the php.ini, as on the host, so that a process started with a
	// configuration file of its own, such as `php -c` by `wp server --config`, does not get them.
	$settings = [];
	foreach ( [ 'error_reporting', 'display_errors', 'display_startup_errors', 'log_errors', 'html_errors', 'zend.assertions', 'memory_limit', 'date.timezone' ] as $name ) {
		$value = ini_get( $name );
		// An empty value is a setting that is switched off, which has to be carried over as well.
		if ( false !== $value ) {
			$settings[] = $name . ' = ' . ( is_numeric( $value ) ? $value : '"' . addcslashes( $value, '"\\' ) . '"' );
		}
	}
	$ini = "{$base_dir}/php-host.ini";
	file_put_contents( $ini, implode( "\n", $settings ) . "\n" );
	$mounts[ $ini ] = '/usr/local/etc/php/php.ini';

	return $mounts;
}

/**
 * Get the label value that marks the Docker containers of this run, by host and process.
 *
 * @return string
 */
function wp_cli_tests_docker_owner() {
	return php_uname( 'n' ) . ':' . getmypid();
}

/**
 * Get whether a process still runs.
 *
 * @param int $pid
 * @return bool|null Null if that cannot be told.
 */
function wp_cli_tests_process_exists( $pid ) {
	if ( function_exists( 'posix_kill' ) ) {
		// A process of another user cannot be signalled, but exists.
		return posix_kill( $pid, 0 ) || ( function_exists( 'posix_get_last_error' ) && 1 === posix_get_last_error() );
	}

	if ( is_dir( '/proc/self' ) ) {
		return is_dir( "/proc/{$pid}" );
	}

	return null;
}

/**
 * Remove the containers that earlier runs on this host left behind, such as when they were killed.
 *
 * Only containers labelled by a run whose process is gone are removed, so runs that are still
 * going keep theirs, as do containers this script did not start.
 */
function wp_cli_tests_docker_remove_abandoned() {
	exec( 'docker ps -a --filter label=wp-cli-tests.owner --format ' . escapeshellarg( '{{.ID}} {{.Label "wp-cli-tests.owner"}}' ) . ' 2>/dev/null', $lines, $exit_code );
	if ( 0 !== $exit_code ) {
		return;
	}

	$host      = php_uname( 'n' );
	$abandoned = [];
	foreach ( $lines as $line ) {
		$parts = explode( ' ', trim( $line ), 2 );
		if ( 2 !== count( $parts ) || ! preg_match( '/^(.+):(\d+)$/', $parts[1], $matches ) || $host !== $matches[1] || getmypid() === (int) $matches[2] ) {
			continue;
		}

		if ( false === wp_cli_tests_process_exists( (int) $matches[2] ) ) {
			$abandoned[] = $parts[0];
		}
	}

	if ( $abandoned ) {
		exec( 'docker rm -f ' . implode( ' ', array_map( 'escapeshellarg', $abandoned ) ) . ' > /dev/null 2>&1' );
		fwrite( STDERR, sprintf( "Removed %d Docker containers that earlier runs left behind.\n", count( $abandoned ) ) );
	}
}

/**
 * Start the containers of a worker and get the command that runs its scenarios.
 *
 * @param string                                                      $name          Name prefix of the worker's containers.
 * @param string                                                      $php_image
 * @param string|null                                                 $db_image      Null when running on SQLite.
 * @param array<int|string, string>                                   $mounts
 * @param array<string>                                               $user_args
 * @param string|null                                                 $scenario_list File listing the worker's scenarios, or null to run those the arguments select.
 * @param array{runner: string, config: string, index: int}|null      $worker_queue  Dynamic work-stealing worker configuration, or null for a single run.
 * @return string
 */
function wp_cli_tests_docker_worker_command( $name, $php_image, $db_image, array $mounts, array $user_args, $scenario_list, $worker_queue = null ) {
	$network = '';
	$label   = ' --label ' . escapeshellarg( 'wp-cli-tests.owner=' . wp_cli_tests_docker_owner() );

	$env = [
		'HOME'                   => '/tmp/home',
		'WP_CLI_TEST_DBHOST'     => '127.0.0.1:3306',
		'WP_CLI_TEST_DBROOTUSER' => 'root',
		'WP_CLI_TEST_DBROOTPASS' => 'root',
	];

	if ( null !== $db_image ) {
		// The server's socket is shared with the worker through a directory of the host that both mount,
		// so that scenarios can connect through the socket as well as over TCP.
		$socket_dir = sys_get_temp_dir() . "/{$name}-mysqld";
		// The server takes the directory over, so it is left as it is when it is there from an earlier run.
		if ( ! is_dir( $socket_dir ) ) {
			mkdir( $socket_dir, 0777, true );
			chmod( $socket_dir, 0777 );
		}
		$socket = WP_CLI_TESTS_DOCKER_SOCKET_DIR . '/mysqld.sock';

		exec(
			'docker run -d --rm --name ' . escapeshellarg( "{$name}-db" ) . $label
			. ' --tmpfs /var/lib/mysql'
			. ' -v ' . escapeshellarg( $socket_dir . ':' . WP_CLI_TESTS_DOCKER_SOCKET_DIR )
			. ' -e MYSQL_ROOT_PASSWORD=root -e MYSQL_USER=wp_cli_test -e MYSQL_PASSWORD=password1'
			. ' ' . escapeshellarg( $db_image ) . ' ' . wp_cli_tests_docker_db_options( $db_image )
			. ' --socket=' . escapeshellarg( $socket ) . ' 2>&1'
		);
		// Share the database container's network, so the server is at 127.0.0.1 and nothing else is.
		$network = ' --network ' . escapeshellarg( "container:{$name}-db" );

		// The settings the GitHub Actions workflows pass for the server of the runner, adapted to the container's.
		$env['MYSQL_HOST']           = '127.0.0.1';
		$env['MYSQL_TCP_PORT']       = '3306';
		$env['WP_CLI_TEST_DBSOCKET'] = $socket;
	}

	foreach ( getenv() as $key => $value ) {
		if ( preg_match( '/^(WP_VERSION|NO_COLOR|CI|GITHUB_TOKEN|WP_CLI_TEST_(DBTYPE|OBJECT_CACHE|CORE_ZIP|COPY_CORE|QUIET|LOG_RUN_TIMES|PHP_TUNING|WP_VERSION_CACHE_TTL)|WP_CLI_TRUST_PROJECT_CONFIG)$/', $key ) ) {
			$env[ $key ] = $value;
		}
	}

	$command = 'docker run --rm --name ' . escapeshellarg( $name ) . $label . $network
		. ' --tmpfs /tmp:exec,mode=1777'
		. ' -u ' . escapeshellarg( getmyuid() . ':' . getmygid() )
		. ' -w ' . escapeshellarg( (string) getcwd() );

	foreach ( $mounts as $source => $target ) {
		if ( is_int( $source ) ) {
			$command .= ' -v ' . escapeshellarg( "{$target}:{$target}" );
		} else {
			$command .= ' -v ' . escapeshellarg( "{$source}:{$target}:ro" );
		}
	}

	if ( null !== $db_image ) {
		$command .= ' -v ' . escapeshellarg( sys_get_temp_dir() . "/{$name}-mysqld:" . WP_CLI_TESTS_DOCKER_SOCKET_DIR );
	}

	foreach ( $env as $key => $value ) {
		$command .= ' -e ' . escapeshellarg( "{$key}={$value}" );
	}

	// This package's own scripts are not linked into vendor/bin when it is the project under test.
	$bin = is_file( getcwd() . '/vendor/bin/run-behat-tests' ) ? 'vendor/bin' : 'bin';

	if ( null !== $worker_queue ) {
		$run_cmd = 'php ' . escapeshellarg( $worker_queue['runner'] )
			. ' --worker ' . escapeshellarg( $worker_queue['config'] )
			. ' ' . escapeshellarg( (string) $worker_queue['index'] );
	} else {
		$run_cmd = "{$bin}/run-behat-tests " . implode( ' ', array_map( 'escapeshellarg', array_merge( $user_args, null === $scenario_list ? [] : [ $scenario_list ] ) ) );
	}

	$inner = 'mkdir -p "$HOME"'
		// Wait for the database server, which takes a few seconds to start, before preparing it.
		. ( null !== $db_image ? ' && for i in $(seq 1 60); do mysql -h127.0.0.1 -P3306 --protocol=tcp -uroot -proot -e "SELECT 1" > /dev/null 2>&1 && break; sleep 1; done && ' . $bin . '/install-package-tests > /dev/null' : '' )
		. ' && ' . $run_cmd;

	return $command . ' ' . escapeshellarg( $php_image ) . ' sh -c ' . escapeshellarg( $inner );
}

/**
 * Main entry point for the parallel Behat runner.
 *
 * @param array<string> $argv Command-line arguments.
 */
function wp_cli_tests_behat_parallel_main( array $argv ) {
	if ( isset( $argv[1] ) && '--worker' === $argv[1] ) {
		if ( ! isset( $argv[2], $argv[3] ) ) {
			fwrite( STDERR, "Usage: php behat-parallel.php --worker <config-file> <worker-index>\n" );
			exit( 1 );
		}

		exit( wp_cli_tests_run_worker( $argv[2], (int) $argv[3] ) );
	}

	$args = array_slice( $argv, 1 );

	$workers = (int) array_shift( $args );

	$separator  = array_search( '--', $args, true );
	$behat_args = false === $separator ? $args : array_slice( $args, 0, $separator );
	$user_args  = false === $separator ? [] : array_slice( $args, $separator + 1 );
	$all_args   = array_merge( $behat_args, $user_args );

	// Run every worker in its own throwaway containers, see run-behat-tests.
	$docker = '' !== wp_cli_tests_docker_mode();
	if ( $docker && DIRECTORY_SEPARATOR === '\\' ) {
		wp_cli_tests_without_docker( 'The scenarios cannot run in Docker containers on Windows.' );
		$docker = false;
	}
	$rerun_paths = null;

	// A rerun after a parallel run covers exactly the scenarios that failed in it.
	$rerun = array_search( '--rerun', $user_args, true );
	if ( false !== $rerun && file_exists( wp_cli_tests_failures_file() ) && $docker ) {
		unset( $user_args[ $rerun ] );
		$user_args   = array_values( $user_args );
		$rerun_paths = array_filter( explode( "\n", (string) file_get_contents( wp_cli_tests_failures_file() ) ) );
		unlink( wp_cli_tests_failures_file() );
	} elseif ( false !== $rerun && file_exists( wp_cli_tests_failures_file() ) ) {
		unset( $user_args[ $rerun ] );
		$failures = wp_cli_tests_failures_file();
		$copy     = $failures . '.' . getmypid() . '.scenarios';
		rename( $failures, $copy );
		register_shutdown_function( 'unlink', $copy );
		wp_cli_tests_run_behat_and_exit( array_merge( $behat_args, array_values( $user_args ), [ $copy ] ) );
	}

	// Paths, name filters and reruns select their own scenarios, so run them as they are.
	// Options that take a value as the next argument have to be told apart from paths.
	$selects_scenarios = false;
	$takes_value       = false;
	foreach ( $user_args as $arg ) {
		if ( $takes_value ) {
			$takes_value = false;
			continue;
		}
		if ( in_array( $arg, [ '--format', '-f', '--out', '-o', '--format-settings', '--tags', '--tag-expression', '--role', '--suite', '-s', '--profile', '-p', '--config', '-c', '--lang' ], true ) ) {
			$takes_value = true;
		} elseif ( 0 === strpos( $arg, '--tags=' ) || 0 === strpos( $arg, '--tag-expression=' ) || 0 === strpos( $arg, '--role=' ) || 0 === strpos( $arg, '--suite=' ) ) {
			continue;
		} elseif ( '' === $arg || '-' !== $arg[0] || in_array( $arg, [ '--rerun', '--rerun-only' ], true ) || 0 === strpos( $arg, '--name' ) || '-n' === $arg ) {
			$selects_scenarios = true;
		}
	}

	$shard = $selects_scenarios || null !== $rerun_paths ? null : wp_cli_tests_shard();

	if ( wp_cli_tests_should_run_directly( $workers, $docker, $shard, $selects_scenarios, $rerun_paths ) ) {
		wp_cli_tests_run_behat_and_exit( $all_args );
	}

	$php_image = null;
	$db_image  = null;
	$vendor    = null;
	if ( $docker ) {
		$php_version = wp_cli_tests_docker_php_version();
		$php_image   = wp_cli_tests_docker_php_image( $php_version );
		$db_image    = 'sqlite' === getenv( 'WP_CLI_TEST_DBTYPE' ) ? null : wp_cli_tests_docker_db_image();

		if ( null !== $php_image && PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION !== $php_version ) {
			$vendor = wp_cli_tests_docker_vendor( $php_image, $php_version );
			if ( null === $vendor ) {
				$php_image = null;
			}
		}

		if ( null === $php_image ) {
			wp_cli_tests_without_docker( 'The containers could not be prepared.' );
			wp_cli_tests_restart_without_docker( $user_args, $rerun_paths );
		} elseif ( null === $db_image && 'sqlite' !== getenv( 'WP_CLI_TEST_DBTYPE' ) ) {
			wp_cli_tests_without_docker( 'The type and version of the database server could not be identified, set WP_CLI_TEST_DOCKER_DB to its Docker image.' );
			wp_cli_tests_restart_without_docker( $user_args, $rerun_paths );
		}
	}

	if ( $docker ) {
		wp_cli_tests_docker_remove_abandoned();

		// Ending the run through exit() on Ctrl+C or a termination signal removes its containers.
		if ( function_exists( 'pcntl_async_signals' ) ) {
			pcntl_async_signals( true );
			$exit_codes = [
				SIGINT  => 130,
				SIGTERM => 143,
				SIGHUP  => 129,
			];
			foreach ( $exit_codes as $signal => $code ) {
				pcntl_signal(
					$signal,
					static function () use ( $code ) {
						exit( $code );
					}
				);
			}
		}
	}

	// Kept between runs, so that the workers' caches stay warm and failed scenarios can be inspected.
	$cwd      = (string) ( realpath( (string) getcwd() ) ?: getcwd() );
	$base_dir = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'wp-cli-test-parallel-' . substr( md5( $cwd ), 0, 8 );

	// Scenarios selected through the arguments run in a single container, which selects them itself.
	if ( $docker && $selects_scenarios && null === $rerun_paths ) {
		if ( ! is_dir( $base_dir ) ) {
			mkdir( $base_dir, 0777, true );
		}
		$name = 'wp-cli-tests-' . substr( md5( $base_dir ), 0, 8 ) . '-0';
		register_shutdown_function(
			static function () use ( $name ) {
				exec( 'docker rm -f ' . escapeshellarg( $name ) . ' ' . escapeshellarg( "{$name}-db" ) . ' > /dev/null 2>&1' );
			}
		);
		// Waiting in PHP rather than in passthru() lets the signal handlers run.
		$proc = proc_open( wp_cli_tests_docker_worker_command( $name, (string) $php_image, $db_image, wp_cli_tests_docker_mounts( $base_dir, $vendor ), $user_args, null ), [ STDIN, STDOUT, STDERR ], $pipes );
		if ( ! is_resource( $proc ) ) {
			exit( 1 );
		}
		do {
			usleep( 200000 );
			$status = proc_get_status( $proc );
		} while ( $status['running'] );
		exit( wp_cli_tests_normalize_exit_code( $status['exitcode'] ) );
	}

	require getcwd() . '/vendor/autoload.php';

	$tag_expressions = wp_cli_tests_extract_tag_expressions( $behat_args, $user_args, $docker );
	$features_folder = getenv( 'BEHAT_FEATURES_FOLDER' ) ?: 'features';

	if ( null !== $rerun_paths ) {
		$scenarios = array_map(
			static function ( $path ) {
				return [
					'path'   => $path,
					'cost'   => 1,
					'shared' => false,
				];
			},
			$rerun_paths
		);
		$workers   = 1;
	} else {
		$scenarios = wp_cli_tests_collect_scenarios( $features_folder, $tag_expressions );
	}

	if ( null !== $shard ) {
		$all_scenarios = count( $scenarios );
		$scenarios     = wp_cli_tests_pick_shard( $scenarios, $shard[0], $shard[1] );
		printf( "Running shard %d of %d, with %d of %d scenarios.\n", $shard[0], $shard[1], count( $scenarios ), $all_scenarios );
	}

	$requested_workers = $workers;
	$workers           = min( max( 1, $workers ), max( 1, count( $scenarios ) ) );

	if ( $requested_workers < 2 && ! $docker ) {
		if ( null === $shard ) {
			wp_cli_tests_run_behat_and_exit( $all_args );
		}

		if ( ! is_dir( $base_dir ) ) {
			mkdir( $base_dir, 0777, true );
		}
		$list = $base_dir . DIRECTORY_SEPARATOR . 'shard.scenarios';
		file_put_contents( $list, implode( "\n", array_column( $scenarios, 'path' ) ) . "\n" );
		if ( count( $scenarios ) > 0 ) {
			wp_cli_tests_run_behat_and_exit( array_merge( $all_args, [ $list ] ) );
		}
		exit( 0 );
	}

	if ( 0 === count( $scenarios ) ) {
		// When discovery finds nothing without an active shard, defer to Behat itself so
		// nested feature directories or custom behat.yml suite paths are never silently skipped.
		if ( null === $shard && null === $rerun_paths ) {
			if ( ! $docker ) {
				wp_cli_tests_run_behat_and_exit( $all_args );
			}

			if ( ! is_dir( $base_dir ) ) {
				mkdir( $base_dir, 0777, true );
			}
			$name = 'wp-cli-tests-' . substr( md5( $base_dir ), 0, 8 ) . '-0';
			register_shutdown_function(
				static function () use ( $name ) {
					exec( 'docker rm -f ' . escapeshellarg( $name ) . ' ' . escapeshellarg( "{$name}-db" ) . ' > /dev/null 2>&1' );
				}
			);
			$proc = proc_open( wp_cli_tests_docker_worker_command( $name, (string) $php_image, $db_image, wp_cli_tests_docker_mounts( $base_dir, $vendor ), $user_args, null ), [ STDIN, STDOUT, STDERR ], $pipes );
			if ( ! is_resource( $proc ) ) {
				exit( 1 );
			}
			do {
				usleep( 200000 );
				$status = proc_get_status( $proc );
			} while ( $status['running'] );
			exit( wp_cli_tests_normalize_exit_code( $status['exitcode'] ) );
		}

		if ( file_exists( wp_cli_tests_failures_file() ) ) {
			unlink( wp_cli_tests_failures_file() );
		}
		exit( 0 );
	}

	// Containers do not share ports or temporary directories, so any of them can run any scenario.
	if ( $docker ) {
		foreach ( $scenarios as $key => $scenario ) {
			$scenarios[ $key ]['shared'] = false;
		}
	}

	$db_name = getenv( 'WP_CLI_TEST_DBNAME' ) ?: 'wp_cli_test';

	if ( ! is_dir( $base_dir ) ) {
		mkdir( $base_dir, 0777, true );
	}

	$containers = [];
	$mounts     = [];
	if ( $docker ) {
		$mounts = wp_cli_tests_docker_mounts( $base_dir, $vendor );
		register_shutdown_function(
			static function () use ( &$containers ) {
				foreach ( $containers as $container ) {
					exec( 'docker rm -f ' . escapeshellarg( $container ) . ' > /dev/null 2>&1' );
				}
			}
		);
	}

	// Each invocation uses a unique subdirectory inside $base_dir for its queue, chunks, logs,
	// and state files so concurrent runs in the same checkout do not clobber each other.
	// Since $base_dir is bind-mounted into Docker containers, $run_dir is automatically visible inside them.
	$run_dir = $base_dir . DIRECTORY_SEPARATOR . 'run-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
	if ( ! mkdir( $run_dir, 0777, true ) ) {
		fwrite( STDERR, "Error: Could not create run directory {$run_dir}.\n" );
		exit( 1 );
	}
	register_shutdown_function( 'wp_cli_tests_remove_dir', $run_dir );

	$null_device = wp_cli_tests_null_device();

	// Single-worker Docker runs (such as --rerun or WP_CLI_TEST_PARALLEL=1) need no work-stealing queue.
	if ( $docker && $workers < 2 ) {
		$paths = array_column( $scenarios, 'path' );
		$list  = $run_dir . DIRECTORY_SEPARATOR . 'worker-0.scenarios';
		file_put_contents( $list, implode( "\n", $paths ) . "\n" );

		printf( "Running %d scenarios in 1 parallel worker in Docker containers.\n", count( $scenarios ) );

		$name         = 'wp-cli-tests-' . substr( md5( $run_dir ), 0, 8 ) . '-0';
		$containers[] = $name;
		$containers[] = "{$name}-db";
		$output_file  = $run_dir . DIRECTORY_SEPARATOR . 'worker-0.log';
		$command      = wp_cli_tests_docker_worker_command( $name, (string) $php_image, $db_image, $mounts, array_values( $user_args ), $list );
		$start        = microtime( true );
		$log_handle   = fopen( $output_file, 'wb' );
		if ( false === $log_handle ) {
			fwrite( STDERR, "Error: Could not open log file for worker 0.\n" );
			exit( 1 );
		}
		$proc = proc_open(
			$command,
			[
				0 => [ 'file', $null_device, 'r' ],
				1 => $log_handle,
				2 => $log_handle,
			],
			$pipes,
			null,
			getenv()
		);
		fclose( $log_handle );

		if ( ! is_resource( $proc ) ) {
			exit( 1 );
		}

		do {
			usleep( 200000 );
			$status = proc_get_status( $proc );
		} while ( $status['running'] );

		$code   = wp_cli_tests_normalize_exit_code( $status['exitcode'] );
		$output = (string) file_get_contents( $output_file );
		printf( "\n--- Worker 0 (%d scenarios, %.1fs, exit code %d)\n\n%s\n", count( $paths ), microtime( true ) - $start, $code, rtrim( $output ) );

		$failed = wp_cli_tests_extract_failed_scenarios( $output );
		if ( empty( $failed ) && 0 !== $code ) {
			$failed = $paths;
		}

		if ( $failed ) {
			file_put_contents( wp_cli_tests_failures_file(), implode( "\n", array_unique( $failed ) ) . "\n" );
		} elseif ( file_exists( wp_cli_tests_failures_file() ) ) {
			unlink( wp_cli_tests_failures_file() );
		}

		exit( $code );
	}

	$plan         = wp_cli_tests_create_chunks( $scenarios, $workers );
	$shared_paths = $plan['shared'];
	$chunks       = $plan['chunks'];

	$total_units = count( $chunks ) + ( empty( $shared_paths ) ? 0 : 1 );
	$workers     = min( $workers, max( 1, $total_units ) );

	$chunk_files = [];
	foreach ( $chunks as $chunk_id => $chunk_paths ) {
		$chunk_file = $run_dir . DIRECTORY_SEPARATOR . "chunk-{$chunk_id}.scenarios";
		wp_cli_tests_write_file_or_exit( $chunk_file, implode( "\n", $chunk_paths ) . "\n" );
		$chunk_files[] = $chunk_file;
	}

	$shared_file = null;
	if ( ! empty( $shared_paths ) ) {
		$shared_file = $run_dir . DIRECTORY_SEPARATOR . 'worker-0-shared.scenarios';
		wp_cli_tests_write_file_or_exit( $shared_file, implode( "\n", $shared_paths ) . "\n" );
	}

	$cursor_file = $run_dir . DIRECTORY_SEPARATOR . 'queue.journal';
	wp_cli_tests_write_file_or_exit( $cursor_file, '' );

	// Under --strict (including Docker runs, where run-behat-tests always passes --strict),
	// Behat's --allow-no-tests suppresses WrongPathsException while still exiting 1 on empty
	// chunks. Strip it from chunk invocations so empty-chunk detection stays reliable; the
	// all-empty strict check below still enforces failure when zero chunks match.
	$is_strict       = $docker || in_array( '--strict', $all_args, true );
	$strip_no_tests  = static function ( $arg ) {
		return '--allow-no-tests' !== $arg;
	};
	$chunk_user_args = $is_strict ? array_values( array_filter( $user_args, $strip_no_tests ) ) : array_values( $user_args );
	$chunk_all_args  = $is_strict ? array_values( array_filter( $all_args, $strip_no_tests ) ) : $all_args;

	$bin            = is_file( getcwd() . '/vendor/bin/run-behat-tests' ) ? 'vendor/bin' : 'bin';
	$command_prefix = $docker
		? array_merge( [ "{$bin}/run-behat-tests" ], $chunk_user_args )
		: array_merge( [ PHP_BINARY, 'vendor/bin/behat' ], $chunk_all_args );

	$queue_config_file = $run_dir . DIRECTORY_SEPARATOR . 'queue-config.json';
	wp_cli_tests_write_file_or_exit(
		$queue_config_file,
		(string) json_encode(
			[
				'base_dir'           => $base_dir,
				'run_dir'            => $run_dir,
				'cursor_file'        => $cursor_file,
				'chunks'             => $chunk_files,
				'shared_file'        => $shared_file,
				'command_prefix'     => $command_prefix,
				'coverage_prefix'    => null !== $shard ? "shard-{$shard[0]}-" : '',
				'allow_empty_chunks' => true,
				'isolate_worker_tmp' => ! $docker,
			]
		)
	);

	$worker_runner = __FILE__;
	if ( $docker ) {
		// Copy this runner into $run_dir (inside bind-mounted $base_dir) so containers
		// always execute the host's worker loop even when WP_CLI_TEST_DOCKER_PHP uses another vendor/.
		$worker_runner = $run_dir . DIRECTORY_SEPARATOR . 'worker-runner.php';
		if ( ! copy( __FILE__, $worker_runner ) ) {
			fwrite( STDERR, "Error: Could not copy parallel worker runner to {$worker_runner}.\n" );
			exit( 1 );
		}
	}

	printf(
		"Running %d scenarios in %d parallel %s%s (%d %s).\n",
		count( $scenarios ),
		$workers,
		1 === $workers ? 'worker' : 'workers',
		$docker ? ' in Docker containers' : '',
		$total_units,
		1 === $total_units ? 'chunk' : 'chunks'
	);

	$procs     = [];
	$exit_code = 0;
	for ( $index = 0; $index < $workers; $index++ ) {
		if ( $docker ) {
			$env = getenv();
		} else {
			$env        = wp_cli_tests_worker_env( getenv(), $index, $base_dir, $db_name, $shard );
			$worker_tmp = $index > 0 ? $env['TMPDIR'] : null;
			if ( null !== $worker_tmp && ! is_dir( $worker_tmp ) ) {
				mkdir( $worker_tmp, 0777, true );
			}
		}

		$output = $run_dir . DIRECTORY_SEPARATOR . "worker-{$index}.log";
		$state  = $run_dir . DIRECTORY_SEPARATOR . "worker-{$index}.state.json";

		if ( $docker ) {
			$name         = 'wp-cli-tests-' . substr( md5( $run_dir ), 0, 8 ) . "-{$index}";
			$containers[] = $name;
			$containers[] = "{$name}-db";
			$command      = wp_cli_tests_docker_worker_command(
				$name,
				(string) $php_image,
				$db_image,
				$mounts,
				$chunk_user_args,
				null,
				[
					'runner' => $worker_runner,
					'config' => $queue_config_file,
					'index'  => $index,
				]
			);
		} else {
			$command = wp_cli_tests_php_command(
				[ $worker_runner, '--worker', $queue_config_file, (string) $index ],
				$worker_tmp
			);
		}

		// Open a single write handle shared by stdout and stderr so both streams
		// share one file offset on Windows instead of overwriting each other.
		$log_handle = fopen( $output, 'wb' );
		if ( false === $log_handle ) {
			fwrite( STDERR, "Error: Could not open log file for worker {$index}.\n" );
			$exit_code = max( $exit_code, 1 );
			continue;
		}

		$proc = proc_open(
			$command,
			[
				0 => [ 'file', $null_device, 'r' ],
				1 => $log_handle,
				2 => $log_handle,
			],
			$pipes,
			null,
			$env
		);
		fclose( $log_handle );

		if ( ! is_resource( $proc ) ) {
			fwrite( STDERR, "Error: Could not start worker {$index}.\n" );
			$exit_code = max( $exit_code, 1 );
			continue;
		}

		$procs[ $index ] = [
			'proc'   => $proc,
			'output' => $output,
			'state'  => $state,
			'start'  => microtime( true ),
		];
	}

	$failed                = [];
	$completed_paths       = [];
	$total_executed_chunks = 0;
	$total_empty_chunks    = 0;
	$pending               = $procs;

	while ( $pending ) {
		foreach ( $pending as $index => $worker ) {
			$status = proc_get_status( $worker['proc'] );

			if ( $status['running'] ) {
				continue;
			}

			unset( $pending[ $index ] );
			proc_close( $worker['proc'] );

			$code      = $status['exitcode'];
			$exit_code = max( $exit_code, wp_cli_tests_normalize_exit_code( $code ) );
			$output    = is_file( $worker['output'] ) ? (string) file_get_contents( $worker['output'] ) : '';

			$state                  = is_file( $worker['state'] ) ? json_decode( (string) file_get_contents( $worker['state'] ), true ) : null;
			$scenario_count         = is_array( $state ) && isset( $state['scenarios'] ) ? (int) $state['scenarios'] : 0;
			$chunk_count            = is_array( $state ) && isset( $state['chunks'] ) ? (int) $state['chunks'] : 0;
			$total_executed_chunks += is_array( $state ) && isset( $state['executed_chunks'] ) ? (int) $state['executed_chunks'] : 0;
			$total_empty_chunks    += is_array( $state ) && isset( $state['empty_chunks'] ) ? (int) $state['empty_chunks'] : 0;
			$worker_ran             = is_array( $state ) && isset( $state['ran'] ) && is_array( $state['ran'] ) ? $state['ran'] : [];
			$worker_failed          = is_array( $state ) && isset( $state['failed'] ) && is_array( $state['failed'] ) ? $state['failed'] : [];

			$completed_paths = array_merge( $completed_paths, $worker_ran );

			printf(
				"\n--- Worker %d (%d scenarios, %d %s, %.1fs, exit code %d)\n\n%s\n",
				$index,
				$scenario_count,
				$chunk_count,
				1 === $chunk_count ? 'chunk' : 'chunks',
				microtime( true ) - $worker['start'],
				$code,
				rtrim( $output )
			);

			if ( $worker_failed ) {
				$failed = array_merge( $failed, $worker_failed );
			} elseif ( 0 !== $code ) {
				$paths = wp_cli_tests_extract_failed_scenarios( $output );
				if ( $paths ) {
					$failed = array_merge( $failed, $paths );
				} elseif ( $worker_ran ) {
					$failed = array_merge( $failed, $worker_ran );
				}
			}
		}

		if ( $pending ) {
			usleep( 200000 );
		}
	}

	// Always reconcile planned vs completed scenarios so silent queue/worker failures cannot pass.
	$planned_paths = array_column( $scenarios, 'path' );
	$incomplete    = array_values( array_diff( $planned_paths, $completed_paths ) );
	if ( $incomplete ) {
		fwrite(
			STDERR,
			sprintf(
				"Error: %d planned %s did not complete: %s\n",
				count( $incomplete ),
				1 === count( $incomplete ) ? 'scenario' : 'scenarios',
				implode( ', ', $incomplete )
			)
		);
		$exit_code = max( $exit_code, 1 );
		$failed    = array_merge( $failed, $incomplete );
	}

	if ( count( $completed_paths ) !== count( array_unique( $completed_paths ) ) ) {
		fwrite( STDERR, "Error: Duplicate scenario executions detected across parallel workers.\n" );
		$exit_code = max( $exit_code, 1 );
	}

	// Under --strict, if every chunk in an unsharded run was filtered out, fail just like Behat does.
	if ( 0 === $total_executed_chunks && $total_empty_chunks > 0 && null === $shard && $is_strict ) {
		fwrite( STDERR, "Error: No scenarios matched active filters under --strict.\n" );
		$exit_code = max( $exit_code, 1 );
	}

	if ( $failed ) {
		file_put_contents( wp_cli_tests_failures_file(), implode( "\n", array_unique( $failed ) ) . "\n" );
	} elseif ( file_exists( wp_cli_tests_failures_file() ) ) {
		unlink( wp_cli_tests_failures_file() );
	}

	exit( $exit_code );
}

if ( ! defined( 'WP_CLI_TESTS_BEHAT_PARALLEL_LIBRARY' )
	&& isset( $argv[0] )
	&& false !== realpath( $argv[0] )
	&& realpath( $argv[0] ) === realpath( __FILE__ )
) {
	wp_cli_tests_behat_parallel_main( $argv );
}
