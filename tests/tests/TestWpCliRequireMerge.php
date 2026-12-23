<?php

namespace WP_CLI\Tests\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_CLI\Process;
use WP_CLI\Tests\Context\FeatureContext;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

class TestWpCliRequireMerge extends TestCase {

	private function merge_inline( string $command, string $env_require, bool $is_windows ): string {
		$merge = Closure::bind(
			static function ( string $cmd, string $env, bool $win ): string {
				return FeatureContext::merge_inline_wp_cli_require( $cmd, $env, $win );
			},
			null,
			FeatureContext::class
		);

		return $merge( $command, $env_require, $is_windows );
	}

	/**
	 * @param array<string, string> $env
	 * @param array<string, string> $mocked_requests
	 * @return array{0: string, 1: array<string, string>}
	 */
	private function apply_require( FeatureContext $context, string $command, array $env, array $mocked_requests ): array {
		$apply = Closure::bind(
			static function ( FeatureContext $ctx, string $cmd, array $vars, array $mocks ): array {
				$ctx->mocked_requests = $mocks;
				return $ctx->apply_wp_cli_require( $cmd, $vars );
			},
			null,
			FeatureContext::class
		);

		return $apply( $context, $command, $env, $mocked_requests );
	}

	/**
	 * @return array<string, array{string, string, bool, string}>
	 */
	public static function data_merge_inline_wp_cli_require(): array {
		return [
			'unix empty env'               => [ 'WP_CLI_REQUIRE=env.php wp cli info', ' , ', false, 'WP_CLI_REQUIRE=env.php wp cli info' ],
			'unix nul byte in env'         => [ 'WP_CLI_REQUIRE=env.php wp cli info', "/cov\0.php", false, 'WP_CLI_REQUIRE=env.php wp cli info' ],
			'unix unquoted'                => [ 'WP_CLI_REQUIRE=env.php wp cli info', '/cov.php', false, "WP_CLI_REQUIRE='/cov.php,'env.php wp cli info" ],
			'unix double-quoted list'      => [ 'WP_CLI_REQUIRE="env.php,env-2.php" wp cli info', '/cov.php', false, "WP_CLI_REQUIRE='/cov.php,'\"env.php,env-2.php\" wp cli info" ],
			'unix single-quoted list'      => [ "WP_CLI_REQUIRE='env.php,env-2.php' wp cli info", '/cov.php', false, "WP_CLI_REQUIRE='/cov.php,''env.php,env-2.php' wp cli info" ],
			'unix surrounding vars'        => [ 'GITLAB_TOKEN= WP_CLI_REQUIRE=mock.php FOO=bar wp package list', '/cov.php,/mock.php', false, "GITLAB_TOKEN= WP_CLI_REQUIRE='/cov.php,/mock.php,'mock.php FOO=bar wp package list" ],
			'unix empty value'             => [ 'WP_CLI_REQUIRE= wp cli info', '/cov.php', false, "WP_CLI_REQUIRE='/cov.php' wp cli info" ],
			'unix empty double quotes'     => [ 'WP_CLI_REQUIRE="" wp cli info', '/cov.php', false, "WP_CLI_REQUIRE='/cov.php' wp cli info" ],
			'unix empty single quotes'     => [ "WP_CLI_REQUIRE='' wp cli info", '/cov.php', false, "WP_CLI_REQUIRE='/cov.php' wp cli info" ],
			'unix spaces and quote in env' => [ 'WP_CLI_REQUIRE=env.php wp cli info', "/tmp/it's a \$dir/cov.php", false, "WP_CLI_REQUIRE='/tmp/it'\\''s a \$dir/cov.php,'env.php wp cli info" ],
			'unix escaped space in value'  => [ 'WP_CLI_REQUIRE=my\\ env.php wp cli info', '/cov.php', false, "WP_CLI_REQUIRE='/cov.php,'my\\ env.php wp cli info" ],
			'unix self-ref plain'          => [ 'WP_CLI_REQUIRE="$WP_CLI_REQUIRE,env.php" wp cli info', '/cov.php', false, 'WP_CLI_REQUIRE="$WP_CLI_REQUIRE,env.php" wp cli info' ],
			'unix self-ref braced'         => [ 'WP_CLI_REQUIRE="${WP_CLI_REQUIRE:+$WP_CLI_REQUIRE,}env.php" wp cli info', '/cov.php', false, 'WP_CLI_REQUIRE="${WP_CLI_REQUIRE:+$WP_CLI_REQUIRE,}env.php" wp cli info' ],
			'unix self-ref single-quoted'  => [ "WP_CLI_REQUIRE='\$WP_CLI_REQUIRE' wp cli info", '/cov.php', false, "WP_CLI_REQUIRE='/cov.php,''\$WP_CLI_REQUIRE' wp cli info" ],
			'unix self-ref escaped'        => [ 'WP_CLI_REQUIRE="\\$WP_CLI_REQUIRE" wp cli info', '/cov.php', false, "WP_CLI_REQUIRE='/cov.php,'\"\\\$WP_CLI_REQUIRE\" wp cli info" ],
			'unix other var with prefix'   => [ 'WP_CLI_REQUIRE="$WP_CLI_REQUIRE_EXTRA" wp cli info', '/cov.php', false, "WP_CLI_REQUIRE='/cov.php,'\"\$WP_CLI_REQUIRE_EXTRA\" wp cli info" ],
			'unix duplicate uses last'     => [ 'WP_CLI_REQUIRE=a.php WP_CLI_REQUIRE=b.php wp cli info', '/cov.php', false, "WP_CLI_REQUIRE=a.php WP_CLI_REQUIRE='/cov.php,'b.php wp cli info" ],
			'unix non-leading in eval'     => [ "wp eval 'WP_CLI_REQUIRE=foo.php wp'", '/cov.php', false, "wp eval 'WP_CLI_REQUIRE=foo.php wp'" ],
			'unix non-leading after echo'  => [ 'echo WP_CLI_REQUIRE=foo.php wp', '/cov.php', false, 'echo WP_CLI_REQUIRE=foo.php wp' ],
			'unix different var name'      => [ 'MY_WP_CLI_REQUIRE=foo.php wp cli info', '/cov.php', false, 'MY_WP_CLI_REQUIRE=foo.php wp cli info' ],
			'unix unclosed quote'          => [ 'WP_CLI_REQUIRE="unclosed wp cli info', '/cov.php', false, 'WP_CLI_REQUIRE="unclosed wp cli info' ],
			'unix cmd subst in prior var'  => [ 'FOO=$(echo WP_CLI_REQUIRE=probe.php) wp cli info', '/cov.php', false, 'FOO=$(echo WP_CLI_REQUIRE=probe.php) wp cli info' ],
			'unix backtick in prior var'   => [ 'FOO=`echo WP_CLI_REQUIRE=probe.php` wp cli info', '/cov.php', false, 'FOO=`echo WP_CLI_REQUIRE=probe.php` wp cli info' ],
			'unix cmd subst in value'      => [ 'WP_CLI_REQUIRE=$(echo probe.php) wp cli info', '/cov.php', false, 'WP_CLI_REQUIRE=$(echo probe.php) wp cli info' ],
			'unix quoted cmd subst'        => [ 'WP_CLI_REQUIRE="$(echo probe.php)" wp cli info', '/cov.php', false, "WP_CLI_REQUIRE='/cov.php,'\"\$(echo probe.php)\" wp cli info" ],
			'unix standalone assignment'   => [ 'WP_CLI_REQUIRE=a.php', '/cov.php', false, 'WP_CLI_REQUIRE=a.php' ],
			'unix assignment before semi'  => [ 'WP_CLI_REQUIRE=a.php ; wp cli info', '/cov.php', false, 'WP_CLI_REQUIRE=a.php ; wp cli info' ],
			'unix already present'         => [ 'WP_CLI_REQUIRE=/cov.php,env.php wp cli info', '/cov.php', false, 'WP_CLI_REQUIRE=/cov.php,env.php wp cli info' ],
			'unix dynamic value'           => [ 'WP_CLI_REQUIRE=$DIR/env.php wp cli info', '/cov.php', false, "WP_CLI_REQUIRE='/cov.php,'\$DIR/env.php wp cli info" ],
			'win set unquoted'             => [ 'set WP_CLI_REQUIRE=env.php&& wp cli info', 'C:\\cov.php', true, 'set "WP_CLI_REQUIRE=C:\\cov.php,env.php"&& wp cli info' ],
			'win set list'                 => [ 'set WP_CLI_REQUIRE=env.php,env-2.php&& wp cli info', 'C:\\cov.php', true, 'set "WP_CLI_REQUIRE=C:\\cov.php,env.php,env-2.php"&& wp cli info' ],
			'win set quoted'               => [ 'set "WP_CLI_REQUIRE=env.php" && wp cli info', 'C:\\Program Files\\cov.php', true, 'set "WP_CLI_REQUIRE=C:\\Program Files\\cov.php,env.php" && wp cli info' ],
			'win set space before amp'     => [ 'set WP_CLI_REQUIRE=env.php && wp cli info', 'C:\\cov.php', true, 'set "WP_CLI_REQUIRE=C:\\cov.php,env.php" && wp cli info' ],
			'win set chained'              => [ 'set FOO=bar&& set WP_CLI_REQUIRE=env.php&& wp cli info', 'C:\\cov.php', true, 'set FOO=bar&& set "WP_CLI_REQUIRE=C:\\cov.php,env.php"&& wp cli info' ],
			'win set duplicate uses last'  => [ 'set WP_CLI_REQUIRE=a.php&& set WP_CLI_REQUIRE=b.php&& wp cli info', 'C:\\cov.php', true, 'set WP_CLI_REQUIRE=a.php&& set "WP_CLI_REQUIRE=C:\\cov.php,b.php"&& wp cli info' ],
			'win set case-insensitive'     => [ 'SET wp_cli_require=env.php&& wp cli info', 'C:\\cov.php', true, 'set "WP_CLI_REQUIRE=C:\\cov.php,env.php"&& wp cli info' ],
			'win set empty'                => [ 'set WP_CLI_REQUIRE=&& wp cli info', 'C:\\cov.php', true, 'set "WP_CLI_REQUIRE=C:\\cov.php"&& wp cli info' ],
			'win set empty quoted'         => [ 'set "WP_CLI_REQUIRE="&& wp cli info', 'C:\\cov.php', true, 'set "WP_CLI_REQUIRE=C:\\cov.php"&& wp cli info' ],
			'win set self-ref'             => [ 'set "WP_CLI_REQUIRE=%WP_CLI_REQUIRE%,env.php"&& wp cli info', 'C:\\cov.php', true, 'set "WP_CLI_REQUIRE=%WP_CLI_REQUIRE%,env.php"&& wp cli info' ],
			'win set non-leading'          => [ 'echo hi && set WP_CLI_REQUIRE=env.php&& wp cli info', 'C:\\cov.php', true, 'echo hi && set WP_CLI_REQUIRE=env.php&& wp cli info' ],
			'win set different var name'   => [ 'set MY_WP_CLI_REQUIRE=env.php&& wp cli info', 'C:\\cov.php', true, 'set MY_WP_CLI_REQUIRE=env.php&& wp cli info' ],
			'win set already present'      => [ 'set "WP_CLI_REQUIRE=C:\\cov.php,env.php"&& wp cli info', 'C:\\cov.php', true, 'set "WP_CLI_REQUIRE=C:\\cov.php,env.php"&& wp cli info' ],
			'win set percent in env'       => [ 'set WP_CLI_REQUIRE=env.php&& wp cli info', 'C:\\%TEMP%\\cov.php', true, 'set WP_CLI_REQUIRE=env.php&& wp cli info' ],
			'win quote in env'             => [ 'WP_CLI_REQUIRE=env.php wp cli info', 'C:\\"bad\\cov.php', true, 'WP_CLI_REQUIRE=env.php wp cli info' ],
			'win posix-style prefix'       => [ 'GITLAB_TOKEN= WP_CLI_REQUIRE=env.php wp cli info', 'C:\\Program Files\\cov.php', true, 'GITLAB_TOKEN= WP_CLI_REQUIRE="C:\\Program Files\\cov.php,env.php" wp cli info' ],
			'win posix-style quoted'       => [ 'WP_CLI_REQUIRE="env.php,env-2.php" wp cli info', 'C:\\cov.php', true, 'WP_CLI_REQUIRE="C:\\cov.php,env.php,env-2.php" wp cli info' ],
			'win posix-style empty'        => [ 'WP_CLI_REQUIRE= wp cli info', 'C:\\cov.php', true, 'WP_CLI_REQUIRE="C:\\cov.php" wp cli info' ],
			'win posix prefix before set'  => [ 'FOO=bar set WP_CLI_REQUIRE=env.php&& wp cli info', 'C:\\cov.php', true, 'FOO=bar set "WP_CLI_REQUIRE=C:\\cov.php,env.php"&& wp cli info' ],
		];
	}

	/**
	 * @dataProvider data_merge_inline_wp_cli_require
	 */
	#[DataProvider( 'data_merge_inline_wp_cli_require' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_merge_inline_wp_cli_require( string $command, string $env_require, bool $is_windows, string $expected ): void {
		$this->assertSame( $expected, $this->merge_inline( $command, $env_require, $is_windows ) );
		$this->assertSame( $expected, $this->merge_inline( $expected, $env_require, $is_windows ) );
	}

	public function test_unix_merged_command_evaluates_in_shell(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'POSIX shell evaluation test only runs on non-Windows.' );
		}

		$env_require = "/tmp/it's a \$dir/cov.php";
		$command     = 'WP_CLI_REQUIRE="env.php,$EXTRA" ' . escapeshellarg( PHP_BINARY ) . ' -r "echo getenv(\'WP_CLI_REQUIRE\');"';
		$merged      = $this->merge_inline( $command, $env_require, false );

		$result = Process::create(
			$merged,
			null,
			[
				'EXTRA' => 'two.php',
				'dir'   => 'WRONG',
			]
		)->run();

		$this->assertSame( 0, $result->return_code );
		$this->assertSame( $env_require . ',env.php,two.php', $result->stdout );
	}

	public function test_apply_wp_cli_require_injects_and_skips_missing_mock_file(): void {
		$run_dir = sys_get_temp_dir() . '/' . uniqid( 'wp-cli-require-test-', true );
		mkdir( $run_dir );
		$mock_file = $run_dir . '/mock-requests.php';
		file_put_contents( $mock_file, "<?php\n" );

		$context = new class() extends FeatureContext {
			public function __construct() {}
		};

		$context->variables['RUN_DIR'] = $run_dir;
		$mocks                         = [ 'https://example.com' => "HTTP/1.1 200 OK\n\nok" ];

		try {
			list( $cmd, $env ) = $this->apply_require(
				$context,
				'WP_CLI_REQUIRE=probe.php wp cli info',
				[ 'WP_CLI_REQUIRE' => '/cov.php' ],
				$mocks
			);

			$expected_env = '/cov.php,' . $mock_file;
			$this->assertSame( $expected_env, $env['WP_CLI_REQUIRE'] );
			$this->assertSame(
				$this->merge_inline( 'WP_CLI_REQUIRE=probe.php wp cli info', $expected_env, Utils\is_windows() ),
				$cmd
			);

			// Delete in a child process so PHP's stat cache is not cleared by unlink().
			$delete = Process::create(
				escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( 'unlink($argv[1]);' ) . ' ' . escapeshellarg( $mock_file ),
				null,
				null
			)->run();
			$this->assertSame( 0, $delete->return_code );

			list( , $env_without_mock ) = $this->apply_require(
				$context,
				'wp cli info',
				[ 'WP_CLI_REQUIRE' => '/cov.php' ],
				$mocks
			);

			$this->assertSame( '/cov.php', $env_without_mock['WP_CLI_REQUIRE'] );
		} finally {
			if ( is_file( $mock_file ) ) {
				unlink( $mock_file );
			}
			rmdir( $run_dir );
		}
	}
}
