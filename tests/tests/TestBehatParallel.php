<?php

namespace WP_CLI\Tests\Tests;

use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

/**
 * Parallel workers and sharding in utils/behat-parallel.php.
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
	private $runner_tmp_dir;

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		require_once dirname( __DIR__, 2 ) . '/utils/behat-parallel.php';
	}

	protected function tear_down(): void {
		if ( null === $this->temp_dir ) {
			parent::tear_down();
			return;
		}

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
		$this->runner_tmp_dir = null;

		parent::tear_down();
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
	 * Create a temporary project directory with a linked vendor directory.
	 */
	private function set_up_temp_project(): void {
		$temp_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-behat-parallel-', true );
		mkdir( $temp_dir . DIRECTORY_SEPARATOR . 'features', 0777, true );
		// Canonicalize immediately so Windows 8.3 short names (e.g. RUNNER~1) and
		// macOS /var symlinks match getcwd() inside the child runner.
		$this->temp_dir       = (string) realpath( $temp_dir );
		$this->runner_tmp_dir = $this->temp_dir . DIRECTORY_SEPARATOR . 'tmp';
		mkdir( $this->runner_tmp_dir, 0777, true );

		file_put_contents( $this->temp_dir . DIRECTORY_SEPARATOR . 'behat.yml', "default:\n  suites:\n    default:\n      contexts: []\n" );

		// The runner loads the Gherkin parser and Behat from the project it runs in.
		$vendor = dirname( dirname( __DIR__ ) ) . DIRECTORY_SEPARATOR . 'vendor';
		if ( ! @symlink( $vendor, $this->temp_dir . DIRECTORY_SEPARATOR . 'vendor' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Skipped below.
			$this->markTestSkipped( 'The vendor directory cannot be linked into the temporary project.' );
		}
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
