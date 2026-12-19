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
		mkdir( $this->temp_dir . '/tmp', 0777, true );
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
		$cursor_file  = $this->temp_dir . '/queue.journal';
		$total_chunks = 60;
		file_put_contents( $cursor_file, '' );

		$runner = dirname( dirname( __DIR__ ) ) . '/utils/behat-parallel.php';
		$code   = 'define( "WP_CLI_TESTS_BEHAT_PARALLEL_LIBRARY", true );'
			. 'require ' . var_export( $runner, true ) . ';'
			. '$claimed = [];'
			. 'while ( true ) {'
			. '  $id = wp_cli_tests_claim_next_chunk( $argv[1], (int) $argv[2] );'
			. '  if ( null === $id ) { break; }'
			. '  if ( false === $id ) { exit( 2 ); }'
			. '  $claimed[] = $id;'
			. '  usleep( 500 );'
			. '}'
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
		$this->assertSame( implode( "\n", range( 0, $total_chunks - 1 ) ) . "\n", (string) file_get_contents( $cursor_file ) );
	}

	public function test_claim_next_chunk_distinguishes_errors_from_exhaustion(): void {
		// Non-existent parent directory causes fopen() failure -> false (not null).
		$missing_path = $this->temp_dir . '/does-not-exist/queue.journal';
		$this->assertFalse( wp_cli_tests_claim_next_chunk( $missing_path, 3 ) );

		// Corrupt non-integer content -> false.
		$corrupt = $this->temp_dir . '/corrupt.journal';
		file_put_contents( $corrupt, "0\ngarbage\n" );
		$this->assertFalse( wp_cli_tests_claim_next_chunk( $corrupt, 5 ) );

		// Truncated entry missing trailing newline -> false.
		$unterminated = $this->temp_dir . '/unterminated.journal';
		file_put_contents( $unterminated, "0\n1" );
		$this->assertFalse( wp_cli_tests_claim_next_chunk( $unterminated, 5 ) );

		// Out-of-sequence journal entry -> false.
		$out_of_order = $this->temp_dir . '/out-of-order.journal';
		file_put_contents( $out_of_order, "0\n2\n" );
		$this->assertFalse( wp_cli_tests_claim_next_chunk( $out_of_order, 5 ) );

		// Valid empty journal claims 0, 1, 2 in append-only order, then returns null on exhaustion.
		$valid = $this->temp_dir . '/valid.journal';
		file_put_contents( $valid, '' );
		$this->assertSame( 0, wp_cli_tests_claim_next_chunk( $valid, 3 ) );
		$this->assertSame( 1, wp_cli_tests_claim_next_chunk( $valid, 3 ) );
		$this->assertSame( 2, wp_cli_tests_claim_next_chunk( $valid, 3 ) );
		$this->assertNull( wp_cli_tests_claim_next_chunk( $valid, 3 ) );
		$this->assertSame( "0\n1\n2\n", (string) file_get_contents( $valid ) );

		// Removing a live journal mid-run must fail immediately instead of restarting from 0.
		$removed = $this->temp_dir . '/removed.journal';
		file_put_contents( $removed, '' );
		$this->assertSame( 0, wp_cli_tests_claim_next_chunk( $removed, 3 ) );
		unlink( $removed );
		$this->assertFalse( wp_cli_tests_claim_next_chunk( $removed, 3 ) );
		$this->assertFileDoesNotExist( $removed );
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

		$result = $this->run_parallel( 3, [ '--format=pretty' ] );
		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertStringContainsString( 'Running 15 scenarios in 3 parallel workers', $result['output'] );

		// Parse each worker's executed scenario paths from Behat's pretty output sections.
		$sections = preg_split( '/^--- Worker (\d+) \(/m', $result['output'], -1, PREG_SPLIT_DELIM_CAPTURE );
		$this->assertIsArray( $sections );

		$ran           = [];
		$worker0       = [];
		$section_count = count( $sections );
		for ( $i = 1; $i + 1 < $section_count; $i += 2 ) {
			$worker_id = (int) $sections[ $i ];
			preg_match_all( '/#\s*(features\/parallel\.feature:\d+)/', $sections[ $i + 1 ], $matches );
			$ran = array_merge( $ran, $matches[1] );
			if ( 0 === $worker_id ) {
				$worker0 = $matches[1];
			}
		}

		sort( $ran );
		$this->assertSame( $expected, $ran );

		foreach ( $shared_expected as $shared_path ) {
			$this->assertContains( $shared_path, $worker0, 'Shared scenarios must execute on worker 0.' );
		}

		// Per-run temporary directory is cleaned up after the run finishes.
		$leftover_runs = glob( $this->get_base_dir() . '/run-*' );
		$this->assertSame( [], is_array( $leftover_runs ) ? $leftover_runs : [] );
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

		$cursor_file = "{$work_dir}/queue.journal";
		file_put_contents( $cursor_file, '' );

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
					'run_dir'         => $work_dir,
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

	public function test_worker_fails_on_queue_error_and_missing_chunk(): void {
		$work_dir = $this->temp_dir . '/worker-error-test';
		mkdir( $work_dir, 0777, true );

		// Corrupt claim journal must cause the worker to exit non-zero instead of treating it as empty.
		$corrupt_journal = "{$work_dir}/corrupt.journal";
		file_put_contents( $corrupt_journal, "not-a-number\n" );
		$chunk0 = "{$work_dir}/chunk-0.scenarios";
		file_put_contents( $chunk0, "features/a.feature:3\n" );

		$config_corrupt = "{$work_dir}/config-corrupt.json";
		file_put_contents(
			$config_corrupt,
			(string) json_encode(
				[
					'run_dir'         => $work_dir,
					'cursor_file'     => $corrupt_journal,
					'chunks'          => [ $chunk0 ],
					'shared_file'     => null,
					'command_prefix'  => [ PHP_BINARY, '-r', 'exit(0);' ],
					'coverage_prefix' => '',
				]
			)
		);

		$this->assertSame( 1, wp_cli_tests_run_worker( $config_corrupt, 0 ) );

		// Missing chunk file must also fail instead of silently skipping.
		$valid_journal = "{$work_dir}/valid.journal";
		file_put_contents( $valid_journal, '' );
		$config_missing = "{$work_dir}/config-missing.json";
		file_put_contents(
			$config_missing,
			(string) json_encode(
				[
					'run_dir'         => $work_dir,
					'cursor_file'     => $valid_journal,
					'chunks'          => [ "{$work_dir}/does-not-exist.scenarios" ],
					'shared_file'     => null,
					'command_prefix'  => [ PHP_BINARY, '-r', 'exit(0);' ],
					'coverage_prefix' => '',
				]
			)
		);

		$this->assertSame( 1, wp_cli_tests_run_worker( $config_missing, 1 ) );
	}

	public function test_worker_allows_filtered_empty_chunk_only_when_enabled(): void {
		$work_dir = $this->temp_dir . '/worker-empty-chunk';
		mkdir( $work_dir, 0777, true );

		$chunk0 = "{$work_dir}/chunk-0.scenarios";
		file_put_contents( $chunk0, "features/filtered.feature:3\n" );

		$mock_empty = "{$work_dir}/mock-empty-behat.php";
		file_put_contents(
			$mock_empty,
			<<<'PHP'
<?php
echo "Aucun scénario\nAucune étape\n0m0.01s\nNo specifications found at path(s) `{$argv[1]}`.\n";
exit( 1 );
PHP
		);

		// When allow_empty_chunks is true (e.g. Docker container-side tag filter), exit 0 and mark paths processed.
		$journal_allowed = "{$work_dir}/allowed.journal";
		file_put_contents( $journal_allowed, '' );
		$config_allowed = "{$work_dir}/config-allowed.json";
		file_put_contents(
			$config_allowed,
			(string) json_encode(
				[
					'run_dir'            => $work_dir,
					'cursor_file'        => $journal_allowed,
					'chunks'             => [ $chunk0 ],
					'shared_file'        => null,
					'command_prefix'     => [ PHP_BINARY, $mock_empty ],
					'coverage_prefix'    => '',
					'allow_empty_chunks' => true,
				]
			)
		);

		ob_start();
		$allowed_code = wp_cli_tests_run_worker( $config_allowed, 0 );
		ob_end_clean();

		$this->assertSame( 0, $allowed_code );
		$allowed_state = json_decode( (string) file_get_contents( "{$work_dir}/worker-0.state.json" ), true );
		$this->assertIsArray( $allowed_state );
		$this->assertSame( [ 'features/filtered.feature:3' ], $allowed_state['ran'] );
		$this->assertSame( [], $allowed_state['failed'] );

		// When allow_empty_chunks is false (unfiltered run), the same error must fail and record failures.
		$journal_strict = "{$work_dir}/strict.journal";
		file_put_contents( $journal_strict, '' );
		$config_strict = "{$work_dir}/config-strict.json";
		file_put_contents(
			$config_strict,
			(string) json_encode(
				[
					'run_dir'            => $work_dir,
					'cursor_file'        => $journal_strict,
					'chunks'             => [ $chunk0 ],
					'shared_file'        => null,
					'command_prefix'     => [ PHP_BINARY, $mock_empty ],
					'coverage_prefix'    => '',
					'allow_empty_chunks' => false,
				]
			)
		);

		ob_start();
		$strict_code = wp_cli_tests_run_worker( $config_strict, 1 );
		ob_end_clean();

		$this->assertSame( 1, $strict_code );
		$strict_state = json_decode( (string) file_get_contents( "{$work_dir}/worker-1.state.json" ), true );
		$this->assertIsArray( $strict_state );
		$this->assertSame( [ 'features/filtered.feature:3' ], $strict_state['failed'] );
	}

	public function test_parallel_filtered_tags_run_cleanly_for_equals_and_space_forms(): void {
		$contents = "Feature: Filtered\n";
		for ( $i = 1; $i <= 4; $i++ ) {
			$contents .= "\n  @require-sqlite\n  Scenario: SQLite {$i}\n    Given an empty directory\n";
		}
		for ( $i = 1; $i <= 8; $i++ ) {
			$contents .= "\n  Scenario: Other {$i}\n    Given an empty directory\n";
		}
		file_put_contents( $this->temp_dir . '/features/filtered.feature', $contents );

		foreach ( [ [ '--tags=@require-sqlite' ], [ '--tags', '@require-sqlite' ] ] as $tag_args ) {
			$result = $this->run_parallel( 4, $tag_args );
			$this->assertSame( 0, $result['exit_code'], $result['output'] );
			$this->assertStringContainsString( 'Running 4 scenarios in 4 parallel workers (4 chunks).', $result['output'] );
			$this->assertStringNotContainsString( 'No specifications found', $result['output'] );
		}
	}

	public function test_parallel_filtered_runs_handle_locale_tag_expressions_and_suite_filters(): void {
		mkdir( $this->temp_dir . '/features/bootstrap', 0777, true );
		$ctx_code = PHP_VERSION_ID >= 80000
			? "<?php\nuse Behat\\Behat\\Context\\Context;\nuse Behat\\Step\\Given;\nclass PassContext implements Context {\n\t#[Given('/^an empty directory$/')]\n\tpublic function empty_dir() {}\n}\n"
			: "<?php\nuse Behat\\Behat\\Context\\Context;\nclass PassContext implements Context {\n\t/** @Given /^an empty directory$/ */\n\tpublic function empty_dir() {}\n}\n";
		file_put_contents( $this->temp_dir . '/features/bootstrap/PassContext.php', $ctx_code );

		// Suite-configured filters in behat.yml can leave individual chunks empty even under --strict --lang=fr.
		file_put_contents(
			$this->temp_dir . '/behat.yml',
			"default:\n  suites:\n    default:\n      contexts:\n        - PassContext\n      filters:\n        tags: '~@suite-excluded'\n"
		);
		$suite_contents = "Feature: Suite filter\n";
		for ( $i = 1; $i <= 6; $i++ ) {
			$suite_contents .= "\n  @suite-excluded\n  Scenario: Suite excluded {$i}\n    Given an empty directory\n";
		}
		$suite_contents .= "\n  Scenario: Suite kept\n    Given an empty directory\n";
		file_put_contents( $this->temp_dir . '/features/expr.feature', $suite_contents );

		$suite_filtered = $this->run_runner( 4, '', [ '--strict', '--lang=fr' ], [], false );
		$this->assertSame( 0, $suite_filtered['exit_code'], $suite_filtered['output'] );
		$this->assertStringNotContainsString( 'No specifications found', $suite_filtered['output'] );

		// Exercise --tag-expression with --strict --lang=fr when supported (Behat 3.33+).
		$help_output = [];
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $this->temp_dir . '/vendor/bin/behat' ) . ' --help 2>&1', $help_output );
		if ( false !== strpos( implode( "\n", $help_output ), '--tag-expression' ) ) {
			file_put_contents(
				$this->temp_dir . '/behat.yml',
				"default:\n  suites:\n    default:\n      contexts:\n        - PassContext\n"
			);
			$contents = "Feature: Localized tag expression\n";
			for ( $i = 1; $i <= 4; $i++ ) {
				$contents .= "\n  @require-sqlite @skip-windows\n  Scenario: Excluded by tag-expression {$i}\n    Given an empty directory\n";
			}
			for ( $i = 1; $i <= 2; $i++ ) {
				$contents .= "\n  @require-sqlite\n  Scenario: Kept SQLite {$i}\n    Given an empty directory\n";
			}
			file_put_contents( $this->temp_dir . '/features/expr.feature', $contents );

			$localized = $this->run_runner(
				4,
				'',
				[ '--strict', '--tags=@require-sqlite', '--tag-expression=not @skip-windows', '--lang=fr' ],
				[],
				false
			);
			$this->assertSame( 0, $localized['exit_code'], $localized['output'] );
			$this->assertStringNotContainsString( 'No specifications found', $localized['output'] );

			// Under --strict, when EVERY chunk in an unsharded run is filtered out, the run must still fail.
			$all_filtered = $this->run_runner(
				4,
				'',
				[ '--strict', '--lang=fr', '--tag-expression=@does-not-exist' ],
				[],
				false
			);
			$this->assertNotSame( 0, $all_filtered['exit_code'], 'All-empty unsharded --strict run must fail: ' . $all_filtered['output'] );
		}
	}

	public function test_mixed_top_level_and_nested_features_are_all_discovered_and_run(): void {
		// One passing top-level scenario (empty steps so --strict passes) plus one failing nested scenario.
		file_put_contents(
			$this->temp_dir . '/features/top.feature',
			"Feature: Top level\n\n  Scenario: Top passing\n"
		);
		mkdir( $this->temp_dir . '/features/nested', 0777, true );
		file_put_contents(
			$this->temp_dir . '/features/nested/deep.feature',
			"Feature: Nested\n\n  Scenario: Nested failing\n    Given an undefined step\n"
		);

		$result = $this->run_parallel( 4, [ '--strict' ] );
		$this->assertNotSame( 0, $result['exit_code'], 'Mixed top-level and nested features must not skip failing nested scenarios: ' . $result['output'] );
		$this->assertStringContainsString( 'Running 2 scenarios', $result['output'] );
	}

	public function test_empty_nonrecursive_discovery_defers_to_behat_instead_of_silently_passing(): void {
		$this->write_feature(
			'nested.feature',
			[
				'Strict failing scenario' => [ 'Given an undefined step' ],
			]
		);

		// Point BEHAT_FEATURES_FOLDER at '.' where non-recursive glob finds no *.feature files,
		// while behat.yml's default suite still loads features/nested.feature.
		$result = $this->run_runner( 4, '', [ '--strict' ], [ 'BEHAT_FEATURES_FOLDER' => '.' ] );
		$this->assertNotSame( 0, $result['exit_code'], 'Must not silently exit 0 when Behat suite has failing nested features: ' . $result['output'] );
	}

	public function test_single_scenario_parallel_run_updates_and_clears_failure_tracking(): void {
		$contents = "Feature: Single match\n"
			. "\n  @require-mysql\n  Scenario: Only MySQL scenario\n    Given an empty directory\n"
			. "\n  Scenario: Other scenario\n    Given an empty directory\n";
		file_put_contents( $this->temp_dir . '/features/single.feature', $contents );

		$failures_file = $this->temp_dir . '/tmp/wp-cli-test-parallel-failures.scenarios';
		file_put_contents(
			$failures_file,
			"features/old1.feature:3\nfeatures/old2.feature:3\nfeatures/old3.feature:3\nfeatures/old4.feature:3\n"
		);

		// A failing single-scenario parallel run must overwrite stale failures with only the new failure.
		$fail = $this->run_parallel( 4, [ '--tags=@require-mysql', '--strict' ] );
		$this->assertNotSame( 0, $fail['exit_code'], $fail['output'] );
		$this->assertFileExists( $failures_file );
		$recorded = array_values( array_filter( explode( "\n", (string) file_get_contents( $failures_file ) ) ) );
		$this->assertSame( [ 'features/single.feature:4' ], $recorded );

		// A subsequent passing single-scenario parallel run must remove the failures file.
		$pass = $this->run_parallel( 4, [ '--tags=@require-mysql' ] );
		$this->assertSame( 0, $pass['exit_code'], $pass['output'] );
		$this->assertFileDoesNotExist( $failures_file );
	}

	public function test_all_shared_parallel_run_uses_worker_zero_and_records_failures(): void {
		$this->write_feature(
			'shared-only.feature',
			[
				'Shared one' => [ 'Given an empty directory', 'And a PHP built-in web server' ],
				'Shared two' => [ 'Given an empty directory', 'When I run `ls /tmp/`' ],
			]
		);

		// Passing all-shared run flows through worker 0 (not bypassed).
		$pass = $this->run_parallel( 4 );
		$this->assertSame( 0, $pass['exit_code'], $pass['output'] );
		$this->assertStringContainsString( 'Running 2 scenarios in 1 parallel worker (1 chunk).', $pass['output'] );
		$this->assertStringContainsString( '--- Worker 0 (2 scenarios, 1 chunk,', $pass['output'] );

		// Failing all-shared run (--strict fails on undefined steps in contexts: []) records failures in isolated TMPDIR.
		$fail = $this->run_parallel( 4, [ '--strict' ] );
		$this->assertNotSame( 0, $fail['exit_code'], $fail['output'] );

		$failures_file = $this->temp_dir . '/tmp/wp-cli-test-parallel-failures.scenarios';
		$this->assertFileExists( $failures_file );
		$recorded = array_values( array_filter( explode( "\n", (string) file_get_contents( $failures_file ) ) ) );
		sort( $recorded );
		$this->assertSame(
			[
				'features/shared-only.feature:3',
				'features/shared-only.feature:7',
			],
			$recorded
		);
	}

	public function test_concurrent_parallel_runs_in_same_checkout_do_not_interfere(): void {
		$scenarios = [];
		for ( $i = 1; $i <= 10; $i++ ) {
			$scenarios[ "Concurrent {$i}" ] = [ 'Given an empty directory' ];
		}
		$this->write_feature( 'concurrent.feature', $scenarios );

		$run_a = $this->start_runner_process( 3, '', [] );
		$run_b = $this->start_runner_process( 3, '', [] );

		$result_a = $this->finish_runner_process( $run_a );
		$result_b = $this->finish_runner_process( $run_b );

		$this->assertSame( 0, $result_a['exit_code'], $result_a['output'] );
		$this->assertSame( 0, $result_b['exit_code'], $result_b['output'] );
		$this->assertStringContainsString( 'Running 10 scenarios in 3 parallel workers', $result_a['output'] );
		$this->assertStringContainsString( 'Running 10 scenarios in 3 parallel workers', $result_b['output'] );

		$leftover_runs = glob( $this->get_base_dir() . '/run-*' );
		$this->assertSame( [], is_array( $leftover_runs ) ? $leftover_runs : [] );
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

	public function test_docker_context_hash_is_deterministic_and_sensitive_to_changes(): void {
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

		$process = proc_open(
			escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $matches[1] ) . ' 2>&1',
			[ 1 => [ 'pipe', 'w' ] ],
			$pipes,
			$repo_root
		);
		$this->assertIsResource( $process );

		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );

		$this->assertSame( 0, proc_close( $process ), $output );
		$this->assertSame( wp_cli_tests_docker_context_hash(), trim( $output ) );
	}

	public function test_docker_php_image_uses_local_then_pull_then_build_fallback(): void {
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
	 * @param int                   $workers   Number of parallel workers.
	 * @param string                $shard     Value of WP_CLI_TEST_SHARD, or empty string for none.
	 * @param string[]              $user_args Arguments passed to run-behat-tests.
	 * @param array<string, string> $extra_env Additional environment overrides.
	 * @param bool                  $dry_run   Whether to pass `--dry-run` to Behat.
	 * @return array{output: string, exit_code: int}
	 */
	private function run_runner( int $workers, string $shard, array $user_args = [], array $extra_env = [], bool $dry_run = true ): array {
		return $this->finish_runner_process( $this->start_runner_process( $workers, $shard, $user_args, $extra_env, $dry_run ) );
	}

	/**
	 * Start utils/behat-parallel.php in the temporary project directory with an isolated TMPDIR.
	 *
	 * @param int                   $workers   Number of parallel workers.
	 * @param string                $shard     Value of WP_CLI_TEST_SHARD, or empty string for none.
	 * @param string[]              $user_args Arguments passed to run-behat-tests.
	 * @param array<string, string> $extra_env Additional environment overrides.
	 * @param bool                  $dry_run   Whether to pass `--dry-run` to Behat.
	 * @return array{proc: resource, pipe: resource}
	 */
	private function start_runner_process( int $workers, string $shard, array $user_args = [], array $extra_env = [], bool $dry_run = true ): array {
		$script      = dirname( dirname( __DIR__ ) ) . '/utils/behat-parallel.php';
		$format_args = [ '--format=progress' ];
		foreach ( $user_args as $arg ) {
			if ( 0 === strpos( $arg, '--format' ) || '-f' === $arg ) {
				$format_args = [];
				break;
			}
		}

		$base_args = $dry_run ? [ '--dry-run' ] : [];
		$command   = array_merge( [ PHP_BINARY, $script, (string) $workers ], $base_args, $format_args, [ '--' ], $user_args );

		$isolated_tmp = $this->temp_dir . '/tmp';
		$env          = array_merge(
			getenv(),
			[
				'TMPDIR'                => $isolated_tmp,
				'TEMP'                  => $isolated_tmp,
				'TMP'                   => $isolated_tmp,
				'WP_CLI_TEST_SHARD'     => $shard,
				'WP_CLI_TEST_DOCKER'    => '0',
				'BEHAT_FEATURES_FOLDER' => 'features',
			],
			$extra_env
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

		return [
			'proc' => $process,
			'pipe' => $pipes[1],
		];
	}

	/**
	 * Collect output and exit code from a started runner subprocess.
	 *
	 * @param array{proc: resource, pipe: resource} $handle
	 * @return array{output: string, exit_code: int}
	 */
	private function finish_runner_process( array $handle ): array {
		$output = (string) stream_get_contents( $handle['pipe'] );
		fclose( $handle['pipe'] );

		return [
			'output'    => $output,
			'exit_code' => proc_close( $handle['proc'] ),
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
		return $this->temp_dir . '/tmp/wp-cli-test-parallel-' . substr( md5( (string) realpath( $this->temp_dir ) ), 0, 8 );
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
