<?php

namespace WP_CLI\Tests\Tests;

use WP_CLI\Tests\TestCase;

/**
 * Caching and multi-batch behavior of `run-phpcs-tests` and `run-phpstan-tests`.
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
			if ( $file->isDir() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}

		rmdir( $dir );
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

	public function test_phpcs_enables_package_scoped_cache_by_default_and_respects_overrides(): void {
		touch( $this->project_dir . '/phpcs.xml.dist' );
		$log_file = $this->install_phpcs_stub();

		$first = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $first['exit_code'], $first['output'] );
		$first_calls = $this->consume_log( $log_file );
		$this->assertCount( 1, $first_calls );
		$this->assertMatchesRegularExpression(
			'#^--cache=' . preg_quote( $this->runner_tmp_dir, '#' ) . '/wp-cli-test-phpcs-[0-9a-f-]+\.cache$#',
			$first_calls[0]
		);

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

		// WP_CLI_TEST_NO_CACHE=1 disables the default cache flag.
		$no_cache_env = $this->run_runner( 'run-phpcs-tests', [], [ 'WP_CLI_TEST_NO_CACHE' => '1' ] );
		$this->assertSame( 0, $no_cache_env['exit_code'], $no_cache_env['output'] );
		$this->assertSame( [ '' ], $this->consume_log( $log_file ) );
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

		$log_file = $this->install_phpcs_stub();

		$first = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $first['exit_code'], $first['output'] );
		$first_calls = $this->consume_log( $log_file );
		$this->assertCount( 1, $first_calls );
		$this->assertStringContainsString( '--parallel=8', $first_calls[0] );
		$this->assertSame(
			1,
			preg_match( '#--cache=(' . preg_quote( $this->runner_tmp_dir, '#' ) . '/wp-cli-test-phpcs-features-[0-9a-f-]+\.cache)#', $first_calls[0] ),
			$first_calls[0]
		);
		$this->assertSame(
			1,
			preg_match( '#--basepath=(' . preg_quote( $this->runner_tmp_dir, '#' ) . '/wp-cli-test-phpcs-features-[0-9a-f-]+)#', $first_calls[0], $matches ),
			$first_calls[0]
		);

		$feature_dir = $matches[1];
		$this->assertDirectoryExists( $feature_dir );

		// Re-running reuses the exact same deterministic directory and cache file.
		$second = $this->run_runner( 'run-phpcs-tests' );
		$this->assertSame( 0, $second['exit_code'], $second['output'] );
		$this->assertSame( $first_calls, $this->consume_log( $log_file ) );

		// WP_CLI_TEST_NO_CACHE=1 omits --cache and cleans up its ephemeral extraction dir.
		$no_cache = $this->run_runner( 'run-phpcs-tests', [], [ 'WP_CLI_TEST_NO_CACHE' => '1' ] );
		$this->assertSame( 0, $no_cache['exit_code'], $no_cache['output'] );
		$no_cache_calls = $this->consume_log( $log_file );
		$this->assertCount( 1, $no_cache_calls );
		$this->assertStringNotContainsString( '--cache=', $no_cache_calls[0] );
		$this->assertSame( 1, preg_match( '#--basepath=(\S+)#', $no_cache_calls[0], $ephemeral_matches ), $no_cache_calls[0] );
		$this->assertDirectoryDoesNotExist( $ephemeral_matches[1] );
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

		$log_file = $this->temp_dir . '/phpstan-calls.log';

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

		$first_calls = $this->consume_log( $log_file );
		sort( $first_calls );
		$this->assertCount( 2, $first_calls );

		list( $batch0_config, $batch0_dir ) = explode( "\t", $first_calls[0] );
		list( $batch1_config, $batch1_dir ) = explode( "\t", $first_calls[1] );

		$this->assertFileExists( $batch0_config );
		$this->assertFileExists( $batch1_config );
		$this->assertDirectoryExists( $batch0_dir );
		$this->assertDirectoryExists( $batch1_dir );

		$batch0_neon = (string) file_get_contents( $batch0_config );
		$batch1_neon = (string) file_get_contents( $batch1_config );
		$this->assertSame( 1, preg_match( '/resultCachePath:\s*(\S+)/', $batch0_neon, $m0 ), $batch0_neon );
		$this->assertSame( 1, preg_match( '/resultCachePath:\s*(\S+)/', $batch1_neon, $m1 ), $batch1_neon );
		$this->assertNotSame( $m0[1], $m1[1], 'Each batch must use a distinct resultCachePath.' );
		$this->assertStringContainsString( '%tmpDir%/wp-cli-test-phpstan-features-', $m0[1] );

		// Stamp past mtimes on generated configs and extracted blocks, then re-run to verify caching preserves them.
		$base_config = dirname( $batch0_config ) . '/phpstan-feature-files.neon';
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
}
