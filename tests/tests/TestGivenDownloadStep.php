<?php

namespace WP_CLI\Tests\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use WP_CLI\Tests\Context\FeatureContext;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

class TestGivenDownloadStep extends TestCase {

	/**
	 * @var string
	 */
	private $dir;

	/**
	 * @var resource|null
	 */
	private $server;

	/**
	 * @var string
	 */
	private $url;

	protected function set_up(): void {
		parent::set_up();

		$this->dir = sys_get_temp_dir() . '/' . uniqid( 'wp-cli-test-given-download-', true );
		mkdir( $this->dir );

		// Responds with the status codes passed in the path, one per request. The last one is repeated.
		file_put_contents(
			$this->dir . '/router.php',
			<<<'PHP'
<?php
$codes = explode( ',', trim( $_SERVER['REQUEST_URI'], '/' ) );
$count = (int) @file_get_contents( __DIR__ . '/requests' );
file_put_contents( __DIR__ . '/requests', $count + 1 );
$code = (int) $codes[ min( $count, count( $codes ) - 1 ) ];
http_response_code( $code );
echo "Response {$code}";
PHP
		);

		$socket = stream_socket_server( 'tcp://127.0.0.1:0' );
		$this->assertNotFalse( $socket );
		$address = (string) stream_socket_get_name( $socket, false );
		fclose( $socket );

		// 'exec' makes proc_terminate() stop the server itself instead of the shell around it.
		$command  = Utils\is_windows() ? '' : 'exec ';
		$command .= Utils\esc_cmd( '%s -S %s %s', PHP_BINARY, $address, $this->dir . '/router.php' );

		$log          = [ 'file', $this->dir . '/server.log', 'a' ];
		$descriptors  = [
			1 => $log,
			2 => $log,
		];
		$pipes        = [];
		$server       = proc_open( $command, $descriptors, $pipes );
		$this->server = is_resource( $server ) ? $server : null;
		$this->url    = "http://{$address}";

		for ( $i = 0; $i < 100; $i++ ) {
			$connection = @fsockopen( "tcp://{$address}" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $connection ) {
				fclose( $connection );
				return;
			}
			usleep( 50000 );
		}

		$this->fail( 'The test server did not start.' );
	}

	protected function tear_down(): void {
		if ( null !== $this->server ) {
			proc_terminate( $this->server );
			proc_close( $this->server );
		}

		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			unlink( (string) $file );
		}
		rmdir( $this->dir );

		parent::tear_down();
	}

	private function download( string $codes ): void {
		$url  = "{$this->url}/{$codes}";
		$path = $this->dir . '/file.txt';

		// The method is private, so call it from within the scope of the class.
		$download = Closure::bind(
			static function () use ( $url, $path ): void {
				FeatureContext::download_file( $url, $path, 0 );
			},
			null,
			FeatureContext::class
		);
		$download();
	}

	public function test_temporary_errors_are_retried(): void {
		$this->download( '503,429,200' );

		$this->assertSame( 'Response 200', file_get_contents( $this->dir . '/file.txt' ) );
		$this->assertSame( '3', file_get_contents( $this->dir . '/requests' ) );
	}

	/**
	 * @dataProvider data_failures
	 */
	#[DataProvider( 'data_failures' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_failed_download_does_not_leave_a_file_behind( string $code, string $expected_requests ): void {
		try {
			$this->download( $code );
			$this->fail( 'Expected an exception.' );
		} catch ( RuntimeException $exception ) {
			$this->assertStringContainsString( "(HTTP code {$code})", $exception->getMessage() );
		}

		$this->assertSame( [], glob( $this->dir . '/file.txt*' ) );
		$this->assertSame( $expected_requests, file_get_contents( $this->dir . '/requests' ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function data_failures(): array {
		return [
			'temporary error gives up after five attempts' => [ '503', '5' ],
			'permanent error is not retried'               => [ '404', '1' ],
		];
	}
}
