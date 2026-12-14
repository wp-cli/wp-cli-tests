<?php

namespace WP_CLI\Tests\Tests;

use Closure;
use WP_CLI\Tests\Context\FeatureContext;
use WP_CLI\Tests\TestCase;

class TestSqliteObjectCacheInstall extends TestCase {

	/**
	 * @var string
	 */
	private $temp_dir;

	/**
	 * @var string|null
	 */
	private $original_cache_dir;

	protected function set_up(): void {
		parent::set_up();

		$this->temp_dir = sys_get_temp_dir() . '/wp-cli-test-sqlite-object-cache-install-' . uniqid( '', true );

		// A stand-in for the plugin: the drop-in prints the salt it would use.
		$drop_in_dir = $this->temp_dir . '/plugin/sqlite-object-cache/assets/drop-in';
		mkdir( $drop_in_dir, 0777, true );
		file_put_contents(
			$drop_in_dir . '/object-cache.php',
			"<?php\n/**\n * Plugin Name: SQLite Object Cache (Drop-in)\n */\necho defined( 'WP_SQLITE_OBJECT_CACHE_SALT' ) ? WP_SQLITE_OBJECT_CACHE_SALT : 'undefined';\n"
		);
		file_put_contents( $this->temp_dir . '/plugin/sqlite-object-cache/sqlite-object-cache.php', "<?php\n" );

		mkdir( $this->temp_dir . '/wp-content/mu-plugins', 0777, true );

		$this->original_cache_dir = $this->access_cache_dir();
		$this->access_cache_dir( $this->temp_dir . '/plugin' );

		$this->install( $this->temp_dir . '/wp-content' );
	}

	protected function tear_down(): void {
		$this->access_cache_dir( $this->original_cache_dir );

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->temp_dir, \RecursiveDirectoryIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			/** @var \SplFileInfo $item */
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() );
			} else {
				unlink( $item->getPathname() );
			}
		}
		rmdir( $this->temp_dir );

		parent::tear_down();
	}

	/**
	 * Gets, and optionally sets, the private static plugin cache directory.
	 *
	 * @param string|null|false $value New value, or false to leave it unchanged.
	 * @return string|null Previous value.
	 */
	private function access_cache_dir( $value = false ) {
		$access = Closure::bind(
			static function ( $value ) {
				$previous = FeatureContext::$sqlite_object_cache_dir;
				if ( false !== $value ) {
					FeatureContext::$sqlite_object_cache_dir = $value;
				}
				return $previous;
			},
			null,
			FeatureContext::class
		);

		return $access( $value );
	}

	private function install( string $wp_content_dir ): void {
		$install = Closure::bind(
			static function ( $wp_content_dir ) {
				FeatureContext::install_sqlite_object_cache( $wp_content_dir );
			},
			null,
			FeatureContext::class
		);

		$install( $wp_content_dir );
	}

	/**
	 * Runs the installed drop-in in a separate PHP process after defining the given constants.
	 *
	 * @param array<string, string> $constants
	 */
	private function run_drop_in( array $constants ): string {
		$code = "<?php\n";
		foreach ( $constants as $name => $value ) {
			$code .= 'define( ' . var_export( $name, true ) . ', ' . var_export( $value, true ) . " );\n";
		}
		$code .= 'require ' . var_export( $this->temp_dir . '/wp-content/object-cache.php', true ) . ";\n";

		$runner = $this->temp_dir . '/runner.php';
		file_put_contents( $runner, $code );

		$output = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $runner ) . ' 2>&1' );

		return (string) $output;
	}

	public function test_installs_plugin_and_drop_in(): void {
		$this->assertFileExists( $this->temp_dir . '/wp-content/mu-plugins/sqlite-object-cache/sqlite-object-cache.php' );
		$this->assertFileExists( $this->temp_dir . '/wp-content/mu-plugins/sqlite-object-cache.php' );

		$drop_in = (string) file_get_contents( $this->temp_dir . '/wp-content/object-cache.php' );
		$this->assertStringContainsString( 'Plugin Name: SQLite Object Cache (Drop-in)', $drop_in );
	}

	public function test_defines_fallback_salt_without_auth_constants(): void {
		$this->assertSame( 'wp-cli-tests', $this->run_drop_in( [] ) );
	}

	public function test_defines_fallback_salt_with_only_one_auth_constant(): void {
		$this->assertSame( 'wp-cli-tests', $this->run_drop_in( [ 'AUTH_KEY' => 'key' ] ) );
	}

	public function test_keeps_default_with_auth_constants(): void {
		$this->assertSame(
			'undefined',
			$this->run_drop_in(
				[
					'AUTH_KEY'  => 'key',
					'AUTH_SALT' => 'salt',
				]
			)
		);
	}

	public function test_keeps_configured_sqlite_object_cache_salt(): void {
		$this->assertSame( 'custom', $this->run_drop_in( [ 'WP_SQLITE_OBJECT_CACHE_SALT' => 'custom' ] ) );
	}

	public function test_keeps_configured_cache_key_salt(): void {
		$this->assertSame( 'undefined', $this->run_drop_in( [ 'WP_CACHE_KEY_SALT' => 'custom' ] ) );
	}
}
