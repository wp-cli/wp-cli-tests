<?php

namespace WP_CLI\Tests\Tests;

use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

/**
 * Parallel Behat runner behavior: Windows parallel workers, sharding via WP_CLI_TEST_SHARD,
 * and skipping Docker for small suites under WP_CLI_TEST_DOCKER=auto.
 *
 * The runner is exercised the way run-behat-tests uses it, over feature files in a temporary
 * project. Behat itself runs with --dry-run.
 */
class TestBehatParallel extends TestCase {

	/**
	 * @var string|null
	 */
	private $temp_dir;

	/**
	 * Isolated temporary root passed to the child runner so it never touches the
	 * host's shared parallel failures file.
	 *
	 * @var string|null
	 */
	private $child_tmp_dir;

	/**
	 * Alias of $child_tmp_dir used by Windows runner tests.
	 *
	 * @var string|null
	 */
	private $runner_tmp_dir;

	/**
	 * Environment variables saved before unit tests that mutate process env.
	 *
	 * @var array<string, string|false>
	 */
	private $saved_env = [];

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';
	}

	protected function set_up(): void {
		parent::set_up();

		$this->temp_dir       = null;
		$this->child_tmp_dir  = null;
		$this->runner_tmp_dir = null;
		$this->saved_env      = [];
	}

	protected function tear_down(): void {
		foreach ( $this->saved_env as $name => $value ) {
			if ( false === $value ) {
				putenv( $name );
			} else {
				putenv( "{$name}={$value}" );
			}
		}

		if ( null !== $this->temp_dir ) {
			$vendor_link = $this->temp_dir . DIRECTORY_SEPARATOR . 'vendor';
			if ( is_link( $vendor_link ) ) {
				if ( DIRECTORY_SEPARATOR === '\\' && is_dir( $vendor_link ) ) {
					rmdir( $vendor_link );
				} else {
					unlink( $vendor_link );
				}
			}
			$this->remove_dir( $this->temp_dir );
			$this->temp_dir       = null;
			$this->child_tmp_dir  = null;
			$this->runner_tmp_dir = null;
		}

		parent::tear_down();
	}

	public function test_docker_min_cost_default_and_overrides(): void {
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';

		$this->set_env( 'WP_CLI_TEST_DOCKER_MIN_COST', false );
		$this->assertSame( WP_CLI_TESTS_DOCKER_MIN_COST, wp_cli_tests_docker_min_cost() );

		$this->set_env( 'WP_CLI_TEST_DOCKER_MIN_COST', '' );
		$this->assertSame( WP_CLI_TESTS_DOCKER_MIN_COST, wp_cli_tests_docker_min_cost() );

		$this->set_env( 'WP_CLI_TEST_DOCKER_MIN_COST', '0' );
		$this->assertSame( 0, wp_cli_tests_docker_min_cost() );

		$this->set_env( 'WP_CLI_TEST_DOCKER_MIN_COST', ' 2500 ' );
		$this->assertSame( 2500, wp_cli_tests_docker_min_cost() );
	}

	public function test_scenarios_cost_sums_scenario_costs(): void {
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';

		$this->assertSame( 0, wp_cli_tests_scenarios_cost( [] ) );
		$this->assertSame(
			175,
			wp_cli_tests_scenarios_cost(
				[
					[
						'path'   => 'features/a.feature:3',
						'cost'   => 25,
						'shared' => false,
					],
					[
						'path'   => 'features/a.feature:10',
						'cost'   => 150,
						'shared' => true,
					],
				]
			)
		);
	}

	public function test_docker_should_skip_for_cost_logic(): void {
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';

		$small        = [
			[
				'path'   => 'features/a.feature:3',
				'cost'   => 100,
				'shared' => false,
			],
		];
		$at_threshold = [
			[
				'path'   => 'features/a.feature:3',
				'cost'   => WP_CLI_TESTS_DOCKER_MIN_COST,
				'shared' => false,
			],
		];
		$large        = [
			[
				'path'   => 'features/a.feature:3',
				'cost'   => WP_CLI_TESTS_DOCKER_MIN_COST + 500,
				'shared' => false,
			],
		];

		$this->set_env( 'WP_CLI_TEST_DOCKER_MIN_COST', false );
		$this->set_env( 'WP_CLI_TEST_DOCKER_PHP', false );
		$this->set_env( 'WP_CLI_TEST_DOCKER_DB', false );

		// Auto skips below threshold, keeps at or above threshold.
		$this->set_env( 'WP_CLI_TEST_DOCKER', 'auto' );
		$this->assertTrue( wp_cli_tests_docker_should_skip_for_cost( $small ) );
		$this->assertTrue( wp_cli_tests_docker_should_skip_for_cost( [] ) );
		$this->assertFalse( wp_cli_tests_docker_should_skip_for_cost( $at_threshold ) );
		$this->assertFalse( wp_cli_tests_docker_should_skip_for_cost( $large ) );

		// Explicit Docker modes never skip regardless of suite size.
		foreach ( [ '1', 'yes', 'true', 'on', 'force' ] as $mode ) {
			$this->set_env( 'WP_CLI_TEST_DOCKER', $mode );
			$this->assertFalse( wp_cli_tests_docker_should_skip_for_cost( $small ), "Mode {$mode} must not skip Docker." );
		}

		// Disabled Docker does not report skipping for cost.
		$this->set_env( 'WP_CLI_TEST_DOCKER', '0' );
		$this->assertFalse( wp_cli_tests_docker_should_skip_for_cost( $small ) );

		// Custom threshold and 0 (disabled) overrides.
		$this->set_env( 'WP_CLI_TEST_DOCKER', 'auto' );
		$this->set_env( 'WP_CLI_TEST_DOCKER_MIN_COST', '0' );
		$this->assertFalse( wp_cli_tests_docker_should_skip_for_cost( $small ) );

		$this->set_env( 'WP_CLI_TEST_DOCKER_MIN_COST', '50' );
		$this->assertFalse( wp_cli_tests_docker_should_skip_for_cost( $small ) );

		$this->set_env( 'WP_CLI_TEST_DOCKER_MIN_COST', '2000' );
		$this->assertTrue( wp_cli_tests_docker_should_skip_for_cost( $large ) );

		// Reset threshold to default and check explicit PHP/DB container requests.
		$this->set_env( 'WP_CLI_TEST_DOCKER_MIN_COST', false );
		$host_php  = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
		$other_php = '7.4' === $host_php ? '8.3' : '7.4';

		$this->set_env( 'WP_CLI_TEST_DOCKER_PHP', $other_php );
		$this->assertFalse( wp_cli_tests_docker_should_skip_for_cost( $small ) );

		$this->set_env( 'WP_CLI_TEST_DOCKER_PHP', $host_php );
		$this->assertTrue( wp_cli_tests_docker_should_skip_for_cost( $small ) );

		$this->set_env( 'WP_CLI_TEST_DOCKER_PHP', false );
		$this->set_env( 'WP_CLI_TEST_DOCKER_DB', 'mysql:8.0' );
		$this->assertFalse( wp_cli_tests_docker_should_skip_for_cost( $small ) );
	}

	public function test_extract_tag_filters_merges_runner_and_user_tags(): void {
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';

		$filters = wp_cli_tests_extract_tag_filters(
			[ '--format', 'progress', '--tags=~@broken&&~@require-extension-imagick&&~@require-php-8.0&&~@require-mysql' ],
			[ '--tags=@require-sqlite', '--tags', '~@slow' ],
			true
		);

		$this->assertSame(
			[ '~@broken&&~@require-mysql', '@require-sqlite', '~@slow' ],
			$filters
		);

		// User-supplied PHP/extension tags are never stripped even in Docker mode.
		$user_php_filters = wp_cli_tests_extract_tag_filters(
			[ '--tags=~@require-php-8.0' ],
			[ '--tags', '~@require-php-7.4' ],
			true
		);

		$this->assertSame(
			[ '~@require-php-7.4' ],
			$user_php_filters
		);
	}

	public function test_collect_cost_map_indexes_outline_examples(): void {
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';

		$this->init_temp_project();
		$this->write_feature(
			'outline.feature',
			[
				'Simple' => [ 'Given an empty directory' ],
			],
			"  Scenario Outline: Composer outline\n    Given a WP install with Composer\n    When I run `<cmd>`\n\n    Examples:\n      | cmd         |\n      | cli info    |\n      | cli version |\n"
		);

		$cwd = getcwd();
		$this->assertIsString( $cwd );
		chdir( (string) $this->temp_dir );
		try {
			$costs = wp_cli_tests_collect_cost_map( 'features' );
		} finally {
			chdir( $cwd );
		}

		// Simple scenario at line 3: 1 step = cost 1.
		$this->assertSame( 1, $costs['features/outline.feature:3'] );
		// Outline declaration at line 6: 2 examples x (2 steps + 10 WP + 40 Composer = 52) = 104.
		$this->assertSame( 104, $costs['features/outline.feature:6'] );
		// Individual example rows at lines 12 and 13: single-example cost = 52 each.
		$this->assertSame( 52, $costs['features/outline.feature:12'] );
		$this->assertSame( 52, $costs['features/outline.feature:13'] );
	}

	public function test_null_device_matches_platform(): void {
		$this->assertSame( 'NUL', wp_cli_tests_null_device( true ) );
		$this->assertSame( '/dev/null', wp_cli_tests_null_device( false ) );
		$this->assertSame( DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', wp_cli_tests_null_device() );
	}

	public function test_worker_env_sets_temp_vars_and_deduplicates_on_windows(): void {
		$base_env = [
			'Temp'               => 'D:\\Temp',
			'Tmp'                => 'D:\\Temp',
			'TMPDIR'             => '/tmp',
			'wp_cli_test_dbname' => 'wp_cli_test',
			'SystemRoot'         => 'C:\\Windows',
		];

		$worker0 = wp_cli_tests_worker_env( $base_env, 0, 'D:\\Temp\\base', 'wp_cli_test', [ 2, 4 ], true );
		$this->assertSame( 'shard-2-worker-0', $worker0['WP_CLI_TEST_COVERAGE_ID'] );
		$this->assertSame( 'D:\\Temp', $worker0['Temp'] );
		$this->assertSame( 'D:\\Temp', $worker0['Tmp'] );
		$this->assertSame( '/tmp', $worker0['TMPDIR'] );
		$this->assertSame( 'wp_cli_test', $worker0['wp_cli_test_dbname'] );

		$worker1_win = wp_cli_tests_worker_env( $base_env, 1, 'D:\\Temp\\base\\', 'wp_cli_test', null, true );
		$this->assertSame( 'worker-1', $worker1_win['WP_CLI_TEST_COVERAGE_ID'] );
		$this->assertSame( 'D:\\Temp\\base\\worker-1', $worker1_win['TMPDIR'] );
		$this->assertSame( 'D:\\Temp\\base\\worker-1', $worker1_win['TEMP'] );
		$this->assertSame( 'D:\\Temp\\base\\worker-1', $worker1_win['TMP'] );
		$this->assertSame( 'wp_cli_test_1', $worker1_win['WP_CLI_TEST_DBNAME'] );
		$this->assertSame( 'C:\\Windows', $worker1_win['SystemRoot'] );
		$this->assertArrayNotHasKey( 'Temp', $worker1_win );
		$this->assertArrayNotHasKey( 'Tmp', $worker1_win );
		$this->assertArrayNotHasKey( 'wp_cli_test_dbname', $worker1_win );

		$worker2_unix = wp_cli_tests_worker_env( [ 'TMPDIR' => '/tmp' ], 2, '/tmp/base/', 'wp_cli_test', null, false );
		$this->assertSame( 'worker-2', $worker2_unix['WP_CLI_TEST_COVERAGE_ID'] );
		$this->assertSame( '/tmp/base/worker-2', $worker2_unix['TMPDIR'] );
		$this->assertSame( '/tmp/base/worker-2', $worker2_unix['TEMP'] );
		$this->assertSame( '/tmp/base/worker-2', $worker2_unix['TMP'] );
		$this->assertSame( 'wp_cli_test_2', $worker2_unix['WP_CLI_TEST_DBNAME'] );
	}

	public function test_should_run_directly_allows_parallel_and_sharded_runs(): void {
		$this->assertFalse( wp_cli_tests_should_run_directly( 4, false, null, false, null ) );
		$this->assertFalse( wp_cli_tests_should_run_directly( 1, false, [ 1, 2 ], false, null ) );
		$this->assertFalse( wp_cli_tests_should_run_directly( 1, true, null, true, null ) );
		$this->assertTrue( wp_cli_tests_should_run_directly( 1, false, null, false, null ) );
		$this->assertTrue( wp_cli_tests_should_run_directly( 4, false, null, true, null ) );
	}

	public function test_proc_open_command_wraps_only_on_windows_php_below_8(): void {
		$win_cmd  = '"C:\\php\\php.exe" vendor/bin/behat "--strict"';
		$unix_cmd = "'/usr/bin/php' vendor/bin/behat '--strict'";

		$this->assertSame( '"' . $win_cmd . '"', wp_cli_tests_proc_open_command( $win_cmd, true, '7.2.24' ) );
		$this->assertSame( '"' . $win_cmd . '"', wp_cli_tests_proc_open_command( $win_cmd, true, '7.4.33' ) );
		$this->assertSame( $win_cmd, wp_cli_tests_proc_open_command( $win_cmd, true, '8.0.0' ) );
		$this->assertSame( $win_cmd, wp_cli_tests_proc_open_command( $win_cmd, true, '8.5.0' ) );
		$this->assertSame( $unix_cmd, wp_cli_tests_proc_open_command( $unix_cmd, false, '7.4.33' ) );
		$this->assertSame( $unix_cmd, wp_cli_tests_proc_open_command( $unix_cmd, false, '8.5.0' ) );
	}

	public function test_normalize_exit_code_treats_negative_as_failure(): void {
		$this->assertSame( 0, wp_cli_tests_normalize_exit_code( 0 ) );
		$this->assertSame( 1, wp_cli_tests_normalize_exit_code( 1 ) );
		$this->assertSame( 2, wp_cli_tests_normalize_exit_code( 2 ) );
		$this->assertSame( 1, wp_cli_tests_normalize_exit_code( -1 ) );
		$this->assertSame( 1, wp_cli_tests_normalize_exit_code( -9 ) );
	}

	public function test_behat_command_uses_array_on_php_74_plus_and_preserves_special_chars(): void {
		$special_args = [ '--name=say "hi" 100%! now', 'path with spaces' ];

		$this->assertSame(
			array_merge( [ PHP_BINARY, 'vendor/bin/behat' ], $special_args ),
			wp_cli_tests_behat_command_args( $special_args )
		);

		$this->assertSame(
			array_merge( [ PHP_BINARY, '-d', 'sys_temp_dir="D:\\\\Temp;Staging!&(1)\\\\worker-1"', 'vendor/bin/behat' ], $special_args ),
			wp_cli_tests_behat_command_args( $special_args, 'D:\\Temp;Staging!&(1)\\worker-1' )
		);

		$this->assertSame(
			[ PHP_BINARY, '-d', 'sys_temp_dir="\\\\\\\\server\\\\share\\\\worker-1"', 'vendor/bin/behat' ],
			wp_cli_tests_behat_command_args( [], '\\\\server\\share\\worker-1' )
		);

		$php74_cmd = wp_cli_tests_behat_command( $special_args, 'D:\\Temp;Staging!&(1)\\worker-1', true, '7.4.0' );
		$this->assertIsArray( $php74_cmd );
		$this->assertSame( 'sys_temp_dir="D:\\\\Temp;Staging!&(1)\\\\worker-1"', $php74_cmd[2] );
		$this->assertContains( '--name=say "hi" 100%! now', $php74_cmd );
		$this->assertContains( 'path with spaces', $php74_cmd );

		if ( version_compare( PHP_VERSION, '7.4', '>=' ) ) {
			$unc_args = wp_cli_tests_behat_command_args( [], '\\\\server\\share\\worker-1' );
			$unc_cmd  = [ PHP_BINARY, $unc_args[1], $unc_args[2], '-r', 'echo ini_get("sys_temp_dir");' ];
			$proc     = proc_open(
				$unc_cmd,
				[ 1 => [ 'pipe', 'w' ] ],
				$unc_pipes
			);
			$this->assertIsResource( $proc );
			$unc_out = (string) stream_get_contents( $unc_pipes[1] );
			fclose( $unc_pipes[1] );
			$this->assertSame( 0, proc_close( $proc ) );
			$this->assertSame( '\\\\server\\share\\worker-1', $unc_out );
		}

		$php73_win_cmd = wp_cli_tests_behat_command( [ '--strict' ], 'D:\\Temp\\w1', true, '7.3.33' );
		$this->assertIsString( $php73_win_cmd );
		$this->assertStringStartsWith( '"', $php73_win_cmd );
		$this->assertStringEndsWith( '"', $php73_win_cmd );
		$this->assertStringContainsString( 'sys_temp_dir=D:\\Temp\\w1', $php73_win_cmd );

		if ( version_compare( PHP_VERSION, '7.4', '>=' ) ) {
			$roundtrip_args = [ 'say "hi"', '100% done!', 'path with spaces' ];
			$process        = proc_open(
				array_merge( [ PHP_BINARY, '-r', 'echo json_encode(array_slice($argv, 1));', '--' ], $roundtrip_args ),
				[ 1 => [ 'pipe', 'w' ] ],
				$pipes
			);
			$this->assertIsResource( $process );
			$stdout = (string) stream_get_contents( $pipes[1] );
			fclose( $pipes[1] );
			$this->assertSame( 0, proc_close( $process ) );
			$this->assertSame( $roundtrip_args, json_decode( $stdout, true ) );
		}
	}

	public function test_sys_temp_dir_ini_override_isolates_worker_temp_dir(): void {
		$root = Utils\get_temp_dir() . uniqid( 'wp-cli-test-sys-temp-dir-', true );
		// Include INI-special characters (`;`, `!`, `&`, parentheses) to ensure quoting
		// prevents PHP from truncating or misparsing the directive value.
		$special  = 'isolated;stage!&(1)';
		$decoy    = $root . DIRECTORY_SEPARATOR . 'decoy';
		$isolated = $root . DIRECTORY_SEPARATOR . $special;
		mkdir( $decoy, 0777, true );
		mkdir( $isolated, 0777, true );

		try {
			$decoy_real    = (string) realpath( $decoy );
			$isolated_real = (string) realpath( $isolated );

			// Passing `-d sys_temp_dir="<isolated>"` after an earlier `sys_temp_dir`
			// setting and decoy TMPDIR/TEMP/TMP env vars must still resolve to <isolated>.
			$cmd_args = wp_cli_tests_behat_command_args( [], $isolated_real );
			$args     = [ PHP_BINARY, '-d', 'sys_temp_dir="' . $decoy_real . '"', $cmd_args[1], $cmd_args[2], '-r', 'echo sys_get_temp_dir();' ];
			$command  = version_compare( PHP_VERSION, '7.4', '>=' )
				? $args
				: wp_cli_tests_proc_open_command( implode( ' ', array_map( 'escapeshellarg', $args ) ) );

			$env = getenv();
			if ( DIRECTORY_SEPARATOR === '\\' ) {
				foreach ( array_keys( $env ) as $key ) {
					if ( in_array( strtoupper( (string) $key ), [ 'TMPDIR', 'TEMP', 'TMP' ], true ) ) {
						unset( $env[ $key ] );
					}
				}
			}
			$env['TMPDIR'] = $decoy_real;
			$env['TEMP']   = $decoy_real;
			$env['TMP']    = $decoy_real;

			$process = proc_open(
				$command,
				[ 1 => [ 'pipe', 'w' ] ],
				$pipes,
				null,
				$env
			);
			$this->assertIsResource( $process );
			$stdout = (string) stream_get_contents( $pipes[1] );
			fclose( $pipes[1] );
			$this->assertSame( 0, proc_close( $process ) );
			$this->assertSame( $isolated_real, realpath( $stdout ) );
		} finally {
			$this->remove_dir( $root );
		}
	}

	public function test_feature_context_propagates_sys_temp_dir_to_nested_php_processes(): void {
		$root  = Utils\get_temp_dir() . uniqid( 'wp-cli-test-nested-temp-', true );
		$decoy = $root . DIRECTORY_SEPARATOR . 'decoy';
		// Include PATH_SEPARATOR in the worker temp path (`;` on Windows, `:` on POSIX)
		// to verify propagation falls back to a safe scan directory outside the path.
		$sep_segment = 'worker' . PATH_SEPARATOR . 'isolated';
		$isolated    = $root . DIRECTORY_SEPARATOR . $sep_segment . DIRECTORY_SEPARATOR . 'dir';
		$orig_scan   = $root . DIRECTORY_SEPARATOR . 'orig-scan';
		mkdir( $decoy, 0777, true );
		mkdir( $isolated, 0777, true );
		mkdir( $orig_scan, 0777, true );

		try {
			$decoy_real     = (string) realpath( $decoy );
			$isolated_real  = (string) realpath( $isolated );
			$orig_scan_real = (string) realpath( $orig_scan );
			$custom_ini     = $root . DIRECTORY_SEPARATOR . 'host.ini';
			$escaped_decoy  = str_replace( [ '\\', '"' ], [ '\\\\', '\\"' ], $decoy_real );
			file_put_contents( $custom_ini, "sys_temp_dir = \"{$escaped_decoy}\"\n" );
			file_put_contents( $orig_scan_real . DIRECTORY_SEPARATOR . '10-marker.ini', "user_agent = \"wp-cli-scan-marker\"\n" );

			$restart_ini = $root . DIRECTORY_SEPARATOR . 'xdebug-restart.ini';
			file_put_contents( $restart_ini, "sys_temp_dir = \"{$escaped_decoy}\"\n" );

			$autoload = dirname( __DIR__, 2 ) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
			$probe    = <<<'PHP'
require $argv[1];
$fn = Closure::bind(
	static function () {
		return WP_CLI\Tests\Context\FeatureContext::get_sys_temp_dir_env_variables( [] );
	},
	null,
	WP_CLI\Tests\Context\FeatureContext::class
);
$extra = $fn();
$child_env = array_filter(
	array_merge( getenv(), $extra ),
	static function ( $v ) {
		return null !== $v;
	}
);
// Print one value per line using core string functions (ext-json is not bundled in core on PHP 7.2-7.4).
$child_code = 'echo sys_get_temp_dir() . "\n" . ini_get( "user_agent" );';
$cmd = version_compare( PHP_VERSION, '7.4', '>=' )
	? [ PHP_BINARY, '-r', $child_code ]
	: escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $child_code );
$p = proc_open( $cmd, [ 1 => [ 'pipe', 'w' ] ], $pipes, null, $child_env );
$out = stream_get_contents( $pipes[1] );
fclose( $pipes[1] );
proc_close( $p );
echo $out;
PHP;

			$worker_cmd = wp_cli_tests_behat_command_args( [], $isolated_real );
			$args       = [ PHP_BINARY, $worker_cmd[1], $worker_cmd[2], '-r', $probe, '--', $autoload ];
			$command    = version_compare( PHP_VERSION, '7.4', '>=' )
				? $args
				: wp_cli_tests_proc_open_command( implode( ' ', array_map( 'escapeshellarg', $args ) ) );

			$env = getenv();
			if ( DIRECTORY_SEPARATOR === '\\' ) {
				foreach ( array_keys( $env ) as $key ) {
					if ( in_array( strtoupper( (string) $key ), [ 'TMPDIR', 'TEMP', 'TMP', 'PHPRC', 'PHP_INI_SCAN_DIR', 'XDEBUG_HANDLER_SETTINGS' ], true ) ) {
						unset( $env[ $key ] );
					}
				}
			} else {
				unset( $env['PHPRC'], $env['PHP_INI_SCAN_DIR'], $env['XDEBUG_HANDLER_SETTINGS'] );
			}
			// Simulate composer/xdebug-handler restart passed through proc_open() (which drops empty
			// PHP_INI_SCAN_DIR) with WP_CLI_TEST_PHP_TUNING=off: PHPRC matches $restart[0], while
			// the original scan dir and host PHPRC live in XDEBUG_HANDLER_SETTINGS.
			$env['PHPRC']                   = $restart_ini;
			$env['XDEBUG_HANDLER_SETTINGS'] = $restart_ini . '|1|' . $orig_scan_real . '|' . $custom_ini . '|*|';
			$env['TMPDIR']                  = $isolated_real;
			$env['TEMP']                    = $isolated_real;
			$env['TMP']                     = $isolated_real;

			// Pre-create an unwritable scan dir in the nearest ancestor to verify fallback to
			// a writable parent candidate instead of throwing.
			$key               = substr( md5( $isolated_real ), 0, 8 );
			$blocked_scan_dir  = $root . DIRECTORY_SEPARATOR . "wp-cli-test-php-temp-dir-{$key}";
			$blocked_created   = false;
			$fallback_scan_dir = null;
			if ( DIRECTORY_SEPARATOR !== '\\' && ( ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) ) {
				mkdir( $blocked_scan_dir, 0555, true );
				$blocked_created   = true;
				$fallback_scan_dir = dirname( $root ) . DIRECTORY_SEPARATOR . "wp-cli-test-php-temp-dir-{$key}";
			}

			try {
				$process = proc_open(
					$command,
					[
						1 => [ 'pipe', 'w' ],
						2 => [ 'pipe', 'w' ],
					],
					$pipes,
					null,
					$env
				);
				$this->assertIsResource( $process );
				$stdout = (string) stream_get_contents( $pipes[1] );
				$stderr = (string) stream_get_contents( $pipes[2] );
				fclose( $pipes[1] );
				fclose( $pipes[2] );
				$this->assertSame( 0, proc_close( $process ), $stderr );

				$decoded = explode( "\n", $stdout );
				$this->assertCount( 2, $decoded, "Unexpected output: {$stdout} (stderr: {$stderr})" );
				$this->assertSame( $isolated_real, realpath( (string) $decoded[0] ), "Child PHP resolved '{$decoded[0]}' instead of '{$isolated_real}'." );
				$this->assertSame( 'wp-cli-scan-marker', $decoded[1], 'Original PHP_INI_SCAN_DIR from XDEBUG_HANDLER_SETTINGS must be preserved.' );
			} finally {
				if ( $blocked_created && is_dir( $blocked_scan_dir ) ) {
					chmod( $blocked_scan_dir, 0755 );
				}
				if ( null !== $fallback_scan_dir && is_dir( $fallback_scan_dir ) ) {
					$this->remove_dir( $fallback_scan_dir );
				}
			}
		} finally {
			$this->remove_dir( $root );
		}
	}

	public function test_parallel_workers_run_every_scenario_once(): void {
		$this->set_up_temp_project();
		$expected = $this->write_features();

		$fixture_failures = $this->runner_tmp_dir . DIRECTORY_SEPARATOR . 'wp-cli-test-parallel-failures.scenarios';
		file_put_contents( $fixture_failures, "features/a.feature:3\n" );

		$result = $this->run_runner( 2 );
		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( sprintf( 'Running %d scenarios in 2 parallel workers.', count( $expected ) ), $result['output'] );
		$this->assertStringContainsString( '--- Worker 0', $result['output'] );
		$this->assertStringContainsString( '--- Worker 1', $result['output'] );
		$this->assertFileDoesNotExist( $fixture_failures );

		$worker0 = $this->get_scenario_list( 'worker-0.scenarios' );
		$worker1 = $this->get_scenario_list( 'worker-1.scenarios' );

		$this->assertNotEmpty( $worker0 );
		$this->assertNotEmpty( $worker1 );
		$this->assertDirectoryExists( $this->get_base_dir() . DIRECTORY_SEPARATOR . 'worker-1' );

		// Shared-resource scenario (PHP built-in web server in a.feature) must stay on worker 0.
		$server_path = null;
		foreach ( (array) file( $this->temp_dir . '/features/a.feature' ) as $number => $line ) {
			if ( false !== strpos( (string) $line, 'Scenario: Server' ) ) {
				$server_path = 'features/a.feature:' . ( $number + 1 );
				break;
			}
		}
		$this->assertNotNull( $server_path );
		$this->assertContains( $server_path, $worker0 );
		$this->assertNotContains( $server_path, $worker1 );

		$combined = array_merge( $worker0, $worker1 );
		sort( $combined );
		$this->assertSame( $expected, $combined );
	}

	public function test_shards_run_every_scenario_once(): void {
		$this->set_up_temp_project();
		$expected = $this->write_features();

		$picked = [];
		for ( $index = 1; $index <= 3; $index++ ) {
			$result = $this->run_shard( "{$index}/3" );
			$this->assertSame( 0, $result['exit_code'], $result['output'] );

			$shard = $this->get_shard_scenarios();
			$this->assertNotEmpty( $shard, "Shard {$index} of 3 got no scenarios." );
			$this->assertStringContainsString( sprintf( 'Running shard %d of 3, with %d of %d scenarios.', $index, count( $shard ), count( $expected ) ), $result['output'] );

			$picked = array_merge( $picked, $shard );
		}

		sort( $picked );
		$this->assertSame( $expected, $picked );
	}

	public function test_shards_are_balanced_by_cost(): void {
		$this->set_up_temp_project();
		$this->write_feature(
			'install.feature',
			[
				'Install one' => [ 'Given a WP install' ],
				'Install two' => [ 'Given a WP install' ],
			]
		);
		$this->write_feature(
			'cheap.feature',
			[
				'Cheap one'   => [ 'Given an empty directory' ],
				'Cheap two'   => [ 'Given an empty directory' ],
				'Cheap three' => [ 'Given an empty directory' ],
				'Cheap four'  => [ 'Given an empty directory' ],
			]
		);

		// The two installations are the most expensive by far, so each shard gets one of them.
		foreach ( [ '1/2', '2/2' ] as $shard ) {
			$this->run_shard( $shard );
			$installs = array_filter(
				$this->get_shard_scenarios(),
				static function ( $path ) {
					return false !== strpos( $path, 'install.feature' );
				}
			);
			$this->assertCount( 1, $installs, "Shard {$shard}" );
		}
	}

	public function test_shard_without_scenarios_succeeds(): void {
		$this->set_up_temp_project();
		$this->write_feature( 'only.feature', [ 'The only one' => [ 'Given an empty directory' ] ] );

		$result = $this->run_shard( '2/2' );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Running shard 2 of 2, with 0 of 1 scenarios.', $result['output'] );
		$this->assertSame( [], $this->get_shard_scenarios() );
	}

	public function test_invalid_shard_runs_all_scenarios(): void {
		$this->set_up_temp_project();
		$this->write_features();

		$result = $this->run_shard( '3/2' );

		$this->assertStringContainsString( 'WP_CLI_TEST_SHARD is not of the form <index>/<total>', $result['output'] );
		$this->assertStringNotContainsString( 'Running shard', $result['output'] );
	}

	public function test_selected_scenarios_ignore_the_shard(): void {
		$this->set_up_temp_project();
		$this->write_features();

		$result = $this->run_shard( '1/3', [ 'features/a.feature' ] );

		$this->assertStringNotContainsString( 'Running shard', $result['output'] );
	}

	public function test_small_suite_auto_skips_docker_and_falls_back_to_host_parallel(): void {
		$this->init_temp_project( true );
		$this->write_small_suite();
		$bin_dir = $this->write_fake_docker();

		$result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'is below the Docker threshold (1200). Running the scenarios without Docker.', $result['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $result['output'] );
		$this->assertStringContainsString( 'Running 4 scenarios in 2 parallel workers.', $result['output'] );
		$this->assertStringNotContainsString( 'in Docker containers', $result['output'] );
	}

	public function test_large_suite_auto_keeps_docker_enabled(): void {
		$this->init_temp_project( true );
		$this->write_large_suite();
		$bin_dir = $this->write_fake_docker();

		$result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);

		$this->assertStringNotContainsString( 'is below the Docker threshold', $result['output'] );
		$this->assertStringContainsString( 'FAKE_DOCKER_BUILD', $result['output'] );
	}

	public function test_small_suite_docker_force_never_skips(): void {
		$this->init_temp_project( true );
		$this->write_small_suite();
		$bin_dir = $this->write_fake_docker();

		$result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => '1',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);

		$this->assertSame( 1, $result['exit_code'], $result['output'] );
		$this->assertStringNotContainsString( 'is below the Docker threshold', $result['output'] );
		$this->assertStringContainsString( 'FAKE_DOCKER_BUILD', $result['output'] );
		$this->assertStringContainsString( 'Error: The containers could not be prepared.', $result['output'] );
	}

	public function test_min_cost_env_override_and_zero_disables_threshold(): void {
		$this->init_temp_project( true );
		$this->write_small_suite(); // Total cost is 4 (4 scenarios x 1 step).
		$bin_dir = $this->write_fake_docker();

		// 0 disables the threshold.
		$disabled = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'          => 'auto',
				'WP_CLI_TEST_DOCKER_MIN_COST' => '0',
				'WP_CLI_TEST_PARALLEL'        => '2',
				'WP_CLI_TEST_DBTYPE'          => 'sqlite',
			],
			$bin_dir
		);
		$this->assertStringNotContainsString( 'is below the Docker threshold', $disabled['output'] );
		$this->assertStringContainsString( 'FAKE_DOCKER_BUILD', $disabled['output'] );

		// Threshold below suite cost keeps Docker.
		$below = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'          => 'auto',
				'WP_CLI_TEST_DOCKER_MIN_COST' => '4',
				'WP_CLI_TEST_PARALLEL'        => '2',
				'WP_CLI_TEST_DBTYPE'          => 'sqlite',
			],
			$bin_dir
		);
		$this->assertStringNotContainsString( 'is below the Docker threshold', $below['output'] );
		$this->assertStringContainsString( 'FAKE_DOCKER_BUILD', $below['output'] );

		// Threshold above suite cost skips Docker.
		$above = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'          => 'auto',
				'WP_CLI_TEST_DOCKER_MIN_COST' => '5',
				'WP_CLI_TEST_PARALLEL'        => '2',
				'WP_CLI_TEST_DBTYPE'          => 'sqlite',
			],
			$bin_dir
		);
		$this->assertSame( 0, $above['exit_code'], $above['output'] );
		$this->assertStringContainsString( 'Suite cost (4) is below the Docker threshold (5). Running the scenarios without Docker.', $above['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $above['output'] );
		$this->assertStringContainsString( 'Running 4 scenarios in 2 parallel workers.', $above['output'] );
	}

	public function test_invalid_min_cost_warns_and_uses_default(): void {
		$this->init_temp_project( true );
		$this->write_small_suite();
		$bin_dir = $this->write_fake_docker();

		$result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'          => 'auto',
				'WP_CLI_TEST_DOCKER_MIN_COST' => 'not-a-number',
				'WP_CLI_TEST_PARALLEL'        => '2',
				'WP_CLI_TEST_DBTYPE'          => 'sqlite',
			],
			$bin_dir
		);

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Warning: WP_CLI_TEST_DOCKER_MIN_COST is not a non-negative integer, using the default (1200).', $result['output'] );
		$this->assertSame( 1, substr_count( $result['output'], 'WP_CLI_TEST_DOCKER_MIN_COST is not a non-negative integer' ), $result['output'] );
		$this->assertStringContainsString( 'Suite cost (4) is below the Docker threshold (1200). Running the scenarios without Docker.', $result['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $result['output'] );
	}

	public function test_small_suite_mysql_falls_back_to_host_parallel_when_worker_db_permitted(): void {
		$this->init_temp_project( true );
		$this->write_small_suite();
		$bin_dir = $this->write_fake_docker();
		$this->write_fake_mysql( $bin_dir, true );

		$result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'mysql',
			],
			$bin_dir
		);

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Suite cost (4) is below the Docker threshold (1200). Running the scenarios without Docker.', $result['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $result['output'] );
		$this->assertStringNotContainsString( 'cannot create the databases of parallel workers', $result['output'] );
		$this->assertStringContainsString( 'Running 4 scenarios in 2 parallel workers.', $result['output'] );
		$this->assertStringNotContainsString( 'in Docker containers', $result['output'] );
	}

	public function test_small_suite_mysql_falls_back_to_serial_when_worker_db_denied(): void {
		$this->init_temp_project( true );
		$this->write_small_suite();
		$bin_dir = $this->write_fake_docker();
		$this->write_fake_mysql( $bin_dir, false );

		$result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'mysql',
			],
			$bin_dir
		);

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Suite cost (4) is below the Docker threshold (1200). Running the scenarios without Docker.', $result['output'] );
		$this->assertStringContainsString( 'The test user cannot create the databases of parallel workers, running the scenarios one after the other.', $result['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $result['output'] );
		$this->assertStringNotContainsString( 'Running 4 scenarios in ', $result['output'] );
		$this->assertStringContainsString( '4 scenarios (4 passed)', $result['output'] );
	}

	public function test_small_shard_auto_skips_docker_without_duplicate_shard_banner(): void {
		$this->init_temp_project( true );
		$this->write_small_suite();
		$bin_dir = $this->write_fake_docker();

		$result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_SHARD'    => '1/2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Suite cost (2) is below the Docker threshold (1200). Running the scenarios without Docker.', $result['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $result['output'] );
		$this->assertSame( 1, substr_count( $result['output'], 'Running shard 1 of 2, with 2 of 4 scenarios.' ), $result['output'] );
		$this->assertStringContainsString( 'Running 2 scenarios in 2 parallel workers.', $result['output'] );
	}

	public function test_small_rerun_auto_skips_docker_and_runs_failed_scenarios(): void {
		$this->init_temp_project( true );
		$expensive_steps = array_fill( 0, 25, 'Given a WP install with Composer' );
		$outline_steps   = implode( "\n    ", array_fill( 0, 24, 'Given a WP install with Composer' ) );
		$this->write_feature(
			'rerun.feature',
			[
				'Cheap'     => [ 'Given an empty directory' ],
				'Expensive' => $expensive_steps,
			],
			"  Scenario Outline: Expensive outline\n    {$outline_steps}\n    When I run `<cmd>`\n\n    Examples:\n      | cmd         |\n      | cli info    |\n      | cli version |\n"
		);
		$bin_dir       = $this->write_fake_docker();
		$failures_file = $this->child_tmp_dir . '/wp-cli-test-parallel-failures.scenarios';

		// Locate exact line numbers of each scenario and outline example row.
		$lines               = (array) file( $this->temp_dir . '/features/rerun.feature', FILE_IGNORE_NEW_LINES );
		$cheap_line          = null;
		$expensive_line      = null;
		$outline_example_row = null;
		foreach ( $lines as $index => $line ) {
			if ( false !== strpos( $line, 'Scenario: Cheap' ) ) {
				$cheap_line = $index + 1;
			} elseif ( false !== strpos( $line, 'Scenario: Expensive' ) ) {
				$expensive_line = $index + 1;
			} elseif ( false !== strpos( $line, '| cli info' ) ) {
				$outline_example_row = $index + 1;
			}
		}
		$this->assertNotNull( $cheap_line );
		$this->assertNotNull( $expensive_line );
		$this->assertNotNull( $outline_example_row );

		// 1. Cheap scenario rerun skips Docker and runs on host.
		file_put_contents( $failures_file, "features/rerun.feature:{$cheap_line}\n" );
		$cheap_result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun' ]
		);
		$this->assertSame( 0, $cheap_result['exit_code'], $cheap_result['output'] );
		$this->assertStringContainsString( 'Suite cost (1) is below the Docker threshold (1200). Running the scenarios without Docker.', $cheap_result['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $cheap_result['output'] );
		$this->assertStringContainsString( '1 scenario (1 passed)', $cheap_result['output'] );

		// 2. High-cost scenario (> 1200) keeps Docker enabled (would fail if cost fell back to 1).
		file_put_contents( $failures_file, "features/rerun.feature:{$expensive_line}\n" );
		$expensive_result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun' ]
		);
		$this->assertStringNotContainsString( 'is below the Docker threshold', $expensive_result['output'] );
		$this->assertStringContainsString( 'FAKE_DOCKER_BUILD', $expensive_result['output'] );

		// 3. Single high-cost Scenario Outline example row (> 1200) keeps Docker enabled.
		file_put_contents( $failures_file, "features/rerun.feature:{$outline_example_row}\n" );
		$outline_result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun' ]
		);
		$this->assertStringNotContainsString( 'is below the Docker threshold', $outline_result['output'] );
		$this->assertStringContainsString( 'FAKE_DOCKER_BUILD', $outline_result['output'] );
	}

	public function test_mixed_docker_and_host_shards_cover_eligible_scenarios_once(): void {
		$this->init_temp_project( true );
		$contents  = "Feature: mixed.feature\n\n";
		$contents .= "  @require-extension-wp_cli_nonexistent_ext\n";
		$contents .= "  Scenario: ExtOnly\n    " . implode( "\n    ", array_fill( 0, 18, 'Given a WP install with Composer' ) ) . "\n\n";
		$contents .= "  Scenario: HeavyOne\n    " . implode( "\n    ", array_fill( 0, 16, 'Given a WP install with Composer' ) ) . "\n\n";
		$contents .= "  Scenario: HeavyTwo\n    " . implode( "\n    ", array_fill( 0, 14, 'Given a WP install with Composer' ) ) . "\n\n";
		$contents .= "  Scenario: Light\n    " . implode( "\n    ", array_fill( 0, 4, 'Given a WP install with Composer' ) ) . "\n";
		file_put_contents( $this->temp_dir . '/features/mixed.feature', $contents );

		$lines      = (array) file( $this->temp_dir . '/features/mixed.feature', FILE_IGNORE_NEW_LINES );
		$path_by_id = [];
		foreach ( $lines as $index => $line ) {
			if ( preg_match( '/^\s*Scenario:\s*(\S+)/', $line, $match ) ) {
				$path_by_id[ $match[1] ] = 'features/mixed.feature:' . ( $index + 1 );
			}
		}

		// Under Docker (all 4 scenarios visible):
		//   Shard 1/2 gets ExtOnly (918) + Light (204) = 1122 (< 1200), but because ExtOnly is excluded
		//   on the host it must NOT skip Docker for cost (it tries Docker first, then falls back on
		//   container build failure while preserving its shard assignment).
		//   Shard 2/2 gets HeavyOne (816) + HeavyTwo (714) = 1530 (>= 1200 -> stays in Docker).
		$bin_dir = $this->write_fake_docker();

		$shard2 = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_SHARD'    => '2/2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);
		$this->assertStringNotContainsString( 'is below the Docker threshold', $shard2['output'] );
		$this->assertStringContainsString( 'FAKE_DOCKER_BUILD', $shard2['output'] );

		$shard1 = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_SHARD'    => '1/2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);
		$this->assertSame( 0, $shard1['exit_code'], $shard1['output'] );
		$this->assertStringNotContainsString( 'is below the Docker threshold', $shard1['output'] );
		$this->assertStringContainsString( 'FAKE_DOCKER_BUILD', $shard1['output'] );

		// Shard 1/2 on host must run ONLY Light (ExtOnly excluded by host; HeavyOne & HeavyTwo belong to Shard 2/2).
		$host_shard1_paths = $this->get_shard_scenarios();
		$this->assertSame( [ $path_by_id['Light'] ], $host_shard1_paths );

		// When every scenario in Shard 1/2 IS eligible on the host, cost-based fallback skips Docker directly.
		$eligible_contents = str_replace( "  @require-extension-wp_cli_nonexistent_ext\n", '', $contents );
		file_put_contents( $this->temp_dir . '/features/mixed.feature', $eligible_contents );
		$shard1_eligible = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_SHARD'    => '1/2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);
		$this->assertSame( 0, $shard1_eligible['exit_code'], $shard1_eligible['output'] );
		$this->assertStringContainsString( 'Suite cost (1122) is below the Docker threshold (1200). Running the scenarios without Docker.', $shard1_eligible['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $shard1_eligible['output'] );

		// Confirm union of Shard 1/2 (host) and Shard 2/2 (Docker) covers every host-eligible scenario exactly once.
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';
		$docker_scenarios = [
			[
				'path'   => $path_by_id['ExtOnly'],
				'cost'   => 918,
				'shared' => false,
			],
			[
				'path'   => $path_by_id['HeavyOne'],
				'cost'   => 816,
				'shared' => false,
			],
			[
				'path'   => $path_by_id['HeavyTwo'],
				'cost'   => 714,
				'shared' => false,
			],
			[
				'path'   => $path_by_id['Light'],
				'cost'   => 204,
				'shared' => false,
			],
		];

		$docker_shard2_paths = array_column( wp_cli_tests_pick_shard( $docker_scenarios, 2, 2 ), 'path' );
		$this->assertSame( [ $path_by_id['HeavyOne'], $path_by_id['HeavyTwo'] ], $docker_shard2_paths );

		$combined = array_merge( $host_shard1_paths, $docker_shard2_paths );
		sort( $combined );
		$expected_eligible = [ $path_by_id['HeavyOne'], $path_by_id['HeavyTwo'], $path_by_id['Light'] ];
		sort( $expected_eligible );
		$this->assertSame( $expected_eligible, $combined );

		// Temporary shard-preservation file must be cleaned up.
		$leftover = glob( $this->child_tmp_dir . '/wp-cli-test-shard-*' );
		$this->assertEmpty( $leftover );
	}

	public function test_all_shared_suite_skips_empty_worker_buckets_on_host_fallback(): void {
		$this->init_temp_project( true );
		$this->write_feature(
			'shared.feature',
			[
				'Server one' => [ 'Given a PHP built-in web server' ],
				'Server two' => [ 'Given a PHP built-in web server' ],
			]
		);
		$bin_dir = $this->write_fake_docker();

		$result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Suite cost (2) is below the Docker threshold (1200). Running the scenarios without Docker.', $result['output'] );
		$this->assertStringContainsString( '2 scenarios (2 passed)', $result['output'] );
		$this->assertFileDoesNotExist( $this->get_base_dir() . '/worker-1.scenarios' );

		// Mixed 2 shared + 1 independent with 4 requested workers collapses to 2 non-empty workers.
		$this->write_feature(
			'indep.feature',
			[
				'Independent' => [ 'Given an empty directory' ],
			]
		);

		$mixed = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '4',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);

		$this->assertSame( 0, $mixed['exit_code'], $mixed['output'] );
		$this->assertStringContainsString( 'Running 3 scenarios in 2 parallel workers.', $mixed['output'] );
		$this->assertFileDoesNotExist( $this->get_base_dir() . '/worker-2.scenarios' );
		$this->assertFileDoesNotExist( $this->get_base_dir() . '/worker-3.scenarios' );
	}

	public function test_consecutive_failing_reruns_preserve_remaining_failures(): void {
		$this->init_temp_project( true );
		$this->write_feature(
			'flaky.feature',
			[
				'FailOne' => [ 'Given a step that fails while "fail-one.flag" exists' ],
				'FailTwo' => [ 'Given a step that fails while "fail-two.flag" exists' ],
				'Pass'    => [ 'Given an empty directory' ],
			]
		);
		$bin_dir       = $this->write_fake_docker();
		$failures_file = $this->child_tmp_dir . '/wp-cli-test-parallel-failures.scenarios';

		file_put_contents( $this->temp_dir . '/fail-one.flag', '1' );
		file_put_contents( $this->temp_dir . '/fail-two.flag', '1' );

		// Initial parallel host run fails FailOne and FailTwo.
		$initial = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);
		$this->assertSame( 1, $initial['exit_code'], $initial['output'] );
		$this->assertFileExists( $failures_file );
		$recorded = array_values( array_filter( explode( "\n", (string) file_get_contents( $failures_file ) ) ) );
		$this->assertCount( 2, $recorded );

		// Fix FailOne; FailTwo still fails on first rerun.
		unlink( $this->temp_dir . '/fail-one.flag' );
		$rerun1 = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun' ]
		);
		$this->assertSame( 1, $rerun1['exit_code'], $rerun1['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $rerun1['output'] );
		$this->assertFileExists( $failures_file );
		$remaining = array_values( array_filter( explode( "\n", (string) file_get_contents( $failures_file ) ) ) );
		$this->assertCount( 1, $remaining, 'Failures file must retain only the remaining failing scenario.' );

		// Second rerun runs ONLY FailTwo and still preserves the failures file on failure.
		$rerun2 = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun' ]
		);
		$this->assertSame( 1, $rerun2['exit_code'], $rerun2['output'] );
		$this->assertStringContainsString( '1 scenario (1 failed)', $rerun2['output'] );
		$this->assertFileExists( $failures_file );

		// Fix FailTwo; third rerun passes and clears the failures file.
		unlink( $this->temp_dir . '/fail-two.flag' );
		$rerun3 = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun' ]
		);
		$this->assertSame( 0, $rerun3['exit_code'], $rerun3['output'] );
		$this->assertStringContainsString( '1 scenario (1 passed)', $rerun3['output'] );
		$this->assertFileDoesNotExist( $failures_file );
	}

	public function test_rerun_under_auto_after_serial_host_failure_uses_host_rerun_cache(): void {
		$this->init_temp_project( true );
		$this->write_feature(
			'serial.feature',
			[
				'Passing' => [ 'Given an empty directory' ],
				'Failing' => [ 'Given a step that fails while "fail-serial.flag" exists' ],
			]
		);
		$bin_dir = $this->write_fake_docker();
		$this->write_fake_mysql( $bin_dir, false );

		file_put_contents( $this->temp_dir . '/fail-serial.flag', '1' );

		// Initial run falls back to serial host execution (worker DB denied) and fails Failing.
		$initial = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'mysql',
			],
			$bin_dir
		);
		$this->assertSame( 1, $initial['exit_code'], $initial['output'] );
		$this->assertFileDoesNotExist( $this->child_tmp_dir . '/wp-cli-test-parallel-failures.scenarios' );

		// Fix the failure and rerun with WP_CLI_TEST_DOCKER=auto.
		unlink( $this->temp_dir . '/fail-serial.flag' );
		$rerun = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'mysql',
			],
			$bin_dir,
			[ '--rerun' ]
		);
		$this->assertSame( 0, $rerun['exit_code'], $rerun['output'] );
		$this->assertStringContainsString( 'A rerun without a parallel failures list uses the host rerun cache. Running the scenarios without Docker.', $rerun['output'] );
		$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $rerun['output'] );
		$this->assertStringContainsString( '1 scenario (1 passed)', $rerun['output'] );
	}

	public function test_user_tags_filter_reduces_suite_cost_for_docker_threshold(): void {
		$this->init_temp_project( true );
		$contents = "Feature: tagged.feature\n";
		for ( $i = 1; $i <= 25; $i++ ) {
			$contents .= "\n  @slow\n  Scenario: Slow {$i}\n    Given a WP install with Composer\n";
		}
		$contents .= "\n  @require-sqlite\n  Scenario: Fast sqlite one\n    Given an empty directory\n";
		$contents .= "\n  @require-sqlite\n  Scenario: Fast sqlite two\n    Given an empty directory\n";
		file_put_contents( $this->temp_dir . '/features/tagged.feature', $contents );

		$bin_dir = $this->write_fake_docker();

		foreach ( [ [ '--tags=@require-sqlite' ], [ '--tags', '@require-sqlite' ] ] as $tag_args ) {
			$result = $this->run_behat_runner(
				[
					'WP_CLI_TEST_DOCKER'   => 'auto',
					'WP_CLI_TEST_PARALLEL' => '2',
					'WP_CLI_TEST_DBTYPE'   => 'sqlite',
				],
				$bin_dir,
				$tag_args
			);

			$this->assertSame( 0, $result['exit_code'], $result['output'] );
			$this->assertStringContainsString( 'Suite cost (2) is below the Docker threshold (1200). Running the scenarios without Docker.', $result['output'] );
			$this->assertStringNotContainsString( 'FAKE_DOCKER_BUILD', $result['output'] );
			$this->assertStringContainsString( 'Running 2 scenarios in 2 parallel workers.', $result['output'] );
		}
	}

	public function test_docker_fallback_does_not_duplicate_banners_or_step_summary(): void {
		$this->init_temp_project( true );
		$contents  = "Feature: summary.feature\n";
		$contents .= "\n  @require-mysql\n  Scenario: Mysql only\n    Given an empty directory\n";
		$contents .= "\n  Scenario: First\n    Given an empty directory\n";
		$contents .= "\n  Scenario: Second\n    Given an empty directory\n";
		file_put_contents( $this->temp_dir . '/features/summary.feature', $contents );

		$bin_dir      = $this->write_fake_docker();
		$summary_file = $this->child_tmp_dir . '/step-summary.md';
		file_put_contents( $summary_file, '' );

		$result = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
				'GITHUB_STEP_SUMMARY'  => $summary_file,
			],
			$bin_dir
		);

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( 1, substr_count( $result['output'], "WP_CLI_TEST_DBTYPE is set to 'sqlite', skipping database check." ), $result['output'] );
		$this->assertSame( 1, substr_count( $result['output'], 'Not running 1 of 3 scenarios:' ), $result['output'] );
		$this->assertStringContainsString( 'Running 2 scenarios in 2 parallel workers.', $result['output'] );

		$summary = (string) file_get_contents( $summary_file );
		$this->assertSame( 1, substr_count( $summary, '@require-mysql' ), $summary );
	}

	public function test_rerun_only_consumes_recorded_parallel_failures(): void {
		$this->init_temp_project( true );
		$this->write_feature(
			'rerun-only.feature',
			[
				'FailOne' => [ 'Given a step that fails while "fail-ro.flag" exists' ],
				'PassOne' => [ 'Given an empty directory' ],
			]
		);
		$bin_dir       = $this->write_fake_docker();
		$failures_file = $this->child_tmp_dir . '/wp-cli-test-parallel-failures.scenarios';

		file_put_contents( $this->temp_dir . '/fail-ro.flag', '1' );

		$initial = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);
		$this->assertSame( 1, $initial['exit_code'], $initial['output'] );
		$this->assertFileExists( $failures_file );

		// --rerun-only must execute the recorded failure (and fail while flag remains), NOT say "No failure found".
		$rerun_fail = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun-only' ]
		);
		$this->assertSame( 1, $rerun_fail['exit_code'], $rerun_fail['output'] );
		$this->assertStringContainsString( '1 scenario (1 failed)', $rerun_fail['output'] );
		$this->assertFileExists( $failures_file );

		unlink( $this->temp_dir . '/fail-ro.flag' );
		$rerun_pass = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun-only' ]
		);
		$this->assertSame( 0, $rerun_pass['exit_code'], $rerun_pass['output'] );
		$this->assertStringContainsString( '1 scenario (1 passed)', $rerun_pass['output'] );
		$this->assertFileDoesNotExist( $failures_file );
	}

	public function test_serial_fallback_clears_stale_parallel_failures_file(): void {
		$this->init_temp_project( true );
		$this->write_feature(
			'stale.feature',
			[
				'ScenarioA' => [ 'Given a step that fails while "fail-a.flag" exists' ],
				'ScenarioB' => [ 'Given a step that fails while "fail-b.flag" exists' ],
			]
		);
		$bin_dir       = $this->write_fake_docker();
		$failures_file = $this->child_tmp_dir . '/wp-cli-test-parallel-failures.scenarios';

		// Run 1: parallel run fails ScenarioA and writes parallel failures file.
		file_put_contents( $this->temp_dir . '/fail-a.flag', '1' );
		$run1 = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '2',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);
		$this->assertSame( 1, $run1['exit_code'], $run1['output'] );
		$this->assertFileExists( $failures_file );

		// Run 2: fix ScenarioA, break ScenarioB, and run serially (WP_CLI_TEST_PARALLEL=1).
		unlink( $this->temp_dir . '/fail-a.flag' );
		file_put_contents( $this->temp_dir . '/fail-b.flag', '1' );
		$run2 = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '1',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir
		);
		$this->assertSame( 1, $run2['exit_code'], $run2['output'] );
		$this->assertFileDoesNotExist( $failures_file );

		// Run 3: --rerun must execute ScenarioB (failing), not stale ScenarioA (passing).
		$run3 = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '1',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun' ]
		);
		$this->assertSame( 1, $run3['exit_code'], $run3['output'] );
		$this->assertStringContainsString( '1 scenario (1 failed)', $run3['output'] );
	}

	public function test_single_worker_shard_rerun_preserves_shard_failures(): void {
		$this->init_temp_project( true );
		$this->write_feature(
			'sharded.feature',
			[
				'One'   => [ 'Given a step that fails while "fail-shard.flag" exists' ],
				'Two'   => [ 'Given an empty directory' ],
				'Three' => [ 'Given an empty directory' ],
				'Four'  => [ 'Given an empty directory' ],
			]
		);
		$bin_dir       = $this->write_fake_docker();
		$failures_file = $this->child_tmp_dir . '/wp-cli-test-parallel-failures.scenarios';

		file_put_contents( $this->temp_dir . '/fail-shard.flag', '1' );

		// Find which shard owns the failing scenario.
		$shard_index = null;
		for ( $i = 1; $i <= 2; $i++ ) {
			$res = $this->run_behat_runner(
				[
					'WP_CLI_TEST_DOCKER'   => 'auto',
					'WP_CLI_TEST_PARALLEL' => '1',
					'WP_CLI_TEST_SHARD'    => "{$i}/2",
					'WP_CLI_TEST_DBTYPE'   => 'sqlite',
				],
				$bin_dir
			);
			if ( 1 === $res['exit_code'] ) {
				$shard_index = $i;
				break;
			}
		}
		$this->assertNotNull( $shard_index, 'One of the two shards must fail.' );
		$this->assertFileExists( $failures_file );

		// --rerun-only must execute only the single failing scenario, not both shards or zero tests.
		$rerun = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '1',
				'WP_CLI_TEST_SHARD'    => "{$shard_index}/2",
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun-only' ]
		);
		$this->assertSame( 1, $rerun['exit_code'], $rerun['output'] );
		$this->assertStringContainsString( '1 scenario (1 failed)', $rerun['output'] );
	}

	public function test_rerun_retains_docker_when_failure_is_excluded_on_host(): void {
		$this->init_temp_project( true );
		$contents  = "Feature: docker-only.feature\n";
		$contents .= "\n  Scenario: Host compatible\n    Given an empty directory\n";
		$contents .= "\n  @require-extension-nonexistent_ext_for_test\n  Scenario: Docker only\n    Given an empty directory\n";
		file_put_contents( $this->temp_dir . '/features/docker-only.feature', $contents );

		$host_behat_args = [ '--tags=~@require-extension-nonexistent_ext_for_test' ];
		$cwd             = getcwd();
		chdir( $this->temp_dir );
		try {
			$this->assertFalse(
				wp_cli_tests_selection_requires_docker(
					[ 'features/docker-only.feature:3' ],
					'features',
					$host_behat_args,
					[]
				)
			);
			$this->assertTrue(
				wp_cli_tests_selection_requires_docker(
					[ 'features/docker-only.feature:3', 'features/docker-only.feature:7' ],
					'features',
					$host_behat_args,
					[]
				)
			);
		} finally {
			if ( false !== $cwd ) {
				chdir( $cwd );
			}
		}
	}

	public function test_tagged_outline_examples_are_filtered_and_costed_per_example(): void {
		$this->init_temp_project( true );
		$contents = <<<'GHERKIN'
Feature: Outline tags

  Scenario Outline: Split examples
    Given a WP install with Composer
    When I run `<cmd>`

    @fast
    Examples:
      | cmd    |
      | first  |

    @slow
    Examples:
      | cmd    |
      | second |
      | third  |
      | fourth |
GHERKIN;
		file_put_contents( $this->temp_dir . '/features/outline.feature', $contents . "\n" );

		$cwd = getcwd();
		chdir( $this->temp_dir );
		try {
			// Incompatible repeated tag filters across separate Examples tables must match zero scenarios.
			$both = wp_cli_tests_collect_scenarios( 'features', [ '@fast', '@slow' ] );
			$this->assertSame( [], $both );

			// Single-tag filtering must count only the matching Examples rows, not excluded rows.
			$fast_only = wp_cli_tests_collect_scenarios( 'features', [ '@fast' ] );
			$slow_only = wp_cli_tests_collect_scenarios( 'features', [ '@slow' ] );
			$this->assertCount( 1, $fast_only );
			$this->assertCount( 1, $slow_only );
			$this->assertSame( 3 * $fast_only[0]['cost'], $slow_only[0]['cost'] );
		} finally {
			if ( false !== $cwd ) {
				chdir( $cwd );
			}
		}
	}

	public function test_outline_with_mixed_host_and_docker_only_examples_requires_docker(): void {
		$this->init_temp_project( true );
		$contents = <<<'GHERKIN'
Feature: Mixed outline examples

  Scenario Outline: Mixed extension examples
    Given a step with <val>

    @require-extension-nonexistent_ext_for_test
    Examples:
      | val    |
      | docker |

    Examples:
      | val  |
      | host |
GHERKIN;
		file_put_contents( $this->temp_dir . '/features/mixed-outline.feature', $contents . "\n" );

		$host_behat_args = [ '--tags=~@require-extension-nonexistent_ext_for_test' ];
		$cwd             = getcwd();
		chdir( (string) $this->temp_dir );
		try {
			// Selecting the outline header line must retain Docker because one Examples table is excluded on the host.
			$this->assertTrue(
				wp_cli_tests_selection_requires_docker(
					[ 'features/mixed-outline.feature:3' ],
					'features',
					$host_behat_args,
					[]
				)
			);
			// Selecting only the Docker-only example row retains Docker; selecting only the host row can run on the host.
			$this->assertTrue(
				wp_cli_tests_selection_requires_docker(
					[ 'features/mixed-outline.feature:9' ],
					'features',
					$host_behat_args,
					[]
				)
			);
			$this->assertFalse(
				wp_cli_tests_selection_requires_docker(
					[ 'features/mixed-outline.feature:13' ],
					'features',
					$host_behat_args,
					[]
				)
			);
		} finally {
			if ( false !== $cwd ) {
				chdir( $cwd );
			}
		}
	}

	public function test_docker_preparation_fallback_preserves_excluded_failures_and_fails(): void {
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$this->markTestSkipped( 'Docker runner fallback tests use POSIX shell scripts.' );
		}

		$this->init_temp_project( true );
		file_put_contents(
			$this->temp_dir . '/features/host-ok.feature',
			"Feature: Host passing\n\n  Scenario: Passes on host\n    Given an empty directory\n"
		);
		file_put_contents(
			$this->temp_dir . '/features/docker-only.feature',
			"Feature: Docker only\n\n  @require-extension-nonexistent_ext_for_test\n  Scenario: Needs Docker extension\n    Given an empty directory\n"
		);

		$bin_dir = $this->temp_dir . '/failing-docker-bin';
		mkdir( $bin_dir, 0777, true );
		$docker_stub = <<<'SH'
#!/bin/sh
if [ "$1" = "info" ]; then
	exit 0
fi
if [ "$1" = "version" ]; then
	echo "amd64"
	exit 0
fi
exit 1
SH;
		file_put_contents( $bin_dir . '/docker', $docker_stub . "\n" );
		chmod( $bin_dir . '/docker', 0755 );

		$failures_file = $this->child_tmp_dir . '/wp-cli-test-parallel-failures.scenarios';
		file_put_contents( $failures_file, "features/host-ok.feature:3\nfeatures/docker-only.feature:4\n" );

		$res = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'          => 'auto',
				'WP_CLI_TEST_PARALLEL'        => '2',
				'WP_CLI_TEST_DBTYPE'          => 'sqlite',
				'WP_CLI_TEST_DOCKER_MIN_COST' => '1',
			],
			$bin_dir,
			[ '--rerun' ]
		);

		$this->assertSame( 1, $res['exit_code'], $res['output'] );
		$this->assertStringContainsString( 'could not be rerun on the host', $res['output'] );
		$this->assertFileExists( $failures_file );
		$remaining = array_values( array_filter( explode( "\n", (string) file_get_contents( $failures_file ) ) ) );
		$this->assertSame( [ 'features/docker-only.feature:4' ], $remaining );
	}

	public function test_forced_docker_rerun_only_preserves_failures_when_image_build_fails(): void {
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$this->markTestSkipped( 'Docker runner fallback tests use POSIX shell scripts.' );
		}

		$this->init_temp_project( true );
		$this->write_feature(
			'failing.feature',
			[
				'Still fails' => [ 'Given a step that fails while "fail-force.flag" exists' ],
			]
		);
		file_put_contents( $this->temp_dir . '/fail-force.flag', '1' );

		$bin_dir = $this->temp_dir . '/failing-docker-bin';
		mkdir( $bin_dir, 0777, true );
		$docker_stub = <<<'SH'
#!/bin/sh
if [ "$1" = "info" ]; then
	exit 0
fi
if [ "$1" = "version" ]; then
	echo "amd64"
	exit 0
fi
exit 1
SH;
		file_put_contents( $bin_dir . '/docker', $docker_stub . "\n" );
		chmod( $bin_dir . '/docker', 0755 );

		$failures_file = $this->child_tmp_dir . '/wp-cli-test-parallel-failures.scenarios';
		file_put_contents( $failures_file, "features/failing.feature:3\n" );

		// Forced Docker rerun failing during image preparation must NOT delete the failures list.
		$forced = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => '1',
				'WP_CLI_TEST_PARALLEL' => '1',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun-only' ]
		);
		$this->assertSame( 1, $forced['exit_code'], $forced['output'] );
		$this->assertFileExists( $failures_file );
		$this->assertSame( "features/failing.feature:3\n", (string) file_get_contents( $failures_file ) );

		// A subsequent auto --rerun-only must still see and execute the recorded failure.
		$auto = $this->run_behat_runner(
			[
				'WP_CLI_TEST_DOCKER'   => 'auto',
				'WP_CLI_TEST_PARALLEL' => '1',
				'WP_CLI_TEST_DBTYPE'   => 'sqlite',
			],
			$bin_dir,
			[ '--rerun-only' ]
		);
		$this->assertSame( 1, $auto['exit_code'], $auto['output'] );
		$this->assertStringContainsString( '1 scenario (1 failed)', $auto['output'] );
	}

	/**
	 * Initialize a temporary project directory for subprocess runner tests.
	 *
	 * @param bool $with_feature_context Whether to configure FeatureContext in behat.yml so --strict --dry-run exits 0.
	 */
	private function init_temp_project( $with_feature_context = false ): void {
		$raw_temp_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-behat-parallel-', true );
		mkdir( $raw_temp_dir . DIRECTORY_SEPARATOR . 'features', 0777, true );
		mkdir( $raw_temp_dir . DIRECTORY_SEPARATOR . 'tmp', 0777, true );

		// Canonicalize immediately so Windows 8.3 short names (e.g. RUNNER~1) and
		// macOS /var symlinks match getcwd() inside the child runner.
		$real_temp_dir = realpath( $raw_temp_dir );
		$this->assertIsString( $real_temp_dir );
		$this->temp_dir = $real_temp_dir;

		$real_child_tmp = realpath( $this->temp_dir . DIRECTORY_SEPARATOR . 'tmp' );
		$this->assertIsString( $real_child_tmp );
		$this->child_tmp_dir  = $real_child_tmp;
		$this->runner_tmp_dir = $real_child_tmp;

		$contexts = "      contexts: []\n";
		if ( $with_feature_context ) {
			mkdir( $this->temp_dir . '/features/bootstrap', 0777, true );
			$context_code = PHP_VERSION_ID >= 80000
				? "<?php\nuse Behat\\Behat\\Context\\Context;\nuse Behat\\Step\\Given;\nclass DryRunContext implements Context {\n\t#[Given('/^a step that fails while \"([^\"]+)\" exists\$/')]\n\tpublic function fail_if_flag( \$flag ) {\n\t\tif ( file_exists( getcwd() . '/' . \$flag ) ) {\n\t\t\tthrow new \\RuntimeException( 'Flag ' . \$flag . ' exists.' );\n\t\t}\n\t}\n\t#[Given('/^(?!a step that fails while \").*\$/')]\n\tpublic function any_step() {}\n}\n"
				: "<?php\nuse Behat\\Behat\\Context\\Context;\nclass DryRunContext implements Context {\n\t/**\n\t * @Given /^a step that fails while \"([^\"]+)\" exists\$/\n\t */\n\tpublic function fail_if_flag( \$flag ) {\n\t\tif ( file_exists( getcwd() . '/' . \$flag ) ) {\n\t\t\tthrow new \\RuntimeException( 'Flag ' . \$flag . ' exists.' );\n\t\t}\n\t}\n\t/**\n\t * @Given /^(?!a step that fails while \").*\$/\n\t */\n\tpublic function any_step() {}\n}\n";
			file_put_contents( $this->temp_dir . '/features/bootstrap/DryRunContext.php', $context_code );
			$contexts = "      contexts:\n        - DryRunContext\n";
		}
		file_put_contents( $this->temp_dir . DIRECTORY_SEPARATOR . 'behat.yml', "default:\n  suites:\n    default:\n{$contexts}" );

		// The runner loads the Gherkin parser and Behat from the project it runs in.
		$vendor = dirname( dirname( __DIR__ ) ) . DIRECTORY_SEPARATOR . 'vendor';
		if ( ! @symlink( $vendor, $this->temp_dir . DIRECTORY_SEPARATOR . 'vendor' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Skipped below.
			$this->markTestSkipped( 'The vendor directory cannot be linked into the temporary project.' );
		}
	}

	/**
	 * Save and update an environment variable for the current process.
	 *
	 * @param string       $name
	 * @param string|false $value False to unset.
	 */
	private function set_env( $name, $value ): void {
		if ( ! array_key_exists( $name, $this->saved_env ) ) {
			$this->saved_env[ $name ] = getenv( $name );
		}

		if ( false === $value ) {
			putenv( $name );
		} else {
			putenv( "{$name}={$value}" );
		}
	}

	/**
	 * Write a small suite (4 scenarios, total cost 4) with valid FeatureContext steps.
	 */
	private function write_small_suite(): void {
		$this->write_feature(
			'small.feature',
			[
				'One'   => [ 'Given an empty directory' ],
				'Two'   => [ 'Given an empty directory' ],
				'Three' => [ 'Given an empty directory' ],
				'Four'  => [ 'Given an empty directory' ],
			]
		);
	}

	/**
	 * Write a large suite whose total cost exceeds WP_CLI_TESTS_DOCKER_MIN_COST (1200).
	 */
	private function write_large_suite(): void {
		$scenarios = [];
		// Each scenario has 1 step + 10 (WP install) + 40 (with Composer) = cost 51; 25 scenarios = cost 1275.
		for ( $i = 1; $i <= 25; $i++ ) {
			$scenarios[ "Install {$i}" ] = [ 'Given a WP install with Composer' ];
		}
		$this->write_feature( 'large.feature', $scenarios );
	}

	/**
	 * Create a fake docker executable that answers `docker info` and signals when `docker build` is reached.
	 *
	 * @return string Path to the bin directory holding the stub.
	 */
	private function write_fake_docker(): string {
		$bin_dir = $this->temp_dir . '/bin';
		if ( ! is_dir( $bin_dir ) ) {
			mkdir( $bin_dir, 0777, true );
		}

		$script = "#!/bin/sh\n"
			. "if [ \"\$1\" = \"info\" ]; then\n"
			. "  exit 0\n"
			. "fi\n"
			. "if [ \"\$1\" = \"build\" ]; then\n"
			. "  echo \"FAKE_DOCKER_BUILD\" >&2\n"
			. "  exit 1\n"
			. "fi\n"
			. "echo \"FAKE_DOCKER_OTHER: \$*\" >&2\n"
			. "exit 1\n";

		file_put_contents( $bin_dir . '/docker', $script );
		chmod( $bin_dir . '/docker', 0755 );

		return $bin_dir;
	}

	/**
	 * Create a fake mysql executable controlling whether worker DB creation (`_1`) is permitted.
	 *
	 * @param string $bin_dir         Path to the bin directory holding stubs.
	 * @param bool   $allow_worker_db Whether `CREATE DATABASE ... wp_cli_test_1` should succeed.
	 */
	private function write_fake_mysql( $bin_dir, $allow_worker_db ): void {
		$worker_exit = $allow_worker_db ? '0' : '1';
		$script      = "#!/bin/sh\n"
			. "case \"\$*\" in\n"
			. "  *\"SELECT VERSION()\"*)\n"
			. "    echo \"8.0.40\"\n"
			. "    exit 0\n"
			. "    ;;\n"
			. "  *\"_1\"*)\n"
			. "    exit {$worker_exit}\n"
			. "    ;;\n"
			. "  *\"CREATE DATABASE\"*)\n"
			. "    exit 0\n"
			. "    ;;\n"
			. "  *\"--version\"*)\n"
			. "    echo \"mysql Ver 8.0.40\"\n"
			. "    exit 0\n"
			. "    ;;\n"
			. "esac\n"
			. "exit 0\n";

		file_put_contents( $bin_dir . '/mysql', $script );
		chmod( $bin_dir . '/mysql', 0755 );
	}

	public function test_docker_context_hash_is_deterministic_and_sensitive_to_changes(): void {
		$this->set_up_temp_project();
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';

		$dir = $this->temp_dir . '/docker-context';
		mkdir( $dir . '/sub', 0777, true );
		file_put_contents( $dir . '/Dockerfile', "FROM php:8.4-cli\n" );
		file_put_contents( $dir . '/mariadb', "#!/bin/sh\nexec /usr/bin/mariadb \"$@\"\n" );
		file_put_contents( $dir . '/sub/helper.sh', "#!/bin/sh\n" );

		$initial = wp_cli_tests_docker_context_hash( $dir );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{12}$/', $initial );
		$this->assertSame( $initial, wp_cli_tests_docker_context_hash( $dir . '/' ) );

		// Changing a file's contents changes the hash, and restoring it restores the hash.
		file_put_contents( $dir . '/Dockerfile', "FROM php:8.5-cli\n" );
		$modified = wp_cli_tests_docker_context_hash( $dir );
		$this->assertNotSame( $initial, $modified );

		file_put_contents( $dir . '/Dockerfile', "FROM php:8.4-cli\n" );
		$this->assertSame( $initial, wp_cli_tests_docker_context_hash( $dir ) );

		// Renaming or adding a file changes the hash even when file contents are unchanged.
		rename( $dir . '/sub/helper.sh', $dir . '/sub/helper2.sh' );
		$this->assertNotSame( $initial, wp_cli_tests_docker_context_hash( $dir ) );

		// Default argument hashes the repository's utils/docker directory.
		$repo_docker_dir = dirname( __DIR__, 2 ) . '/utils/docker';
		$this->assertSame(
			wp_cli_tests_docker_context_hash( $repo_docker_dir ),
			wp_cli_tests_docker_context_hash()
		);
	}

	public function test_docker_php_image_tags_respect_prefix_env(): void {
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';

		$original = getenv( 'WP_CLI_TEST_DOCKER_IMAGE_PREFIX' );
		$hash     = wp_cli_tests_docker_context_hash();

		try {
			putenv( 'WP_CLI_TEST_DOCKER_IMAGE_PREFIX' );
			$default = wp_cli_tests_docker_php_image_tags( '8.4' );
			$this->assertSame( "wp-cli-tests-php:8.4-{$hash}", $default['local'] );
			$this->assertSame( "ghcr.io/wp-cli/wp-cli-tests-php:8.4-{$hash}", $default['remote'] );

			putenv( 'WP_CLI_TEST_DOCKER_IMAGE_PREFIX=ghcr.io/example/wp-cli-tests-php/' );
			$custom = wp_cli_tests_docker_php_image_tags( '8.4' );
			$this->assertSame( "wp-cli-tests-php:8.4-{$hash}", $custom['local'] );
			$this->assertSame( "ghcr.io/example/wp-cli-tests-php:8.4-{$hash}", $custom['remote'] );

			putenv( 'WP_CLI_TEST_DOCKER_IMAGE_PREFIX=' );
			$disabled = wp_cli_tests_docker_php_image_tags( '8.4' );
			$this->assertSame( "wp-cli-tests-php:8.4-{$hash}", $disabled['local'] );
			$this->assertNull( $disabled['remote'] );
		} finally {
			putenv( false === $original ? 'WP_CLI_TEST_DOCKER_IMAGE_PREFIX' : "WP_CLI_TEST_DOCKER_IMAGE_PREFIX={$original}" );
		}
	}

	public function test_workflow_docker_context_hash_matches_php_helper(): void {
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';

		$repo_root = dirname( __DIR__, 2 );
		$workflow  = (string) file_get_contents( $repo_root . '/.github/workflows/docker-images.yml' );

		$this->assertSame( 1, preg_match( "/php -r '([^']+)'/", $workflow, $matches ), 'Workflow should compute the hash via php -r.' );

		$command = version_compare( PHP_VERSION, '7.4', '>=' )
			? [ PHP_BINARY, '-r', $matches[1] ]
			: escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $matches[1] ) . ' 2>&1';
		$process = proc_open(
			$command,
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes,
			$repo_root
		);
		$this->assertIsResource( $process );

		$output = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );

		$this->assertSame( 0, proc_close( $process ), $output . $stderr );
		$this->assertSame( wp_cli_tests_docker_context_hash(), trim( $output ) );
	}

	public function test_docker_php_image_uses_local_then_pull_then_build_fallback(): void {
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$this->markTestSkipped( 'Docker image helper tests use POSIX shell stubs.' );
		}

		$this->set_up_temp_project();
		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';

		$context_dir = $this->temp_dir . '/docker-context';
		mkdir( $context_dir, 0777, true );
		file_put_contents( $context_dir . '/Dockerfile', "FROM php:8.4-cli\n" );

		$hash       = wp_cli_tests_docker_context_hash( $context_dir );
		$local_tag  = "wp-cli-tests-php:8.4-{$hash}";
		$remote_tag = "ghcr.io/wp-cli/wp-cli-tests-php:8.4-{$hash}";

		$fake_bin = $this->temp_dir . '/fake-bin';
		mkdir( $fake_bin, 0777, true );
		$log_file = $this->temp_dir . '/docker.log';

		$stub = <<<'SH'
#!/bin/sh
echo "$*" >> "$FAKE_DOCKER_LOG"
case "$1" in
	version)
		if [ -n "${FAKE_SERVER_ARCH:-}" ]; then
			echo "$FAKE_SERVER_ARCH"
			exit 0
		fi
		exit 1
		;;
	image)
		target=""
		for arg in "$@"; do
			target="$arg"
		done
		case "$target" in
			wp-cli-tests-php:*)
				if [ "${FAKE_LOCAL_INSPECT_OK:-0}" = "1" ]; then
					[ -n "${FAKE_LOCAL_ARCH:-}" ] && echo "$FAKE_LOCAL_ARCH"
					exit 0
				fi
				;;
			*)
				if [ "${FAKE_REMOTE_INSPECT_OK:-0}" = "1" ] || [ -f "${FAKE_PULLED_MARKER:-/nonexistent}" ]; then
					[ -n "${FAKE_REMOTE_ARCH:-}" ] && echo "$FAKE_REMOTE_ARCH"
					exit 0
				fi
				;;
		esac
		exit 1
		;;
	pull)
		if [ "${FAKE_PULL_OK:-0}" = "1" ]; then
			[ -n "${FAKE_PULLED_MARKER:-}" ] && : > "$FAKE_PULLED_MARKER"
			exit 0
		fi
		exit 1
		;;
	build)
		[ "${FAKE_BUILD_OK:-0}" = "1" ] && exit 0
		echo "build failed" >&2
		exit 1
		;;
esac
exit 1
SH;
		file_put_contents( $fake_bin . '/docker', $stub . "\n" );
		chmod( $fake_bin . '/docker', 0755 );

		$pulled_marker = $this->temp_dir . '/pulled.marker';

		// 1. Existing local image matching host architecture is returned immediately.
		$res = $this->run_docker_image_helper(
			$context_dir,
			$fake_bin,
			$log_file,
			[
				'FAKE_SERVER_ARCH'      => 'amd64',
				'FAKE_LOCAL_INSPECT_OK' => '1',
				'FAKE_LOCAL_ARCH'       => 'amd64',
				'FAKE_PULL_OK'          => '0',
				'FAKE_BUILD_OK'         => '0',
			]
		);
		$this->assertSame( $local_tag, $res['image'] );
		$this->assertSame(
			[
				'version --format {{.Server.Arch}}',
				"image inspect --format {{.Architecture}} {$local_tag}",
			],
			$res['calls']
		);

		// 2. Cached prebuilt remote image is reused when local image is absent.
		$res = $this->run_docker_image_helper(
			$context_dir,
			$fake_bin,
			$log_file,
			[
				'FAKE_SERVER_ARCH'       => 'amd64',
				'FAKE_LOCAL_INSPECT_OK'  => '0',
				'FAKE_REMOTE_INSPECT_OK' => '1',
				'FAKE_REMOTE_ARCH'       => 'amd64',
				'FAKE_PULL_OK'           => '0',
				'FAKE_BUILD_OK'          => '0',
			]
		);
		$this->assertSame( $remote_tag, $res['image'] );
		$this->assertSame(
			[
				'version --format {{.Server.Arch}}',
				"image inspect --format {{.Architecture}} {$local_tag}",
				"image inspect --format {{.Architecture}} {$remote_tag}",
			],
			$res['calls']
		);

		// 3. Missing local/remote image pulls prebuilt remote image for host platform without building.
		if ( file_exists( $pulled_marker ) ) {
			unlink( $pulled_marker );
		}
		$res = $this->run_docker_image_helper(
			$context_dir,
			$fake_bin,
			$log_file,
			[
				'FAKE_SERVER_ARCH'       => 'amd64',
				'FAKE_LOCAL_INSPECT_OK'  => '0',
				'FAKE_REMOTE_INSPECT_OK' => '0',
				'FAKE_REMOTE_ARCH'       => 'amd64',
				'FAKE_PULL_OK'           => '1',
				'FAKE_PULLED_MARKER'     => $pulled_marker,
				'FAKE_BUILD_OK'          => '0',
			]
		);
		$this->assertSame( $remote_tag, $res['image'] );
		$this->assertSame(
			[
				'version --format {{.Server.Arch}}',
				"image inspect --format {{.Architecture}} {$local_tag}",
				"image inspect --format {{.Architecture}} {$remote_tag}",
				"pull -q --platform linux/amd64 {$remote_tag}",
				"image inspect --format {{.Architecture}} {$remote_tag}",
			],
			$res['calls']
		);

		// 4. Architecture mismatch on pulled remote image falls back to native local build.
		if ( file_exists( $pulled_marker ) ) {
			unlink( $pulled_marker );
		}
		$res = $this->run_docker_image_helper(
			$context_dir,
			$fake_bin,
			$log_file,
			[
				'FAKE_SERVER_ARCH'       => 'arm64',
				'FAKE_LOCAL_INSPECT_OK'  => '0',
				'FAKE_REMOTE_INSPECT_OK' => '0',
				'FAKE_REMOTE_ARCH'       => 'amd64',
				'FAKE_PULL_OK'           => '1',
				'FAKE_PULLED_MARKER'     => $pulled_marker,
				'FAKE_BUILD_OK'          => '1',
			]
		);
		$this->assertSame( $local_tag, $res['image'] );
		$this->assertSame(
			[
				'version --format {{.Server.Arch}}',
				"image inspect --format {{.Architecture}} {$local_tag}",
				"image inspect --format {{.Architecture}} {$remote_tag}",
				"pull -q --platform linux/arm64 {$remote_tag}",
				"image inspect --format {{.Architecture}} {$remote_tag}",
				"build -q -t {$local_tag} --build-arg PHP_VERSION=8.4 {$context_dir}",
			],
			$res['calls']
		);

		// 5. Failed remote pull falls back seamlessly to local docker build.
		$res = $this->run_docker_image_helper(
			$context_dir,
			$fake_bin,
			$log_file,
			[
				'FAKE_SERVER_ARCH'       => 'amd64',
				'FAKE_LOCAL_INSPECT_OK'  => '0',
				'FAKE_REMOTE_INSPECT_OK' => '0',
				'FAKE_PULL_OK'           => '0',
				'FAKE_BUILD_OK'          => '1',
			]
		);
		$this->assertSame( $local_tag, $res['image'] );
		$this->assertSame(
			[
				'version --format {{.Server.Arch}}',
				"image inspect --format {{.Architecture}} {$local_tag}",
				"image inspect --format {{.Architecture}} {$remote_tag}",
				"pull -q --platform linux/amd64 {$remote_tag}",
				"build -q -t {$local_tag} --build-arg PHP_VERSION=8.4 {$context_dir}",
			],
			$res['calls']
		);

		// 6. Empty prefix skips remote inspect and pull completely.
		$res = $this->run_docker_image_helper(
			$context_dir,
			$fake_bin,
			$log_file,
			[
				'WP_CLI_TEST_DOCKER_IMAGE_PREFIX' => '',
				'FAKE_SERVER_ARCH'                => 'amd64',
				'FAKE_LOCAL_INSPECT_OK'           => '0',
				'FAKE_PULL_OK'                    => '1',
				'FAKE_BUILD_OK'                   => '1',
			]
		);
		$this->assertSame( $local_tag, $res['image'] );
		$this->assertSame(
			[
				'version --format {{.Server.Arch}}',
				"image inspect --format {{.Architecture}} {$local_tag}",
				"build -q -t {$local_tag} --build-arg PHP_VERSION=8.4 {$context_dir}",
			],
			$res['calls']
		);

		// 7. Failed pull and failed build returns null and emits diagnostic warning.
		$res = $this->run_docker_image_helper(
			$context_dir,
			$fake_bin,
			$log_file,
			[
				'FAKE_SERVER_ARCH'       => 'amd64',
				'FAKE_LOCAL_INSPECT_OK'  => '0',
				'FAKE_REMOTE_INSPECT_OK' => '0',
				'FAKE_PULL_OK'           => '0',
				'FAKE_BUILD_OK'          => '0',
			]
		);
		$this->assertStringContainsString( 'Warning: Could not build the Docker image for PHP 8.4:', $res['image'] );
		$this->assertStringContainsString( 'build failed', $res['image'] );
		$this->assertSame(
			[
				'version --format {{.Server.Arch}}',
				"image inspect --format {{.Architecture}} {$local_tag}",
				"image inspect --format {{.Architecture}} {$remote_tag}",
				"pull -q --platform linux/amd64 {$remote_tag}",
				"build -q -t {$local_tag} --build-arg PHP_VERSION=8.4 {$context_dir}",
			],
			$res['calls']
		);
	}

	/**
	 * Run wp_cli_tests_docker_php_image() with a stub docker binary on PATH.
	 *
	 * @param string                $context_dir Docker build context directory.
	 * @param string                $fake_bin    Directory holding the stub docker binary.
	 * @param string                $log_file    File where the stub logs docker invocations.
	 * @param array<string, string> $extra_env   Extra environment variables.
	 * @return array{image: string, calls: string[]}
	 */
	private function run_docker_image_helper( string $context_dir, string $fake_bin, string $log_file, array $extra_env ): array {
		if ( file_exists( $log_file ) ) {
			unlink( $log_file );
		}

		$script = dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';
		$code   = 'require $argv[1]; echo (string) wp_cli_tests_docker_php_image( "8.4", $argv[2] );';

		$env = array_merge(
			getenv(),
			[
				'PATH'            => $fake_bin . PATH_SEPARATOR . (string) getenv( 'PATH' ),
				'FAKE_DOCKER_LOG' => $log_file,
			],
			$extra_env
		);
		if ( ! array_key_exists( 'WP_CLI_TEST_DOCKER_IMAGE_PREFIX', $extra_env ) ) {
			unset( $env['WP_CLI_TEST_DOCKER_IMAGE_PREFIX'] );
		}

		$env_prefix = '';
		foreach ( $extra_env as $key => $value ) {
			if ( '' === $value ) {
				// PHP's proc_open() omits empty values from $env_vars, so pass them via the shell.
				$env_prefix .= $key . "='' ";
				unset( $env[ $key ] );
			}
		}

		$process = proc_open(
			$env_prefix . escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' -- ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $context_dir ) . ' 2>&1',
			[ 1 => [ 'pipe', 'w' ] ],
			$pipes,
			$this->temp_dir,
			$env
		);
		$this->assertIsResource( $process );

		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		$this->assertSame( 0, proc_close( $process ), $output );

		$calls = file_exists( $log_file )
			? array_values( array_filter( explode( "\n", trim( (string) file_get_contents( $log_file ) ) ) ) )
			: [];

		return [
			'image' => trim( $output ),
			'calls' => $calls,
		];
	}

	/**
	 * Write feature files with a mix of scenarios, including an outline and one using shared resources.
	 *
	 * @return string[] Paths of all scenarios, sorted.
	 */
	private function write_features(): array {
		$this->write_feature(
			'a.feature',
			[
				'First'  => [ 'Given a WP install', 'When I run `wp option get home`' ],
				'Second' => [ 'Given an empty directory' ],
				'Server' => [ 'Given a WP install', 'And a PHP built-in web server' ],
			]
		);
		$this->write_feature(
			'b.feature',
			[
				'Third'  => [ 'Given an empty directory', 'When I run `wp cli version`' ],
				'Fourth' => [ 'Given a WP install with Composer' ],
			],
			"  Scenario Outline: Fifth\n    Given an empty directory\n    When I run `wp <command>`\n\n    Examples:\n      | command    |\n      | cli info   |\n      | cli version |\n"
		);
		$this->write_feature(
			'c.feature',
			[
				'Sixth'   => [ 'Given an empty directory' ],
				'Seventh' => [ 'Given a WP install', 'When I run `wp plugin list`' ],
			]
		);

		$paths = [];
		foreach ( glob( $this->temp_dir . '/features/*.feature' ) as $file ) {
			$lines = file( $file );
			foreach ( $lines as $number => $line ) {
				if ( preg_match( '/^\s*Scenario( Outline)?:/', $line ) ) {
					$paths[] = 'features/' . basename( $file ) . ':' . ( $number + 1 );
				}
			}
		}
		sort( $paths );

		return $paths;
	}

	/**
	 * @param string                  $name      File name.
	 * @param array<string, string[]> $scenarios Steps by scenario title.
	 * @param string                  $extra     Additional Gherkin to append.
	 */
	private function write_feature( $name, array $scenarios, $extra = '' ): void {
		$contents = "Feature: {$name}\n";
		foreach ( $scenarios as $title => $steps ) {
			$contents .= "\n  Scenario: {$title}\n    " . implode( "\n    ", $steps ) . "\n";
		}
		if ( '' !== $extra ) {
			$contents .= "\n" . $extra;
		}

		file_put_contents( $this->temp_dir . '/features/' . $name, $contents );
	}

	/**
	 * Build an isolated environment for child runner processes.
	 *
	 * @param array<string, string> $overrides
	 * @param string|null           $prepend_path Optional directory to prepend to PATH.
	 * @return array<string, string>
	 */
	private function child_env( array $overrides = [], $prepend_path = null ): array {
		$env = getenv();
		unset(
			$env['WP_CLI_TEST_COVERAGE'],
			$env['WP_CLI_TEST_XDEBUG'],
			$env['WP_CLI_TEST_DOCKER'],
			$env['WP_CLI_TEST_DOCKER_MIN_COST'],
			$env['WP_CLI_TEST_DOCKER_PHP'],
			$env['WP_CLI_TEST_DOCKER_DB'],
			$env['WP_CLI_TEST_PARALLEL'],
			$env['WP_CLI_TEST_SHARD'],
			$env['WP_CLI_TEST_DBTYPE'],
			$env['WP_CLI_TEST_REQUESTED_WP_VERSION'],
			$env['WP_CLI_TEST_STRICT_REQUIREMENTS'],
			$env['BEHAT_PARAMS'],
			$env['GITHUB_STEP_SUMMARY']
		);

		$env['TMPDIR']                = (string) $this->child_tmp_dir;
		$env['TEMP']                  = (string) $this->child_tmp_dir;
		$env['TMP']                   = (string) $this->child_tmp_dir;
		$env['BEHAT_FEATURES_FOLDER'] = 'features';
		$env['WP_VERSION']            = '6.8.1';

		if ( null !== $prepend_path ) {
			$path        = isset( $env['PATH'] ) ? $env['PATH'] : '';
			$env['PATH'] = $prepend_path . PATH_SEPARATOR . $path;
		}

		return array_merge( $env, $overrides );
	}

	/**
	 * Run bin/run-behat-tests in the temporary project using the no-op DryRunContext.
	 *
	 * @param array<string, string> $env_overrides
	 * @param string|null           $prepend_path
	 * @param string[]              $extra_args
	 * @return array{output: string, exit_code: int}
	 */
	private function run_behat_runner( array $env_overrides, $prepend_path = null, array $extra_args = [] ): array {
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$this->markTestSkipped( 'Docker runner fallback tests use POSIX shell scripts.' );
		}

		$script  = dirname( dirname( __DIR__ ) ) . '/bin/run-behat-tests';
		$command = array_merge( [ $script, '--format=progress' ], $extra_args );
		$env     = $this->child_env( $env_overrides, $prepend_path );

		$process = proc_open(
			implode( ' ', array_map( 'escapeshellarg', $command ) ) . ' 2>&1',
			[ 1 => [ 'pipe', 'w' ] ],
			$pipes,
			$this->temp_dir,
			$env
		);
		$this->assertIsResource( $process );

		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );

		return [
			'output'    => $output,
			'exit_code' => proc_close( $process ),
		];
	}

	/**
	 * Create a temporary project directory with a linked vendor directory.
	 */
	private function set_up_temp_project(): void {
		$this->init_temp_project( false );
	}

	/**
	 * Run the runner with a single worker, as run-behat-tests does for a shard.
	 *
	 * @param string   $shard     Value of WP_CLI_TEST_SHARD.
	 * @param string[] $user_args Arguments passed to run-behat-tests.
	 * @return array{output: string, exit_code: int}
	 */
	private function run_shard( $shard, array $user_args = [] ): array {
		return $this->run_runner( 1, $user_args, [ 'WP_CLI_TEST_SHARD' => $shard ] );
	}

	/**
	 * Run utils/behat-parallel.php in the temporary project with --dry-run.
	 *
	 * @param int                   $workers   Number of parallel workers.
	 * @param string[]              $user_args Arguments passed to run-behat-tests.
	 * @param array<string, string> $extra_env Additional environment variables.
	 * @return array{output: string, exit_code: int}
	 */
	private function run_runner( int $workers, array $user_args = [], array $extra_env = [] ): array {
		$script = dirname( dirname( __DIR__ ) ) . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'behat-parallel.php';

		$env = getenv();
		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$override_keys = [
				'TMPDIR',
				'TEMP',
				'TMP',
				'WP_CLI_TEST_SHARD',
				'WP_CLI_TEST_DOCKER',
				'BEHAT_FEATURES_FOLDER',
				'WP_CLI_TEST_COVERAGE',
				'BEHAT_PARAMS',
			];
			foreach ( array_keys( $env ) as $key ) {
				if ( in_array( strtoupper( (string) $key ), $override_keys, true ) ) {
					unset( $env[ $key ] );
				}
			}
		} else {
			unset( $env['WP_CLI_TEST_COVERAGE'], $env['BEHAT_PARAMS'] );
		}

		$env = array_merge(
			$env,
			[
				'TMPDIR'                => (string) $this->runner_tmp_dir,
				'TEMP'                  => (string) $this->runner_tmp_dir,
				'TMP'                   => (string) $this->runner_tmp_dir,
				'WP_CLI_TEST_SHARD'     => '',
				'WP_CLI_TEST_DOCKER'    => '0',
				'BEHAT_FEATURES_FOLDER' => 'features',
			],
			$extra_env
		);

		// As run-behat-tests does for a Behat that does not read behat.yml.
		$converter_args = [ PHP_BINARY, dirname( dirname( __DIR__ ) ) . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'behat-config.php' ];
		$converter_cmd  = version_compare( PHP_VERSION, '7.4', '>=' )
			? $converter_args
			: wp_cli_tests_proc_open_command( implode( ' ', array_map( 'escapeshellarg', $converter_args ) ) );
		$converter      = proc_open(
			$converter_cmd,
			[ 1 => [ 'pipe', 'w' ] ],
			$converter_pipes,
			$this->temp_dir,
			$env
		);
		$this->assertIsResource( $converter );
		$params = (string) stream_get_contents( $converter_pipes[1] );
		fclose( $converter_pipes[1] );
		$this->assertSame( 0, proc_close( $converter ), $params );

		if ( '' !== $params ) {
			$env['BEHAT_PARAMS'] = $params;
		}

		$command_args = array_merge(
			[ PHP_BINARY, '-d', 'sys_temp_dir=' . (string) $this->runner_tmp_dir, $script, (string) $workers, '--dry-run', '--format=progress', '--' ],
			$user_args
		);
		$command      = version_compare( PHP_VERSION, '7.4', '>=' )
			? $command_args
			: wp_cli_tests_proc_open_command( implode( ' ', array_map( 'escapeshellarg', $command_args ) ) );

		$output_file = (string) $this->runner_tmp_dir . DIRECTORY_SEPARATOR . 'runner-output.log';
		$log_handle  = fopen( $output_file, 'wb' );
		$this->assertIsResource( $log_handle );

		$process = proc_open(
			$command,
			[
				1 => $log_handle,
				2 => $log_handle,
			],
			$pipes,
			$this->temp_dir,
			$env
		);
		fclose( $log_handle );
		$this->assertIsResource( $process );

		$exit_code = proc_close( $process );
		$output    = (string) file_get_contents( $output_file );

		return [
			'output'    => $output,
			'exit_code' => $exit_code,
		];
	}

	/**
	 * Get the scenarios the last run handed to Behat for its shard.
	 *
	 * @return string[]
	 */
	private function get_shard_scenarios(): array {
		return $this->get_scenario_list( 'shard.scenarios' );
	}

	/**
	 * Read a scenario list file from the runner's state directory.
	 *
	 * @param string $filename File name within the runner's state directory.
	 * @return string[]
	 */
	private function get_scenario_list( string $filename ): array {
		$list = $this->get_base_dir() . DIRECTORY_SEPARATOR . $filename;
		$this->assertFileExists( $list );

		return array_values( array_filter( explode( "\n", (string) file_get_contents( $list ) ) ) );
	}

	/**
	 * Directory the runner keeps its state in, which depends on the project directory.
	 */
	private function get_base_dir(): string {
		return rtrim( (string) $this->runner_tmp_dir, '/\\' ) . DIRECTORY_SEPARATOR . 'wp-cli-test-parallel-' . substr( md5( (string) $this->temp_dir ), 0, 8 );
	}

	private function remove_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( (string) $item ) : unlink( (string) $item );
		}
		rmdir( $dir );
	}
}
