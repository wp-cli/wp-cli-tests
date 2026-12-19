<?php

namespace WP_CLI\Tests\Tests;

use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

if ( ! defined( 'WP_CLI_TESTS_BEHAT_PARALLEL_LIBRARY' ) ) {
	define( 'WP_CLI_TESTS_BEHAT_PARALLEL_LIBRARY', true );
}
require_once dirname( dirname( __DIR__ ) ) . '/utils/behat-parallel.php';

/**
 * Parallel scenario scheduling, cost estimation, work-stealing, and sharding via WP_CLI_TEST_SHARD.
 *
 * The runner is exercised the way run-behat-tests uses it, over feature files in a temporary
 * project. With a single worker, it writes the scenarios of the shard to a list that it hands
 * to Behat, which is what these tests look at. Behat itself runs with --dry-run.
 */
class TestBehatParallel extends TestCase {

	/**
	 * @var string|null
	 */
	private $temp_dir;

	protected function set_up(): void {
		parent::set_up();

		if ( DIRECTORY_SEPARATOR === '\\' ) {
			$this->markTestSkipped( 'The runner does not split the scenarios on Windows.' );
		}

		$this->temp_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-behat-parallel-', true );
		mkdir( $this->temp_dir . '/features', 0777, true );
		file_put_contents( $this->temp_dir . '/behat.yml', "default:\n  suites:\n    default:\n      contexts: []\n" );

		// The runner loads the Gherkin parser and Behat from the project it runs in.
		$vendor = dirname( dirname( __DIR__ ) ) . '/vendor';
		if ( ! @symlink( $vendor, $this->temp_dir . '/vendor' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Skipped below.
			$this->markTestSkipped( 'The vendor directory cannot be linked into the temporary project.' );
		}
	}

	protected function tear_down(): void {
		if ( null === $this->temp_dir ) {
			parent::tear_down();
			return;
		}

		if ( is_link( $this->temp_dir . '/vendor' ) ) {
			unlink( $this->temp_dir . '/vendor' );
		}
		$this->remove_dir( $this->get_base_dir() );
		$this->remove_dir( $this->temp_dir );

		parent::tear_down();
	}

	public function test_shards_run_every_scenario_once(): void {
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
		$this->write_feature( 'only.feature', [ 'The only one' => [ 'Given an empty directory' ] ] );

		$result = $this->run_shard( '2/2' );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Running shard 2 of 2, with 0 of 1 scenarios.', $result['output'] );
		$this->assertSame( [], $this->get_shard_scenarios() );
	}

	public function test_invalid_shard_runs_all_scenarios(): void {
		$this->write_features();

		$result = $this->run_shard( '3/2' );

		$this->assertStringContainsString( 'WP_CLI_TEST_SHARD is not of the form <index>/<total>', $result['output'] );
		$this->assertStringNotContainsString( 'Running shard', $result['output'] );
	}
	public function test_selected_scenarios_ignore_the_shard(): void {
		$this->write_features();

		$result = $this->run_shard( '1/3', [ 'features/a.feature' ] );

		$this->assertStringNotContainsString( 'Running shard', $result['output'] );
	}

	public function test_cost_model_weights_commands_not_docstring_lines(): void {
		$big_stdout = "Then STDOUT should be:\n      \"\"\"\n"
			. str_repeat( "      line of output\n", 40 )
			. '      """';

		$this->write_feature(
			'cost-lines.feature',
			[
				'Big docstring single command' => [
					'Given a WP install',
					'When I run `wp option get home`',
					$big_stdout,
				],
				'Ten commands short output'    => [
					'Given a WP install',
					'When I run `wp option get home`',
					'And I run `wp option get blogname`',
					'And I run `wp option get siteurl`',
					'And I run `wp option get admin_email`',
					'And I run `wp option get blogdescription`',
					'And I run `wp option get posts_per_page`',
					'And I run `wp option get date_format`',
					'And I run `wp option get time_format`',
					'And I run `wp option get start_of_week`',
					'And I run `wp option get timezone_string`',
					'Then STDOUT should be empty',
				],
			]
		);

		$scenarios = wp_cli_tests_collect_scenarios( $this->temp_dir . '/features', '' );
		$this->assertCount( 2, $scenarios );

		// 10 (WP install) + 2 (1 command) = 12; the 40-line docstring adds 0.
		$this->assertSame( 12, $scenarios[0]['cost'] );
		// 10 (WP install) + 10 * 2 (10 commands) = 30.
		$this->assertSame( 30, $scenarios[1]['cost'] );
		$this->assertGreaterThan( $scenarios[0]['cost'], $scenarios[1]['cost'] );
	}

	public function test_cost_model_weights_heavy_operations(): void {
		$this->write_feature(
			'cost-ops.feature',
			[
				'Empty'            => [ 'Given an empty directory' ],
				'WP install'       => [ 'Given a WP install' ],
				'Multisite'        => [ 'Given a WP multisite subdomain install' ],
				'Composer install' => [ 'Given a WP install with Composer' ],
				'Two plugins'      => [
					'Given a WP install',
					"And these installed and active plugins:\n      \"\"\"\n      akismet\n      hello-dolly\n      \"\"\"",
				],
				'Only themes'      => [
					'Given a WP install',
					"And only these installed themes:\n      \"\"\"\n      twentytwentyfour\n      twentytwentyfive\n      \"\"\"",
				],
				'Plugin CLI'       => [
					'Given a WP install',
					'When I run `wp plugin install akismet --activate`',
				],
				'Bulk posts'       => [
					'Given a WP install',
					'When I run `wp post generate --count=1200`',
				],
				'Bulk users'       => [
					'Given a WP install',
					'When I run `wp user generate --count=600`',
				],
				'Capped generate'  => [
					'Given a WP install',
					'When I run `wp post generate --count=10000`',
				],
				'Setup commands'   => [
					'Given a WP install',
					"And these setup commands:\n      | command | save |\n      | wp post create --post_title=A --porcelain | A |\n      | wp post create --post_title=B --porcelain | B |\n      | wp post generate --count=500 | |",
				],
			],
			"  Scenario Outline: Parameterized generate\n    Given a WP install\n    When I run `wp post generate --count=<count>`\n\n    Examples:\n      | count |\n      | 10    |\n      | 500   |\n"
		);

		$scenarios = wp_cli_tests_collect_scenarios( $this->temp_dir . '/features', '' );
		$costs     = array_column( $scenarios, 'cost' );

		$this->assertSame(
			[
				1,    // Minimum cost for an empty scenario.
				10,   // WP install.
				20,   // Multisite.
				50,   // WP install (10) + Composer (40).
				40,   // WP install (10) + 2 plugins * 15.
				40,   // WP install (10) + 2 themes * 15.
				27,   // WP install (10) + command (2) + plugin install (15).
				252,  // WP install (10) + command (2) + 1200 / 5 (240).
				1212, // WP install (10) + command (2) + 600 * 2 (1200).
				312,  // WP install (10) + command (2) + cap (300).
				116,  // WP install (10) + base (3) + 3 rows + 500 / 5 (100).
				129,  // Outline: (10 + 2 + 5) + (10 + 2 + 100).
			],
			$costs
		);
	}

	public function test_shards_separate_heavy_generate_and_multisite_scenarios(): void {
		$big_stdout = "Then STDOUT should be:\n      \"\"\"\n"
			. str_repeat( "      large assertion line\n", 60 )
			. '      """';

		$this->write_feature(
			'heavy.feature',
			[
				'Bulk posts'    => [ 'Given a WP install', 'When I run `wp post generate --count=1200`' ],
				'Bulk users'    => [ 'Given a WP install', 'When I run `wp user generate --count=600`' ],
				'Bulk comments' => [ 'Given a WP install', 'When I run `wp comment generate --count=1200`' ],
				'Multisite'     => [
					'Given a WP multisite install',
					"And these installed and active plugins:\n      \"\"\"\n      akismet\n      wordpress-importer\n      \"\"\"",
					'When I run `wp site generate --count=10`',
				],
			]
		);

		$cheap = [];
		for ( $i = 1; $i <= 8; $i++ ) {
			$cheap[ "Cheap {$i}" ] = [
				'Given a WP install',
				'When I run `wp option get home`',
				$big_stdout,
			];
		}
		$this->write_feature( 'cheap.feature', $cheap );

		$scenarios = wp_cli_tests_collect_scenarios( $this->temp_dir . '/features', '' );

		for ( $shard = 1; $shard <= 4; $shard++ ) {
			$picked = wp_cli_tests_pick_shard( $scenarios, $shard, 4 );
			$heavy  = array_filter(
				$picked,
				static function ( $scenario ) {
					return false !== strpos( $scenario['path'], 'heavy.feature' );
				}
			);
			$this->assertCount( 1, $heavy, "Shard {$shard}/4 should receive exactly one heavy scenario." );
		}
	}

	public function test_create_chunks_isolates_heaviest_and_decays_toward_tail(): void {
		$scenarios = [
			[
				'path'   => 'features/shared.feature:3',
				'cost'   => 20,
				'shared' => true,
			],
			[
				'path'   => 'features/shared.feature:10',
				'cost'   => 15,
				'shared' => true,
			],
			[
				'path'   => 'features/heavy.feature:3',
				'cost'   => 1200,
				'shared' => false,
			],
			[
				'path'   => 'features/heavy.feature:20',
				'cost'   => 280,
				'shared' => false,
			],
			[
				'path'   => 'features/heavy.feature:40',
				'cost'   => 250,
				'shared' => false,
			],
		];

		for ( $i = 1; $i <= 60; $i++ ) {
			$scenarios[] = [
				'path'   => "features/regular.feature:{$i}",
				'cost'   => 20,
				'shared' => false,
			];
		}

		$plan = wp_cli_tests_create_chunks( $scenarios, 4 );

		$this->assertSame(
			[ 'features/shared.feature:3', 'features/shared.feature:10' ],
			$plan['shared']
		);

		// Leading chunks isolate the heaviest scenarios one per chunk, heaviest first.
		$this->assertSame( [ 'features/heavy.feature:3' ], $plan['chunks'][0] );
		$this->assertSame( [ 'features/heavy.feature:20' ], $plan['chunks'][1] );
		$this->assertSame( [ 'features/heavy.feature:40' ], $plan['chunks'][2] );
		$this->assertCount( 1, $plan['chunks'][3] );

		// Body chunks are larger than tail chunks to amortize Behat startup while bounding tail skew.
		$body_size = count( $plan['chunks'][4] );
		$tail_size = count( $plan['chunks'][ count( $plan['chunks'] ) - 1 ] );
		$this->assertGreaterThan( $tail_size, $body_size );

		// Every scenario appears exactly once across shared + chunks.
		$all = $plan['shared'];
		foreach ( $plan['chunks'] as $chunk ) {
			$this->assertNotEmpty( $chunk );
			$all = array_merge( $all, $chunk );
		}
		$expected = array_column( $scenarios, 'path' );
		sort( $all );
		sort( $expected );
		$this->assertSame( $expected, $all );
	}

	public function test_create_chunks_edge_cases(): void {
		// All shared scenarios -> no independent chunks.
		$all_shared = wp_cli_tests_create_chunks(
			[
				[
					'path'   => 'features/s.feature:3',
					'cost'   => 10,
					'shared' => true,
				],
			],
			4
		);
		$this->assertSame( [ 'features/s.feature:3' ], $all_shared['shared'] );
		$this->assertSame( [], $all_shared['chunks'] );

		// Fewer independent scenarios than workers -> one chunk each.
		$few = wp_cli_tests_create_chunks(
			[
				[
					'path'   => 'features/a.feature:3',
					'cost'   => 5,
					'shared' => false,
				],
				[
					'path'   => 'features/b.feature:3',
					'cost'   => 20,
					'shared' => false,
				],
			],
			4
		);
		$this->assertSame(
			[ [ 'features/b.feature:3' ], [ 'features/a.feature:3' ] ],
			$few['chunks']
		);

		// Single worker -> single combined chunk.
		$single = wp_cli_tests_create_chunks(
			[
				[
					'path'   => 'features/a.feature:3',
					'cost'   => 5,
					'shared' => false,
				],
				[
					'path'   => 'features/b.feature:3',
					'cost'   => 20,
					'shared' => false,
				],
			],
			1
		);
		$this->assertSame(
			[ [ 'features/b.feature:3', 'features/a.feature:3' ] ],
			$single['chunks']
		);
	}

	public function test_claim_next_chunk_is_atomic_across_concurrent_processes(): void {
		$cursor_file  = $this->temp_dir . '/queue.cursor';
		$total_chunks = 60;
		file_put_contents( $cursor_file, "0\n" );

		$runner = dirname( dirname( __DIR__ ) ) . '/utils/behat-parallel.php';
		$code   = 'define( "WP_CLI_TESTS_BEHAT_PARALLEL_LIBRARY", true );'
			. 'require ' . var_export( $runner, true ) . ';'
			. '$claimed = [];'
			. '$id = wp_cli_tests_claim_next_chunk( $argv[1], (int) $argv[2] );'
			. 'while ( null !== $id ) { $claimed[] = $id; usleep( 500 ); $id = wp_cli_tests_claim_next_chunk( $argv[1], (int) $argv[2] ); }'
			. 'echo implode( ",", $claimed );';

		$procs = [];
		for ( $i = 0; $i < 6; $i++ ) {
			$cmd  = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' -- ' . escapeshellarg( $cursor_file ) . ' ' . escapeshellarg( (string) $total_chunks );
			$proc = proc_open( $cmd, [ 1 => [ 'pipe', 'w' ] ], $pipes );
			$this->assertIsResource( $proc );
			$procs[] = [
				'proc' => $proc,
				'pipe' => $pipes[1],
			];
		}

		$all_claimed = [];
		foreach ( $procs as $item ) {
			$out = trim( (string) stream_get_contents( $item['pipe'] ) );
			fclose( $item['pipe'] );
			$this->assertSame( 0, proc_close( $item['proc'] ) );
			if ( '' !== $out ) {
				foreach ( explode( ',', $out ) as $value ) {
					$all_claimed[] = (int) $value;
				}
			}
		}

		sort( $all_claimed );
		$this->assertSame( range( 0, $total_chunks - 1 ), $all_claimed );
		$this->assertNull( wp_cli_tests_claim_next_chunk( $cursor_file, $total_chunks ) );
	}

	public function test_parallel_work_stealing_runs_every_scenario_once_and_keeps_shared_on_worker_zero(): void {
		$scenarios = [];
		for ( $i = 1; $i <= 13; $i++ ) {
			$scenarios[ "Independent {$i}" ] = [
				'Given an empty directory',
				'When I run `wp cli version`',
			];
		}
		$scenarios['Shared server'] = [
			'Given an empty directory',
			'And a PHP built-in web server',
		];
		$scenarios['Shared tmp']    = [
			'Given an empty directory',
			'When I run `ls /tmp/`',
		];
		$this->write_feature( 'parallel.feature', $scenarios );

		$expected = [];
		$lines    = file( $this->temp_dir . '/features/parallel.feature' );
		$this->assertIsArray( $lines );
		foreach ( $lines as $number => $line ) {
			if ( preg_match( '/^\s*Scenario:/', $line ) ) {
				$expected[] = 'features/parallel.feature:' . ( $number + 1 );
			}
		}
		$shared_expected = array_slice( $expected, -2 );
		sort( $expected );

		$result = $this->run_parallel( 3 );
		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Running 15 scenarios in 3 parallel workers', $result['output'] );

		$base_dir = $this->get_base_dir();
		$ran      = [];
		$worker0  = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$state_file = "{$base_dir}/worker-{$i}.state.json";
			$this->assertFileExists( $state_file );
			$state = json_decode( (string) file_get_contents( $state_file ), true );
			$this->assertIsArray( $state );
			$this->assertIsArray( $state['ran'] );
			$ran = array_merge( $ran, $state['ran'] );
			if ( 0 === $i ) {
				$worker0 = $state['ran'];
			}
		}

		sort( $ran );
		$this->assertSame( $expected, $ran );

		foreach ( $shared_expected as $shared_path ) {
			$this->assertContains( $shared_path, $worker0, 'Shared scenarios must execute on worker 0.' );
		}
	}

	public function test_worker_gives_each_chunk_a_unique_coverage_id_and_records_failures(): void {
		$work_dir = $this->temp_dir . '/worker-test';
		mkdir( $work_dir, 0777, true );

		$shared_file = "{$work_dir}/worker-0-shared.scenarios";
		$chunk0_file = "{$work_dir}/chunk-0.scenarios";
		$chunk1_file = "{$work_dir}/chunk-1.scenarios";
		$chunk2_file = "{$work_dir}/chunk-2.scenarios";

		file_put_contents( $shared_file, "features/shared.feature:3\n" );
		file_put_contents( $chunk0_file, "features/pass.feature:3\n" );
		file_put_contents( $chunk1_file, "features/fail.feature:3\nfeatures/fail.feature:10\n" );
		file_put_contents( $chunk2_file, "features/crash.feature:3\nfeatures/crash.feature:12\n" );

		$cursor_file = "{$work_dir}/queue.cursor";
		file_put_contents( $cursor_file, "0\n" );

		$coverage_log = "{$work_dir}/coverage-ids.log";
		$mock_behat   = "{$work_dir}/mock-behat.php";
		file_put_contents(
			$mock_behat,
			<<<'PHP'
<?php
$log_file = $argv[1];
$list     = $argv[2];
$cov_id   = (string) getenv( 'WP_CLI_TEST_COVERAGE_ID' );
file_put_contents( $log_file, $cov_id . "\n", FILE_APPEND );
$contents = (string) file_get_contents( $list );
if ( false !== strpos( $contents, 'features/fail.feature:3' ) ) {
	echo "1 Failing scenario # features/fail.feature:3\n";
	exit( 1 );
}
if ( false !== strpos( $contents, 'features/crash.feature:3' ) ) {
	echo "Fatal error: simulated crash\n";
	exit( 255 );
}
echo "OK\n";
exit( 0 );
PHP
		);

		$config_file = "{$work_dir}/queue-config.json";
		file_put_contents(
			$config_file,
			(string) json_encode(
				[
					'base_dir'        => $work_dir,
					'cursor_file'     => $cursor_file,
					'chunks'          => [ $chunk0_file, $chunk1_file, $chunk2_file ],
					'shared_file'     => $shared_file,
					'command_prefix'  => [ PHP_BINARY, $mock_behat, $coverage_log ],
					'coverage_prefix' => 'shard-2-',
				]
			)
		);

		ob_start();
		$exit_code = wp_cli_tests_run_worker( $config_file, 0 );
		ob_end_clean();

		$this->assertSame( 255, $exit_code );

		$coverage_ids = array_values( array_filter( explode( "\n", (string) file_get_contents( $coverage_log ) ) ) );
		$this->assertSame(
			[
				'shard-2-worker-0-shared',
				'shard-2-worker-0-c0',
				'shard-2-worker-0-c1',
				'shard-2-worker-0-c2',
			],
			$coverage_ids
		);

		$state = json_decode( (string) file_get_contents( "{$work_dir}/worker-0.state.json" ), true );
		$this->assertIsArray( $state );
		$this->assertSame( 4, $state['chunks'] );
		$this->assertSame( 6, $state['scenarios'] );
		$this->assertSame(
			[
				'features/fail.feature:3',
				'features/crash.feature:3',
				'features/crash.feature:12',
			],
			$state['failed']
		);
	}

	public function test_docker_worker_command_uses_persistent_worker_loop(): void {
		$command = wp_cli_tests_docker_worker_command(
			'wp-cli-tests-deadbeef-2',
			'wp-cli-tests-php:8.2',
			null,
			[ $this->temp_dir ],
			[ '--format=progress' ],
			null,
			[
				'runner' => '/tmp/base/worker-runner.php',
				'config' => '/tmp/base/queue-config.json',
				'index'  => 2,
			]
		);

		$this->assertStringContainsString( 'docker run --rm --name', $command );
		$this->assertStringContainsString( 'worker-runner.php', $command );
		$this->assertStringContainsString( '--worker', $command );
		$this->assertStringContainsString( 'queue-config.json', $command );
		$this->assertStringNotContainsString( 'run-behat-tests', $command );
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
	 * Run the runner with a single worker, as run-behat-tests does for a shard.
	 *
	 * @param string   $shard     Value of WP_CLI_TEST_SHARD.
	 * @param string[] $user_args Arguments passed to run-behat-tests.
	 * @return array{output: string, exit_code: int}
	 */
	private function run_shard( $shard, array $user_args = [] ): array {
		return $this->run_runner( 1, $shard, $user_args );
	}

	/**
	 * Run the runner with multiple parallel workers using --dry-run.
	 *
	 * @param int      $workers   Number of parallel workers.
	 * @param string[] $user_args Arguments passed to run-behat-tests.
	 * @return array{output: string, exit_code: int}
	 */
	private function run_parallel( int $workers, array $user_args = [] ): array {
		return $this->run_runner( $workers, '', $user_args );
	}

	/**
	 * Invoke utils/behat-parallel.php in the temporary project directory.
	 *
	 * @param int      $workers   Number of parallel workers.
	 * @param string   $shard     Value of WP_CLI_TEST_SHARD, or empty string for none.
	 * @param string[] $user_args Arguments passed to run-behat-tests.
	 * @return array{output: string, exit_code: int}
	 */
	private function run_runner( int $workers, string $shard, array $user_args = [] ): array {
		$script  = dirname( dirname( __DIR__ ) ) . '/utils/behat-parallel.php';
		$command = array_merge( [ PHP_BINARY, $script, (string) $workers, '--dry-run', '--format=progress', '--' ], $user_args );

		$env = array_merge(
			getenv(),
			[
				'WP_CLI_TEST_SHARD'     => $shard,
				'WP_CLI_TEST_DOCKER'    => '0',
				'BEHAT_FEATURES_FOLDER' => 'features',
			]
		);
		unset( $env['WP_CLI_TEST_COVERAGE'], $env['BEHAT_PARAMS'] );

		// As run-behat-tests does for a Behat that does not read behat.yml.
		$converter = proc_open(
			escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( dirname( __DIR__ ) ) . '/utils/behat-config.php' ),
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
	 * Get the scenarios the last run handed to Behat for its shard.
	 *
	 * @return string[]
	 */
	private function get_shard_scenarios(): array {
		$list = $this->get_base_dir() . '/shard.scenarios';
		$this->assertFileExists( $list );

		return array_values( array_filter( explode( "\n", (string) file_get_contents( $list ) ) ) );
	}

	/**
	 * Directory the runner keeps its state in, which depends on the project directory.
	 */
	private function get_base_dir(): string {
		return sys_get_temp_dir() . '/wp-cli-test-parallel-' . substr( md5( (string) realpath( $this->temp_dir ) ), 0, 8 );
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
