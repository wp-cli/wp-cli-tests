<?php

namespace WP_CLI\Tests\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use WP_CLI\Tests\TestCase;

/**
 * AI coding agents get the compact, uncolored reports without having to be told.
 */
class TestAgentReportDefaults extends TestCase {

	private const SCRIPTS = [
		'run-behat-tests',
		'run-gherkin-lint-tests',
		'run-linter-tests',
		'run-php-unit-tests',
		'run-phpcs-tests',
		'run-phpstan-tests',
	];

	/**
	 * @var string
	 */
	private $temp_dir = '';

	protected function set_up(): void {
		parent::set_up();

		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'The runner scripts are POSIX shell scripts.' );
		}

		$this->temp_dir = sys_get_temp_dir() . '/wp-cli-agent-defaults-' . uniqid();
		mkdir( $this->temp_dir . '/vendor/bin', 0777, true );
		touch( $this->temp_dir . '/phpcs.xml.dist' );

		// Stands in for PHPCS and prints the arguments the runner passed to it.
		file_put_contents( $this->temp_dir . '/vendor/bin/phpcs', "#!/bin/sh\necho \"ARGS:\$*\"\n" );
		chmod( $this->temp_dir . '/vendor/bin/phpcs', 0755 );
	}

	protected function tear_down(): void {
		if ( '' !== $this->temp_dir ) {
			unlink( $this->temp_dir . '/vendor/bin/phpcs' );
			unlink( $this->temp_dir . '/phpcs.xml.dist' );
			rmdir( $this->temp_dir . '/vendor/bin' );
			rmdir( $this->temp_dir . '/vendor' );
			rmdir( $this->temp_dir );
		}

		parent::tear_down();
	}

	/**
	 * @param array<string, string> $env
	 */
	private function phpcs_args( array $env ): string {
		// The variables go through env(1), because proc_open() drops the ones
		// that are set to an empty string.
		// A string rather than an array, which proc_open() only takes as of PHP 7.4.
		$command = 'env';
		foreach ( $env as $name => $value ) {
			$command .= ' ' . escapeshellarg( "{$name}={$value}" );
		}
		$command .= ' ' . escapeshellarg( dirname( __DIR__, 2 ) . '/bin/run-phpcs-tests' );

		$process = proc_open(
			$command,
			[ 1 => [ 'pipe', 'w' ] ],
			$pipes,
			$this->temp_dir,
			[
				'PATH'                 => (string) getenv( 'PATH' ),
				// Disable the default PHPCS cache flag so this test only observes report flags.
				'WP_CLI_TEST_NO_CACHE' => '1',
			]
		);
		$this->assertIsResource( $process );

		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		proc_close( $process );

		$this->assertSame( 1, preg_match( '/^ARGS:(.*)$/m', $output, $matches ), $output );

		return trim( $matches[1] );
	}

	/**
	 * @return array<string, array{array<string, string>, string}>
	 */
	public static function data_environments(): array {
		return [
			'no agent'                  => [ [], '--no-cache' ],
			'Claude Code'               => [ [ 'CLAUDECODE' => '1' ], '-q --report=emacs --no-cache' ],
			'generic AI_AGENT marker'   => [ [ 'AI_AGENT' => 'some-agent' ], '-q --report=emacs --no-cache' ],
			'Antigravity'               => [ [ 'ANTIGRAVITY_AGENT' => '1' ], '-q --report=emacs --no-cache' ],
			'agent opted out'           => [
				[
					'CLAUDECODE'        => '1',
					'WP_CLI_TEST_QUIET' => '',
				],
				'--no-cache',
			],
			'quiet asked for by a user' => [ [ 'WP_CLI_TEST_QUIET' => '1' ], '-q --report=emacs --no-cache' ],
		];
	}

	/**
	 * @dataProvider data_environments
	 *
	 * @param array<string, string> $env
	 */
	#[DataProvider( 'data_environments' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_phpcs_report_follows_the_environment( array $env, string $expected ): void {
		$this->assertSame( $expected, $this->phpcs_args( $env ) );
	}

	/**
	 * Every runner has to detect agents the same way, or one of them drifts.
	 */
	public function test_all_runners_share_the_same_detection(): void {
		$blocks = [];
		foreach ( self::SCRIPTS as $script ) {
			$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/bin/' . $script );
			$this->assertSame( 1, preg_match( '/^# AI coding agents.*?^fi$/ms', $source, $matches ), "{$script} has no agent detection." );
			$blocks[ $script ] = $matches[0];
		}

		$this->assertCount( 1, array_unique( $blocks ), 'The agent detection differs between the runner scripts.' );
	}
}
