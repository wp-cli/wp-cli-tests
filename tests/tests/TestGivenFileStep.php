<?php

namespace WP_CLI\Tests\Tests;

use Behat\Gherkin\Node\PyStringNode;
use ReflectionClass;
use RuntimeException;
use WP_CLI\Tests\Context\FeatureContext;
use WP_CLI\Tests\TestCase;

class TestGivenFileStep extends TestCase {

	/**
	 * @var string
	 */
	private $dir;

	protected function set_up(): void {
		parent::set_up();

		$this->dir = sys_get_temp_dir() . '/' . uniqid( 'wp-cli-test-given-file-', true );
		mkdir( $this->dir . '/run', 0777, true );
		mkdir( $this->dir . '/plugins', 0777, true );
	}

	protected function tear_down(): void {
		foreach ( [ 'run/fixture.txt', 'plugins/readme.txt', 'escaped.txt' ] as $file ) {
			if ( file_exists( "{$this->dir}/{$file}" ) ) {
				unlink( "{$this->dir}/{$file}" );
			}
		}
		foreach ( [ 'run', 'plugins', '' ] as $dir ) {
			if ( is_dir( "{$this->dir}/{$dir}" ) ) {
				rmdir( "{$this->dir}/{$dir}" );
			}
		}

		parent::tear_down();
	}

	private function get_context(): FeatureContext {
		$context            = ( new ReflectionClass( FeatureContext::class ) )->newInstanceWithoutConstructor();
		$context->variables = [
			'RUN_DIR'    => $this->dir . '/run',
			'PLUGIN_DIR' => $this->dir . '/plugins',
		];

		return $context;
	}

	public function test_relative_path_is_written_below_the_run_directory(): void {
		$this->get_context()->given_a_specific_file( 'fixture.txt', 'file', new PyStringNode( [ 'hello' ], 1 ) );

		$this->assertSame( "hello\n", file_get_contents( $this->dir . '/run/fixture.txt' ) );
	}

	public function test_absolute_path_is_written_as_is(): void {
		$this->get_context()->given_a_specific_file( '{PLUGIN_DIR}/readme.txt', 'file', new PyStringNode( [ 'hello' ], 1 ) );

		$this->assertSame( "hello\n", file_get_contents( $this->dir . '/plugins/readme.txt' ) );
	}

	public function test_undefined_variable_in_the_path_is_rejected(): void {
		$context = $this->get_context();

		try {
			// Without the check, the path would turn into the absolute path of escaped.txt.
			$context->given_a_specific_file( '{MISSING}' . $this->dir . '/escaped.txt', 'file', new PyStringNode( [ 'hello' ], 1 ) );
			$this->fail( 'An undefined variable in the path should be rejected.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'The {MISSING} variable in the file path is not defined.', $exception->getMessage() );
		}

		$this->assertFileDoesNotExist( $this->dir . '/escaped.txt' );
	}
}
