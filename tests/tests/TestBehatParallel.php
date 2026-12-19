<?php

namespace WP_CLI\Tests\Tests;

use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

/**
 * Splitting the scenarios across machines through WP_CLI_TEST_SHARD.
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
		$script  = dirname( dirname( __DIR__ ) ) . '/utils/behat-parallel.php';
		$command = array_merge( [ PHP_BINARY, $script, '1', '--dry-run', '--format=progress', '--' ], $user_args );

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
