<?php

namespace WP_CLI\Tests\Tests;

use WP_CLI\Tests\TestCase;

/**
 * Caching, locking, signal handling, and multi-batch behavior of
 * `run-phpcs-tests` and `run-phpstan-tests`.
 */
class TestRunnerCaching extends TestCase {

	/**
	 * @var string
	 */
	private $temp_dir = '';

	/**
	 * @var string
	 */
	private $project_dir = '';

	/**
	 * @var string
	 */
	private $runner_tmp_dir = '';

	protected function set_up(): void {
		parent::set_up();

		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'The runner scripts are POSIX shell scripts.' );
		}

		$this->temp_dir       = sys_get_temp_dir() . '/wp-cli-runner-caching-' . uniqid( '', true );
		$this->project_dir    = $this->temp_dir . '/project';
		$this->runner_tmp_dir = $this->temp_dir . '/tmp';

		mkdir( $this->project_dir . '/vendor/bin', 0777, true );
		mkdir( $this->runner_tmp_dir, 0777, true );
	}

	protected function tear_down(): void {
		if ( '' !== $this->temp_dir && is_dir( $this->temp_dir ) ) {
			$this->remove_dir( $this->temp_dir );
		}

		parent::tear_down();
	}

	/**
	 * Recursively removes a directory and its contents.
	 *
	 * @param string $dir Directory to remove.
	 */
	private function remove_dir( string $dir ): void {
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $file ) {
			/** @var \SplFileInfo $file */
			if ( $file->isDir() && ! $file->isLink() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}

		rmdir( $dir );
	}

	/**
	 * Returns the user-private cache root expected under `$this->runner_tmp_dir`.
	 */
	private function expected_cache_root(): string {
		$uid = function_exists( 'posix_geteuid' ) ? posix_geteuid() : (int) trim( (string) shell_exec( 'id -u' ) );

		return $this->runner_tmp_dir . '/wp-cli-test-cache-' . $uid;
	}

	/**
	 * Runs a runner script in the temporary project directory.
	 *
	 * @param string                $script Runner script filename in `bin/`.
	 * @param string[]              $args   CLI arguments to pass to the script.
	 * @param array<string, string> $env    Additional environment variables.
	 * @return array{output: string, exit_code: int}
	 */
	private function run_runner( string $script, array $args = [], array $env = [] ): array {
		$command = 'env';
		foreach ( $env as $name => $value ) {
			$command .= ' ' . escapeshellarg( "{$name}={$value}" );
		}

		$command .= ' ' . escapeshellarg( dirname( __DIR__, 2 ) . '/bin/' . $script );

		foreach ( $args as $arg ) {
			$command .= ' ' . escapeshellarg( $arg );
		}

		$base_env = [
			'PATH'   => (string) getenv( 'PATH' ),
			'TMPDIR' => $this->runner_tmp_dir,
		];

		$process = proc_open(
			$command,
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes,
			$this->project_dir,
			$base_env
		);
		$this->assertIsResource( $process );

		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		return [
			'output'    => $stdout . $stderr,
			'exit_code' => $exit_code,
		];
	}

	/**
	 * Installs a stub `vendor/bin/phpcs` script that records every invocation.
	 *
	 * @return string Path to the invocation log file.
	 */
	private function install_phpcs_stub(): string {
		$log_file = $this->temp_dir . '/phpcs-calls.log';
		$stub     = "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> " . escapeshellarg( $log_file ) . "\n";

		file_put_contents( $this->project_dir . '/vendor/bin/phpcs', $stub );
		chmod( $this->project_dir . '/vendor/bin/phpcs', 0755 );

		return $log_file;
	}

	/**
	 * Reads recorded invocations from a stub log file and resets it.
	 *
	 * @param string $log_file Path to the invocation log file.
	 * @return string[]
	 */
	private function consume_log( string $log_file ): array {
		if ( ! is_file( $log_file ) ) {
			return [];
		}

		$lines = file( $log_file, FILE_IGNORE_NEW_LINES );
		unlink( $log_file );

		return false === $lines ? [] : $lines;
	}

	public function test_phpcs_enables_private_package_scoped_cache_and_respects_overrides(): void {
		touch( $this->project_dir . '/phpcs.xml.dist' );
		$log_file   = $this->install_phpcs_stub();
		$cache_root = $this->expected_cache_root();

		$first = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $first['exit_code'], $first['output'] );
		$first_calls = $this->consume_log( $log_file );
		$this->assertCount( 1, $first_calls );
		$this->assertMatchesRegularExpression(
			'#^--cache=' . preg_quote( $cache_root, '#' ) . '/phpcs-[0-9a-f-]+\.cache$#',
			$first_calls[0]
		);
		$this->assertDirectoryExists( $cache_root );
		$this->assertSame( 0700, (int) fileperms( $cache_root ) & 0777 );

		$second = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $second['exit_code'], $second['output'] );
		$second_calls = $this->consume_log( $log_file );
		$this->assertSame( $first_calls, $second_calls );

		// Explicit --no-cache disables the default cache flag.
		$no_cache_arg = $this->run_runner( 'run-phpcs-tests', [ '--no-cache' ] );
		$this->assertSame( 0, $no_cache_arg['exit_code'], $no_cache_arg['output'] );
		$this->assertSame( [ '--no-cache' ], $this->consume_log( $log_file ) );

		// Explicit --cache and --cache=<path> are not duplicated.
		$cache_flag = $this->run_runner( 'run-phpcs-tests', [ '--cache' ] );
		$this->assertSame( 0, $cache_flag['exit_code'], $cache_flag['output'] );
		$this->assertSame( [ '--cache' ], $this->consume_log( $log_file ) );

		$custom_cache = $this->run_runner( 'run-phpcs-tests', [ '--cache=/tmp/custom.cache' ] );
		$this->assertSame( 0, $custom_cache['exit_code'], $custom_cache['output'] );
		$this->assertSame( [ '--cache=/tmp/custom.cache' ], $this->consume_log( $log_file ) );

		// WP_CLI_TEST_NO_CACHE=1 explicitly passes --no-cache so any ruleset cache setting is overridden.
		$no_cache_env = $this->run_runner( 'run-phpcs-tests', [], [ 'WP_CLI_TEST_NO_CACHE' => '1' ] );
		$this->assertSame( 0, $no_cache_env['exit_code'], $no_cache_env['output'] );
		$this->assertSame( [ '--no-cache' ], $this->consume_log( $log_file ) );
	}

	public function test_phpcs_disables_default_cache_for_message_and_severity_filters(): void {
		touch( $this->project_dir . '/phpcs.xml.dist' );
		$log_file   = $this->install_phpcs_stub();
		$cache_root = $this->expected_cache_root();

		$filter_cases = [
			[ '-m' ],
			[ '-ms' ],
			[ '-pm' ],
			[ '-n' ],
			[ '-w' ],
			[ '--severity=8' ],
			[ '--error-severity=8' ],
			[ '--warning-severity=0' ],
		];

		foreach ( $filter_cases as $args ) {
			$result = $this->run_runner( 'run-phpcs-tests', $args );
			$this->assertSame( 0, $result['exit_code'], $result['output'] );
			$calls = $this->consume_log( $log_file );
			$this->assertSame( [ implode( ' ', $args ) ], $calls );
		}

		// Options after `--` are paths, not flags, so default caching stays enabled.
		$after_separator = $this->run_runner( 'run-phpcs-tests', [ '--', '-m.php' ] );
		$this->assertSame( 0, $after_separator['exit_code'], $after_separator['output'] );
		$calls = $this->consume_log( $log_file );
		$this->assertCount( 1, $calls );
		$this->assertMatchesRegularExpression(
			'#^--cache=' . preg_quote( $cache_root, '#' ) . '/phpcs-[0-9a-f-]+\.cache -- -m\.php$#',
			$calls[0]
		);
	}

	public function test_phpcs_caches_feature_blocks_and_runs_in_parallel(): void {
		mkdir( $this->project_dir . '/features' );
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$log_file   = $this->install_phpcs_stub();
		$cache_root = $this->expected_cache_root();

		$first = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $first['exit_code'], $first['output'] );
		$first_calls = $this->consume_log( $log_file );
		$this->assertCount( 1, $first_calls );
		$this->assertStringContainsString( '--parallel=8', $first_calls[0] );
		$this->assertSame(
			1,
			preg_match( '#--cache=(' . preg_quote( $cache_root, '#' ) . '/phpcs-features-[0-9a-f-]+\.cache)#', $first_calls[0] ),
			$first_calls[0]
		);
		$this->assertSame(
			1,
			preg_match( '#--basepath=(' . preg_quote( $cache_root, '#' ) . '/phpcs-features-[0-9a-f-]+)#', $first_calls[0], $matches ),
			$first_calls[0]
		);

		$feature_dir = $matches[1];
		$this->assertDirectoryExists( $feature_dir );

		// Re-running reuses the exact same deterministic directory and cache file.
		$second = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $second['exit_code'], $second['output'] );
		$this->assertSame( $first_calls, $this->consume_log( $log_file ) );

		// WP_CLI_TEST_NO_CACHE=1 explicitly passes --no-cache and cleans up its ephemeral dir.
		$no_cache = $this->run_runner( 'run-phpcs-tests', [], [ 'WP_CLI_TEST_NO_CACHE' => '1' ] );
		$this->assertSame( 0, $no_cache['exit_code'], $no_cache['output'] );
		$no_cache_calls = $this->consume_log( $log_file );
		$this->assertCount( 1, $no_cache_calls );
		$this->assertStringNotContainsString( '--cache=', $no_cache_calls[0] );
		$this->assertStringContainsString( '--no-cache', $no_cache_calls[0] );
		$this->assertSame( 1, preg_match( '#--basepath=(\S+)#', $no_cache_calls[0], $ephemeral_matches ), $no_cache_calls[0] );
		$this->assertDirectoryDoesNotExist( $ephemeral_matches[1] );
	}

	public function test_phpcs_falls_back_when_cache_root_is_symlink_or_lock_is_held(): void {
		touch( $this->project_dir . '/phpcs.xml.dist' );
		mkdir( $this->project_dir . '/features' );
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$log_file   = $this->install_phpcs_stub();
		$cache_root = $this->expected_cache_root();

		// 1. Symlinked cache root is rejected and falls back to uncached ephemeral runs.
		$symlink_target = $this->temp_dir . '/elsewhere';
		mkdir( $symlink_target, 0700 );
		symlink( $symlink_target, $cache_root );

		$symlink_run = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $symlink_run['exit_code'], $symlink_run['output'] );
		$symlink_calls = $this->consume_log( $log_file );
		$this->assertCount( 2, $symlink_calls );
		$this->assertSame( '', $symlink_calls[0] );
		$this->assertStringContainsString( '--no-cache', $symlink_calls[1] );
		$this->assertSame( [ '.', '..' ], scandir( $symlink_target ) );
		unlink( $cache_root );

		// 2. Establish a persistent cache, then simulate a live concurrent lock.
		$warm = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $warm['exit_code'], $warm['output'] );
		$warm_calls = $this->consume_log( $log_file );
		$this->assertSame( 1, preg_match( '#--cache=(' . preg_quote( $cache_root, '#' ) . '/phpcs-([0-9a-f-]+))\.cache#', $warm_calls[0], $m ), $warm_calls[0] );

		$lock_dir = $m[1] . '.lock';
		mkdir( $lock_dir, 0700 );
		file_put_contents( $lock_dir . '/pid', getmypid() . "\n" );

		$concurrent = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $concurrent['exit_code'], $concurrent['output'] );
		$concurrent_calls = $this->consume_log( $log_file );
		$this->assertCount( 2, $concurrent_calls );
		$this->assertSame( '', $concurrent_calls[0] );
		$this->assertStringContainsString( '--no-cache', $concurrent_calls[1] );
		$this->assertDirectoryExists( $lock_dir, 'Live lock held by another process must not be removed.' );
	}

	public function test_phpcs_d_option_keeps_feature_blocks_and_double_dash_path_skips_them(): void {
		touch( $this->project_dir . '/phpcs.xml.dist' );
		mkdir( $this->project_dir . '/features' );
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$log_file = $this->install_phpcs_stub();

		// `-d <key=value>` is a flag with a value, not a path, so feature blocks still run.
		$with_ini = $this->run_runner( 'run-phpcs-tests', [ '-d', 'memory_limit=512M' ] );
		$this->assertSame( 0, $with_ini['exit_code'], $with_ini['output'] );
		$this->assertCount( 2, $this->consume_log( $log_file ) );

		// A path after `--` narrows the run to that file, so feature blocks are skipped.
		$after_double_dash = $this->run_runner( 'run-phpcs-tests', [ '--', '-m.php' ] );
		$this->assertSame( 0, $after_double_dash['exit_code'], $after_double_dash['output'] );
		$this->assertCount( 1, $this->consume_log( $log_file ) );
	}

	public function test_phpcs_merges_feature_block_findings_into_checkstyle_report(): void {
		$real_phpcs = dirname( __DIR__, 2 ) . '/vendor/bin/phpcs';
		$this->assertFileExists( $real_phpcs );
		symlink( $real_phpcs, $this->project_dir . '/vendor/bin/phpcs' );

		mkdir( $this->project_dir . '/src', 0777, true );
		mkdir( $this->project_dir . '/features/sub', 0777, true );

		file_put_contents(
			$this->project_dir . '/phpcs.xml.dist',
			"<?xml version=\"1.0\"?>\n"
			. "<ruleset name=\"Test\">\n"
			. "\t<file>src</file>\n"
			. "\t<arg name=\"basepath\" value=\"./\"/>\n"
			. "\t<rule ref=\"WordPress.WhiteSpace.OperatorSpacing\"/>\n"
			. "</ruleset>\n"
		);
		file_put_contents(
			$this->project_dir . '/src/example.php',
			"<?php\n\$a=1;\n"
		);
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: Two blocks\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$first=1;\n"
			. "      \"\"\"\n"
			. "    And a second.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$second=2;\n"
			. "      \"\"\"\n"
		);
		file_put_contents(
			$this->project_dir . '/features/sub/nested.feature',
			"Feature: Nested\n"
			. "  Scenario: Nested block\n"
			. "    Given a nested.php file:\n"
			. "      \"\"\"\n"
			. "      \$nested=3;\n"
			. "      \"\"\"\n"
		);

		$cache_file      = $this->temp_dir . '/phpcs-cache.json';
		$checkstyle_file = $this->temp_dir . '/phpcs-checkstyle-report.xml';

		$result = $this->run_runner(
			'run-phpcs-tests',
			[
				'-q',
				'--cache=' . $cache_file,
				'--report=full',
				'--report-checkstyle=' . $checkstyle_file,
			]
		);

		$this->assertNotSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'FILE: src/example.php', $result['output'] );
		$this->assertStringContainsString( 'FILE: features/example.feature', $result['output'] );
		$this->assertStringContainsString( 'FILE: features/sub/nested.feature', $result['output'] );
		$this->assertStringNotContainsString( '_HASPHP.php', $result['output'] );
		$this->assertStringNotContainsString( '_NOPHP.php', $result['output'] );

		$this->assertFileExists( $checkstyle_file );
		$raw_xml = (string) file_get_contents( $checkstyle_file );
		$this->assertStringNotContainsString( '_HASPHP.php', $raw_xml );
		$this->assertStringNotContainsString( '_NOPHP.php', $raw_xml );

		$xml = simplexml_load_string( $raw_xml );
		$this->assertInstanceOf( \SimpleXMLElement::class, $xml );

		$by_file = [];
		foreach ( $xml->file as $file_node ) {
			$name = (string) $file_node['name'];
			$this->assertArrayNotHasKey( $name, $by_file, "Duplicate <file> node for {$name}." );
			$lines = [];
			foreach ( $file_node->error as $error_node ) {
				$lines[] = (int) $error_node['line'];
			}
			$by_file[ $name ] = $lines;
		}

		$this->assertArrayHasKey( 'src/example.php', $by_file );
		$this->assertContains( 2, $by_file['src/example.php'] );

		$this->assertArrayHasKey( 'features/example.feature', $by_file );
		$this->assertSame( [ 6, 6, 11, 11 ], $by_file['features/example.feature'] );

		$this->assertArrayHasKey( 'features/sub/nested.feature', $by_file );
		$this->assertSame( [ 5, 5 ], $by_file['features/sub/nested.feature'] );

		// When the main PHPCS run is clean, feature findings still populate the checkstyle report.
		file_put_contents( $this->project_dir . '/src/example.php', "<?php\n\$a = 1;\n" );
		unlink( $checkstyle_file );

		$feature_only = $this->run_runner(
			'run-phpcs-tests',
			[
				'-q',
				'--cache=' . $cache_file,
				'--report=full',
				'--report-checkstyle=' . $checkstyle_file,
			]
		);

		$this->assertNotSame( 0, $feature_only['exit_code'], $feature_only['output'] );
		$this->assertFileExists( $checkstyle_file );
		$feature_only_xml = simplexml_load_file( $checkstyle_file );
		$this->assertInstanceOf( \SimpleXMLElement::class, $feature_only_xml );

		$feature_only_files = [];
		foreach ( $feature_only_xml->file as $file_node ) {
			$feature_only_files[] = (string) $file_node['name'];
		}
		sort( $feature_only_files );
		$this->assertSame( [ 'features/example.feature', 'features/sub/nested.feature' ], $feature_only_files );

		// When feature blocks are clean and only the main run fails, the main report stays intact.
		file_put_contents( $this->project_dir . '/src/example.php', "<?php\n\$a=1;\n" );
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: Clean block\n"
			. "    Given a clean.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$first = 1;\n"
			. "      \"\"\"\n"
		);
		unlink( $this->project_dir . '/features/sub/nested.feature' );
		unlink( $checkstyle_file );

		$main_only = $this->run_runner(
			'run-phpcs-tests',
			[
				'-q',
				'--cache=' . $cache_file,
				'--report=full',
				'--report-checkstyle=' . $checkstyle_file,
			]
		);

		$this->assertNotSame( 0, $main_only['exit_code'], $main_only['output'] );
		$this->assertFileExists( $checkstyle_file );
		$main_only_xml = simplexml_load_file( $checkstyle_file );
		$this->assertInstanceOf( \SimpleXMLElement::class, $main_only_xml );

		$main_only_files = [];
		foreach ( $main_only_xml->file as $file_node ) {
			$main_only_files[] = (string) $file_node['name'];
		}
		$this->assertSame( [ 'src/example.php' ], $main_only_files );
	}

	public function test_phpcs_feature_only_checkstyle_report_replaces_stale_file(): void {
		$real_phpcs = dirname( __DIR__, 2 ) . '/vendor/bin/phpcs';
		$this->assertFileExists( $real_phpcs );
		symlink( $real_phpcs, $this->project_dir . '/vendor/bin/phpcs' );

		// No root phpcs.xml* exists: only feature blocks are checked.
		mkdir( $this->project_dir . '/features', 0777, true );
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: One block\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$first=1;\n"
			. "      \"\"\"\n"
		);

		$checkstyle_file = $this->temp_dir . '/feature-only-checkstyle.xml';

		$first = $this->run_runner(
			'run-phpcs-tests',
			[ '-q', '--report=full', '--report-checkstyle=' . $checkstyle_file ]
		);
		$this->assertNotSame( 0, $first['exit_code'], $first['output'] );
		$first_xml = simplexml_load_file( $checkstyle_file );
		$this->assertInstanceOf( \SimpleXMLElement::class, $first_xml );
		$this->assertCount( 1, $first_xml->file );
		$this->assertSame( 'features/example.feature', (string) $first_xml->file[0]['name'] );
		$first_count = count( $first_xml->file[0]->error );
		$this->assertGreaterThan( 0, $first_count );

		// Running a second time against the same destination must not duplicate previous findings.
		$second = $this->run_runner(
			'run-phpcs-tests',
			[ '-q', '--report=full', '--report-checkstyle=' . $checkstyle_file ]
		);
		$this->assertNotSame( 0, $second['exit_code'], $second['output'] );
		$second_xml = simplexml_load_file( $checkstyle_file );
		$this->assertInstanceOf( \SimpleXMLElement::class, $second_xml );
		$this->assertCount( 1, $second_xml->file );
		$this->assertCount( $first_count, $second_xml->file[0]->error );

		// Once violations are fixed, the destination must be replaced with an empty report.
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: One block\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$first = 1;\n"
			. "      \"\"\"\n"
		);

		$clean = $this->run_runner(
			'run-phpcs-tests',
			[ '-q', '--report=full', '--report-checkstyle=' . $checkstyle_file ]
		);
		$this->assertSame( 0, $clean['exit_code'], $clean['output'] );
		$clean_xml = simplexml_load_file( $checkstyle_file );
		$this->assertInstanceOf( \SimpleXMLElement::class, $clean_xml );
		$this->assertCount( 0, $clean_xml->file );

		// Re-seed a failing report, then remove the last PHP block altogether:
		// extraction leaves no files, yet the stale report must still be replaced with an empty one.
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: Failing again\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$first=1;\n"
			. "      \"\"\"\n"
		);
		$failing_again = $this->run_runner(
			'run-phpcs-tests',
			[ '-q', '--report=full', '--report-checkstyle=' . $checkstyle_file ]
		);
		$this->assertNotSame( 0, $failing_again['exit_code'], $failing_again['output'] );

		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: No PHP blocks\n"
			. "    Given an empty directory\n"
		);
		$no_blocks = $this->run_runner(
			'run-phpcs-tests',
			[ '-q', '--report=full', '--report-checkstyle=' . $checkstyle_file ]
		);
		$this->assertSame( 0, $no_blocks['exit_code'], $no_blocks['output'] );
		$no_blocks_xml = simplexml_load_file( $checkstyle_file );
		$this->assertInstanceOf( \SimpleXMLElement::class, $no_blocks_xml );
		$this->assertCount( 0, $no_blocks_xml->file );
	}

	public function test_phpstan_caches_feature_batches_separately_and_aggregates_parallel_runs(): void {
		touch( $this->project_dir . '/phpstan-feature-files.neon.dist' );
		mkdir( $this->project_dir . '/features' );
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: First class\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      class DuplicateWidget {}\n"
			. "      \"\"\"\n"
			. "  Scenario: Second class with error\n"
			. "    Given a second.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      class DuplicateWidget {}\n"
			. "      echo \$undefined;\n"
			. "      \"\"\"\n"
		);

		$log_file   = $this->temp_dir . '/phpstan-calls.log';
		$cache_root = $this->expected_cache_root();

		// Stub PHPStan: record `--configuration=...` and target batch dir, and emit a
		// valid PHPStan JSON payload with a finding on batch1 so report aggregation is exercised.
		$stub = <<<'PHP'
#!/usr/bin/env php
<?php
$log_file = getenv( 'STUB_LOG_FILE' );
$args     = array_slice( $argv, 1 );
$config   = '';
foreach ( $args as $arg ) {
	if ( 0 === strpos( $arg, '--configuration=' ) ) {
		$config = substr( $arg, strlen( '--configuration=' ) );
	}
}
$batch = end( $args );
file_put_contents( $log_file, $config . "\t" . $batch . "\n", FILE_APPEND | LOCK_EX );

$files       = [];
$file_errors = 0;
if ( false !== strpos( (string) $batch, 'batch1' ) ) {
	$target = $batch . '/example.feature_L10_E14.php';
	$files[ $target ] = [
		'errors'   => 1,
		'messages' => [
			[
				'message'    => 'Variable $undefined might not be defined.',
				'line'       => 13,
				'ignorable'  => true,
				'identifier' => 'variable.undefined',
			],
		],
	];
	$file_errors = 1;
}

echo json_encode(
	[
		'totals' => [
			'errors'      => 0,
			'file_errors' => $file_errors,
		],
		'files'  => (object) $files,
		'errors' => [],
	]
);
exit( $file_errors > 0 ? 1 : 0 );
PHP;

		file_put_contents( $this->project_dir . '/vendor/bin/phpstan', $stub );
		chmod( $this->project_dir . '/vendor/bin/phpstan', 0755 );

		$first = $this->run_runner( 'run-phpstan-tests', [], [ 'STUB_LOG_FILE' => $log_file ] );
		$this->assertSame( 1, $first['exit_code'], $first['output'] );
		$this->assertStringContainsString( 'features/example.feature', str_replace( '\\', '/', $first['output'] ) );
		$this->assertStringContainsString( 'Variable $undefined might not be defined.', $first['output'] );
		$this->assertDirectoryExists( $cache_root );
		$this->assertSame( 0700, (int) fileperms( $cache_root ) & 0777 );

		$first_calls = $this->consume_log( $log_file );
		sort( $first_calls );
		$this->assertCount( 2, $first_calls );

		list( $batch0_config, $batch0_dir ) = explode( "\t", $first_calls[0] );
		list( $batch1_config, $batch1_dir ) = explode( "\t", $first_calls[1] );

		$cache_dir = dirname( $batch0_config );
		$this->assertSame( 0, strpos( $cache_dir, $cache_root . '/phpstan-features-' ) );
		$this->assertFileExists( $batch0_config );
		$this->assertFileExists( $batch1_config );
		$this->assertDirectoryExists( $batch0_dir );
		$this->assertDirectoryExists( $batch1_dir );

		$batch0_neon = (string) file_get_contents( $batch0_config );
		$batch1_neon = (string) file_get_contents( $batch1_config );
		$this->assertSame( 1, preg_match( "/resultCachePath:\\s*'([^']+)'/", $batch0_neon, $m0 ), $batch0_neon );
		$this->assertSame( 1, preg_match( "/resultCachePath:\\s*'([^']+)'/", $batch1_neon, $m1 ), $batch1_neon );
		$this->assertNotSame( $m0[1], $m1[1], 'Each batch must use a distinct resultCachePath.' );
		$this->assertSame( $cache_dir . '/result-cache-batch0.php', $m0[1] );
		$this->assertSame( $cache_dir . '/result-cache-batch1.php', $m1[1] );

		// Stamp past mtimes on generated configs and extracted blocks, then re-run to verify caching preserves them.
		$base_config = $cache_dir . '/phpstan-feature-files.neon';
		$block0_file = $batch0_dir . '/example.feature_L4_E7.php';
		$past        = time() - 3600;
		touch( $base_config, $past );
		touch( $batch0_config, $past );
		touch( $batch1_config, $past );
		touch( $block0_file, $past );
		clearstatcache();

		$second = $this->run_runner( 'run-phpstan-tests', [], [ 'STUB_LOG_FILE' => $log_file ] );
		$this->assertSame( 1, $second['exit_code'], $second['output'] );
		$second_calls = $this->consume_log( $log_file );
		sort( $second_calls );
		$this->assertSame( $first_calls, $second_calls );

		clearstatcache();
		$this->assertSame( $past, filemtime( $base_config ) );
		$this->assertSame( $past, filemtime( $batch0_config ) );
		$this->assertSame( $past, filemtime( $batch1_config ) );
		$this->assertSame( $past, filemtime( $block0_file ) );

		// Holding the cache lock with a live PID forces fallback to an ephemeral dir without clobbering the cache.
		$lock_dir = $cache_dir . '.lock';
		mkdir( $lock_dir, 0700 );
		file_put_contents( $lock_dir . '/pid', getmypid() . "\n" );
		file_put_contents( $cache_dir . '/sentinel.txt', 'untouched' );

		$concurrent = $this->run_runner( 'run-phpstan-tests', [], [ 'STUB_LOG_FILE' => $log_file ] );
		$this->assertSame( 1, $concurrent['exit_code'], $concurrent['output'] );
		$concurrent_calls = $this->consume_log( $log_file );
		$this->assertCount( 2, $concurrent_calls );
		list( $concurrent_config, $concurrent_batch_dir ) = explode( "\t", $concurrent_calls[0] );
		$this->assertNotSame( $cache_dir, dirname( $concurrent_config ) );
		$this->assertFileDoesNotExist( $concurrent_config );
		$this->assertDirectoryDoesNotExist( $concurrent_batch_dir );
		$this->assertDirectoryExists( $lock_dir, 'Live lock must not be removed by concurrent run.' );
		$this->assertSame( 'untouched', file_get_contents( $cache_dir . '/sentinel.txt' ) );
		unlink( $lock_dir . '/pid' );
		rmdir( $lock_dir );

		// WP_CLI_TEST_NO_CACHE=1 uses an ephemeral directory and cleans it up on exit.
		$no_cache = $this->run_runner(
			'run-phpstan-tests',
			[],
			[
				'STUB_LOG_FILE'        => $log_file,
				'WP_CLI_TEST_NO_CACHE' => '1',
			]
		);
		$this->assertSame( 1, $no_cache['exit_code'], $no_cache['output'] );
		$no_cache_calls = $this->consume_log( $log_file );
		$this->assertCount( 2, $no_cache_calls );
		list( $ephemeral_config, $ephemeral_batch_dir ) = explode( "\t", $no_cache_calls[0] );
		$this->assertFileDoesNotExist( $ephemeral_config );
		$this->assertDirectoryDoesNotExist( $ephemeral_batch_dir );
	}

	public function test_phpstan_fails_when_a_batch_produces_no_json(): void {
		touch( $this->project_dir . '/phpstan-feature-files.neon.dist' );
		mkdir( $this->project_dir . '/features' );
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: First class\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      class DuplicateWidget {}\n"
			. "      \"\"\"\n"
			. "  Scenario: Second class\n"
			. "    Given a second.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      class DuplicateWidget {}\n"
			. "      \"\"\"\n"
		);

		// Stub PHPStan: batch0 succeeds with valid JSON, batch1 crashes without producing JSON.
		$stub = <<<'PHP'
#!/usr/bin/env php
<?php
$batch = (string) end( $argv );
if ( false !== strpos( $batch, 'batch1' ) ) {
	fwrite( STDERR, "Fatal error: simulated batch1 crash\n" );
	exit( 137 );
}
echo json_encode(
	[
		'totals' => [
			'errors'      => 0,
			'file_errors' => 0,
		],
		'files'  => (object) [],
		'errors' => [],
	]
);
exit( 0 );
PHP;

		file_put_contents( $this->project_dir . '/vendor/bin/phpstan', $stub );
		chmod( $this->project_dir . '/vendor/bin/phpstan', 0755 );

		$result = $this->run_runner( 'run-phpstan-tests' );

		$this->assertSame( 1, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Fatal error: simulated batch1 crash', $result['output'] );
		$this->assertStringContainsString( 'PHPStan batch "batch1" did not produce any JSON output.', $result['output'] );
		$this->assertStringNotContainsString( '[OK]', $result['output'] );
	}

	public function test_concurrent_stale_lock_reclamation_grants_persistent_cache_to_only_one_runner(): void {
		if ( ! function_exists( 'posix_kill' ) ) {
			$this->markTestSkipped( 'ext-posix is required to verify stale-lock reclamation.' );
		}

		touch( $this->project_dir . '/phpstan-feature-files.neon.dist' );
		mkdir( $this->project_dir . '/features' );
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: One block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$x = 1;\n"
			. "      \"\"\"\n"
		);

		$cache_root = $this->expected_cache_root();
		mkdir( $cache_root, 0700, true );
		$uid          = function_exists( 'posix_geteuid' ) ? (string) posix_geteuid() : '0';
		$project_path = (string) realpath( $this->project_dir );
		$hash         = substr( md5( "{$uid}:{$project_path}" ), 0, 12 );
		$lock_dir     = "{$cache_root}/phpstan-features-{$hash}.lock";
		mkdir( $lock_dir, 0700, true );
		// Use a guaranteed-dead PID.
		$dead_pid = 999999;
		while ( posix_kill( $dead_pid, 0 ) ) {
			++$dead_pid;
		}
		file_put_contents( "{$lock_dir}/pid", "{$dead_pid}\n" );

		$log_file     = $this->temp_dir . '/phpstan-configs.log';
		$log_file_php = "'" . str_replace( [ '\\', "'" ], [ '\\\\', "\\'" ], $log_file ) . "'";
		$stub         = <<<PHP
#!/usr/bin/env php
<?php
\$config = '';
foreach ( \$argv as \$arg ) {
	if ( 0 === strpos( \$arg, '--configuration=' ) ) {
		\$config = substr( \$arg, strlen( '--configuration=' ) );
	}
}
file_put_contents( {$log_file_php}, \$config . "\\n", FILE_APPEND | LOCK_EX );
usleep( 400000 );
echo json_encode(
	[
		'totals' => [ 'errors' => 0, 'file_errors' => 0 ],
		'files'  => (object) [],
		'errors' => [],
	]
);
exit( 0 );
PHP;

		file_put_contents( $this->project_dir . '/vendor/bin/phpstan', $stub );
		chmod( $this->project_dir . '/vendor/bin/phpstan', 0755 );

		$command = escapeshellarg( dirname( __DIR__, 2 ) . '/bin/run-phpstan-tests' );
		$env     = [
			'PATH'   => (string) getenv( 'PATH' ),
			'TMPDIR' => $this->runner_tmp_dir,
		];

		$procs = [];
		$pipes = [];
		for ( $i = 0; $i < 2; $i++ ) {
			$proc = proc_open(
				$command,
				[
					1 => [ 'pipe', 'w' ],
					2 => [ 'pipe', 'w' ],
				],
				$pipes[ $i ],
				$this->project_dir,
				$env
			);
			$this->assertIsResource( $proc );
			$procs[ $i ] = $proc;
		}

		for ( $i = 0; $i < 2; $i++ ) {
			$stdout = (string) stream_get_contents( $pipes[ $i ][1] );
			$stderr = (string) stream_get_contents( $pipes[ $i ][2] );
			fclose( $pipes[ $i ][1] );
			fclose( $pipes[ $i ][2] );
			$code = proc_close( $procs[ $i ] );
			$this->assertSame( 0, $code, $stdout . $stderr );
		}

		$configs = array_values( array_filter( array_map( 'trim', explode( "\n", (string) file_get_contents( $log_file ) ) ) ) );
		$this->assertCount( 2, $configs );

		$persistent_prefix = "{$cache_root}/phpstan-features-{$hash}/";
		$persistent_count  = 0;
		foreach ( $configs as $cfg ) {
			if ( 0 === strpos( $cfg, $persistent_prefix ) ) {
				++$persistent_count;
			}
		}

		$this->assertSame(
			1,
			$persistent_count,
			'Exactly one concurrent runner must reclaim the stale lock while the other falls back to ephemeral storage. Configs: ' . implode( ', ', $configs )
		);
	}

	public function test_phpstan_exits_nonzero_on_sigterm_without_false_ok(): void {
		if ( ! function_exists( 'posix_kill' ) ) {
			$this->markTestSkipped( 'ext-posix is required to send SIGTERM.' );
		}

		touch( $this->project_dir . '/phpstan-feature-files.neon.dist' );
		mkdir( $this->project_dir . '/features' );
		file_put_contents(
			$this->project_dir . '/features/example.feature',
			"Feature: Example\n"
			. "  Scenario: First class\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      class DuplicateWidget {}\n"
			. "      \"\"\"\n"
			. "  Scenario: Second class\n"
			. "    Given a second.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      class DuplicateWidget {}\n"
			. "      \"\"\"\n"
		);

		$ready_file = $this->temp_dir . '/phpstan-ready';
		$stub       = "#!/bin/sh\ntouch " . escapeshellarg( $ready_file ) . "\nsleep 10\n";
		file_put_contents( $this->project_dir . '/vendor/bin/phpstan', $stub );
		chmod( $this->project_dir . '/vendor/bin/phpstan', 0755 );

		$command = 'exec ' . escapeshellarg( dirname( __DIR__, 2 ) . '/bin/run-phpstan-tests' );
		$process = proc_open(
			$command,
			[
				1 => [ 'pipe', 'w' ],
				2 => [ 'pipe', 'w' ],
			],
			$pipes,
			$this->project_dir,
			[
				'PATH'   => (string) getenv( 'PATH' ),
				'TMPDIR' => $this->runner_tmp_dir,
			]
		);
		$this->assertIsResource( $process );

		// Wait until the stub PHPStan process has started.
		$deadline = microtime( true ) + 5.0;
		while ( ! file_exists( $ready_file ) && microtime( true ) < $deadline ) {
			usleep( 20000 );
		}
		$this->assertFileExists( $ready_file, 'Stub PHPStan process did not start in time.' );

		$status = proc_get_status( $process );
		posix_kill( $status['pid'], 15 );

		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		$output = $stdout . $stderr;
		$this->assertNotSame( 0, $exit_code, 'SIGTERM must not produce a zero exit code.' );
		$this->assertStringNotContainsString( '[OK]', $output );

		// Ensure the lock directory was released on signal termination.
		$locks = glob( $this->expected_cache_root() . '/*.lock' );
		$this->assertSame( [], false === $locks ? [] : $locks );
	}
}
