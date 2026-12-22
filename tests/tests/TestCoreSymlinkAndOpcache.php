<?php

namespace WP_CLI\Tests\Tests;

use Behat\Gherkin\Node\BackgroundNode;
use Behat\Gherkin\Node\FeatureNode;
use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\ScenarioInterface;
use Behat\Gherkin\Node\ScenarioNode;
use Behat\Gherkin\Node\StepNode;
use Behat\Gherkin\Node\TableNode;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use WP_CLI\Tests\Context\FeatureContext;
use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;

class TestCoreSymlinkAndOpcache extends TestCase {

	/**
	 * @var string
	 */
	private $temp_dir = '';

	protected function set_up(): void {
		parent::set_up();

		$this->temp_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-core-symlink-', true );
		mkdir( $this->temp_dir, 0777, true );
	}

	protected function tear_down(): void {
		if ( '' !== $this->temp_dir && file_exists( $this->temp_dir ) ) {
			FeatureContext::remove_dir( $this->temp_dir );
		}

		parent::tear_down();
	}

	private static function scenario_may_modify_wp_core( ?ScenarioInterface $scenario, ?FeatureNode $feature = null ): bool {
		$check = Closure::bind(
			static function ( ?ScenarioInterface $scenario, ?FeatureNode $feature ): bool {
				return FeatureContext::scenario_may_modify_wp_core( $scenario, $feature );
			},
			null,
			FeatureContext::class
		);

		return $check( $scenario, $feature );
	}

	/**
	 * @param string $temp_dir
	 * @return array<string>
	 */
	private static function get_opcache_blacklist_entries( string $temp_dir ): array {
		$get_entries = Closure::bind(
			static function ( string $dir ): array {
				return FeatureContext::get_opcache_blacklist_entries( $dir );
			},
			null,
			FeatureContext::class
		);

		return $get_entries( $temp_dir );
	}

	private static function copy_wp_core( string $src_dir, string $dest_dir, bool $symlink_core ): void {
		$copy = Closure::bind(
			static function ( string $src, string $dest, bool $symlink ): void {
				FeatureContext::copy_wp_core( $src, $dest, $symlink );
			},
			null,
			FeatureContext::class
		);

		$copy( $src_dir, $dest_dir, $symlink_core );
	}

	private static function dir_diff_copy( string $upd_dir, string $src_dir, string $cop_dir ): void {
		$diff_copy = Closure::bind(
			static function ( string $upd, string $src, string $cop ): void {
				FeatureContext::dir_diff_copy( $upd, $src, $cop );
			},
			null,
			FeatureContext::class
		);

		$diff_copy( $upd_dir, $src_dir, $cop_dir );
	}

	private static function write_file_atomically( string $path, string $content ): bool {
		$write = Closure::bind(
			static function ( string $file_path, string $file_content ): bool {
				return FeatureContext::write_file_atomically( $file_path, $file_content );
			},
			null,
			FeatureContext::class
		);

		return $write( $path, $content );
	}

	public function test_remove_dir_unlinks_directory_symlink_without_touching_target(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlink tests require elevated privileges on Windows.' );
		}

		$target_dir = $this->temp_dir . '/cache-target';
		mkdir( $target_dir . '/sub', 0777, true );
		file_put_contents( $target_dir . '/version.php', '<?php $wp_version = "6.8";' );
		file_put_contents( $target_dir . '/sub/file.php', '<?php // keep me' );

		$run_dir = $this->temp_dir . '/run';
		mkdir( $run_dir . '/wp-admin', 0777, true );
		file_put_contents( $run_dir . '/wp-load.php', '<?php // load' );
		symlink( $target_dir, $run_dir . '/wp-includes' );
		symlink( $target_dir . '/sub', $run_dir . '/wp-admin/includes' );

		FeatureContext::remove_dir( $run_dir );

		$this->assertDirectoryDoesNotExist( $run_dir );
		$this->assertDirectoryExists( $target_dir );
		$this->assertFileExists( $target_dir . '/version.php' );
		$this->assertFileExists( $target_dir . '/sub/file.php' );
	}

	public function test_remove_dir_on_direct_directory_symlink_preserves_target(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlink tests require elevated privileges on Windows.' );
		}

		$target_dir = $this->temp_dir . '/target';
		mkdir( $target_dir, 0777, true );
		file_put_contents( $target_dir . '/keep.txt', 'preserved' );

		$link_path = $this->temp_dir . '/link-to-target';
		symlink( $target_dir, $link_path );

		FeatureContext::remove_dir( $link_path );

		$this->assertFalse( is_link( $link_path ) );
		$this->assertDirectoryExists( $target_dir );
		$this->assertSame( 'preserved', file_get_contents( $target_dir . '/keep.txt' ) );
	}

	public function test_remove_dir_refuses_to_delete_through_symlinked_cache_ancestor(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlink tests require elevated privileges on Windows.' );
		}

		$cache_dir = $this->temp_dir . '/wp-cli-test-core-download-cache-6.8';
		mkdir( $cache_dir . '/wp-includes/blocks', 0777, true );
		file_put_contents( $cache_dir . '/wp-includes/blocks/file.txt', 'must-stay-intact' );

		$run_dir = $this->temp_dir . '/run';
		mkdir( $run_dir, 0777, true );
		symlink( $cache_dir . '/wp-includes', $run_dir . '/wp-includes' );

		try {
			FeatureContext::remove_dir( $run_dir . '/wp-includes/blocks' );
			$this->fail( 'Expected RuntimeException when deleting through a symlinked cache ancestor.' );
		} catch ( RuntimeException $exception ) {
			$this->assertStringContainsString( 'Refusing to remove directory', $exception->getMessage() );
		}

		$this->assertFileExists( $cache_dir . '/wp-includes/blocks/file.txt' );
		$this->assertSame( 'must-stay-intact', file_get_contents( $cache_dir . '/wp-includes/blocks/file.txt' ) );

		// Removing the cache directory directly (as extract_wp_zip() does) must still work.
		FeatureContext::remove_dir( $cache_dir );
		$this->assertDirectoryDoesNotExist( $cache_dir );
	}

	public function test_remove_dir_refuses_to_escape_active_run_dir_through_symlinked_ancestor(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlink tests require elevated privileges on Windows.' );
		}

		$outside_dir = $this->temp_dir . '/outside-target';
		mkdir( $outside_dir . '/blocks', 0777, true );
		file_put_contents( $outside_dir . '/blocks/file.txt', 'outside-intact' );

		$run_dir = $this->temp_dir . '/active-run';
		mkdir( $run_dir, 0777, true );
		symlink( $outside_dir, $run_dir . '/wp-includes' );

		$set_run_dir = Closure::bind(
			static function ( ?string $dir ): ?string {
				$previous                = FeatureContext::$run_dir;
				FeatureContext::$run_dir = $dir;
				return $previous;
			},
			null,
			FeatureContext::class
		);

		$previous_run_dir = $set_run_dir( $run_dir );

		try {
			FeatureContext::remove_dir( $run_dir . '/wp-includes/blocks' );
			$this->fail( 'Expected RuntimeException when deleting outside active run_dir via symlinked ancestor.' );
		} catch ( RuntimeException $exception ) {
			$this->assertStringContainsString( 'outside the run directory', $exception->getMessage() );
		} finally {
			$set_run_dir( $previous_run_dir );
		}

		$this->assertFileExists( $outside_dir . '/blocks/file.txt' );
		$this->assertSame( 'outside-intact', file_get_contents( $outside_dir . '/blocks/file.txt' ) );
	}

	public function test_full_copy_fallback_detaches_existing_symlinks_without_mutating_earlier_cache(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlink tests require elevated privileges on Windows.' );
		}

		$cache_v1 = $this->temp_dir . '/cache-v1';
		mkdir( $cache_v1 . '/wp-includes', 0777, true );
		mkdir( $cache_v1 . '/wp-admin/includes', 0777, true );
		file_put_contents( $cache_v1 . '/wp-includes/version.php', '<?php $wp_version = "6.7";' );
		file_put_contents( $cache_v1 . '/wp-admin/includes/file.php', '<?php // v1 admin' );

		$cache_v2 = $this->temp_dir . '/cache-v2';
		mkdir( $cache_v2 . '/wp-includes', 0777, true );
		mkdir( $cache_v2 . '/wp-admin/includes', 0777, true );
		file_put_contents( $cache_v2 . '/wp-includes/version.php', '<?php $wp_version = "6.8";' );
		file_put_contents( $cache_v2 . '/wp-admin/includes/file.php', '<?php // v2 admin' );

		$dest = $this->temp_dir . '/run-overwrite';
		mkdir( $dest, 0777, true );

		// Step 1: symlinked install pointing at v1.
		self::copy_wp_core( $cache_v1, $dest, true );
		$this->assertTrue( is_link( $dest . '/wp-includes' ) );
		$this->assertTrue( is_link( $dest . '/wp-admin/includes' ) );

		// Step 2: full-copy fallback of v2 into the same destination.
		self::copy_wp_core( $cache_v2, $dest, false );

		$this->assertFalse( is_link( $dest . '/wp-includes' ) );
		$this->assertFalse( is_link( $dest . '/wp-admin/includes' ) );
		$this->assertSame( '<?php $wp_version = "6.8";', file_get_contents( $dest . '/wp-includes/version.php' ) );
		$this->assertSame( '<?php // v2 admin', file_get_contents( $dest . '/wp-admin/includes/file.php' ) );

		// Earlier v1 cache must remain completely untouched.
		$this->assertSame( '<?php $wp_version = "6.7";', file_get_contents( $cache_v1 . '/wp-includes/version.php' ) );
		$this->assertSame( '<?php // v1 admin', file_get_contents( $cache_v1 . '/wp-admin/includes/file.php' ) );
	}

	public function test_write_file_atomically_returns_false_when_target_is_not_writable(): void {
		$missing_parent = $this->temp_dir . '/does-not-exist/opcache-blacklist.txt';
		$this->assertFalse( self::write_file_atomically( $missing_parent, "/tmp/wp-cli-test-run-\n" ) );
		$this->assertFileDoesNotExist( $missing_parent );

		if ( ! Utils\is_windows() && ( ! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() ) ) {
			$readonly_dir = $this->temp_dir . '/readonly';
			mkdir( $readonly_dir, 0555, true );

			try {
				$target = $readonly_dir . '/opcache-blacklist.txt';
				$this->assertFalse( self::write_file_atomically( $target, "/tmp/wp-cli-test-run-\n" ) );
				$this->assertFileDoesNotExist( $target );
			} finally {
				chmod( $readonly_dir, 0755 );
			}
		}
	}

	public function test_copy_wp_core_symlinks_read_only_dirs_and_diff_copy_skips_them(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Symlink tests require elevated privileges on Windows.' );
		}

		$src = $this->temp_dir . '/core-cache';
		mkdir( $src . '/wp-includes/blocks', 0777, true );
		mkdir( $src . '/wp-admin/includes', 0777, true );
		mkdir( $src . '/wp-admin/css', 0777, true );
		mkdir( $src . '/wp-content/plugins', 0777, true );
		file_put_contents( $src . '/wp-load.php', '<?php // load' );
		file_put_contents( $src . '/wp-includes/version.php', '<?php $wp_version = "6.8";' );
		file_put_contents( $src . '/wp-includes/blocks/index.php', '<?php // blocks' );
		file_put_contents( $src . '/wp-admin/index.php', '<?php // admin' );
		file_put_contents( $src . '/wp-admin/includes/file.php', '<?php // admin includes' );
		file_put_contents( $src . '/wp-admin/css/common.css', 'body{}' );
		file_put_contents( $src . '/wp-content/index.php', '<?php // content' );

		$dest = $this->temp_dir . '/run-symlink';
		mkdir( $dest, 0777, true );

		self::copy_wp_core( $src, $dest, true );

		$this->assertTrue( is_link( $dest . '/wp-includes' ) );
		$this->assertTrue( is_link( $dest . '/wp-admin/includes' ) );
		$this->assertFalse( is_link( $dest . '/wp-admin' ) );
		$this->assertFalse( is_link( $dest . '/wp-content' ) );
		$this->assertFileExists( $dest . '/wp-load.php' );
		$this->assertFileExists( $dest . '/wp-includes/version.php' );
		$this->assertFileExists( $dest . '/wp-admin/includes/file.php' );
		$this->assertFileExists( $dest . '/wp-admin/css/common.css' );
		$this->assertFileExists( $dest . '/wp-content/index.php' );

		// Simulate files added during `wp core install`.
		file_put_contents( $dest . '/wp-config.php', '<?php // config' );
		file_put_contents( $dest . '/wp-content/db.php', '<?php // sqlite' );

		$diff_dest = $this->temp_dir . '/install-cache';
		mkdir( $diff_dest, 0777, true );

		self::dir_diff_copy( $dest, $src, $diff_dest );

		$this->assertFileExists( $diff_dest . '/wp-config.php' );
		$this->assertFileExists( $diff_dest . '/wp-content/db.php' );
		$this->assertFileDoesNotExist( $diff_dest . '/wp-includes' );
		$this->assertFileDoesNotExist( $diff_dest . '/wp-admin/includes' );

		// Full copy mode must not create symlinks.
		$full_dest = $this->temp_dir . '/run-full';
		mkdir( $full_dest, 0777, true );

		self::copy_wp_core( $src, $full_dest, false );

		$this->assertFalse( is_link( $full_dest . '/wp-includes' ) );
		$this->assertFalse( is_link( $full_dest . '/wp-admin/includes' ) );
		$this->assertFileExists( $full_dest . '/wp-includes/version.php' );
		$this->assertFileExists( $full_dest . '/wp-admin/includes/file.php' );
	}

	public function test_scenario_may_modify_wp_core_returns_true_without_scenario(): void {
		$this->assertTrue( self::scenario_may_modify_wp_core( null ) );
	}

	/**
	 * @dataProvider data_safe_scenarios
	 *
	 * @param array<StepNode> $steps
	 */
	#[DataProvider( 'data_safe_scenarios' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_scenario_may_modify_wp_core_allows_safe_scenarios( array $steps ): void {
		$scenario = new ScenarioNode( 'Safe scenario', [], $steps, 'Scenario', 1 );

		$this->assertFalse( self::scenario_may_modify_wp_core( $scenario ) );
	}

	/**
	 * @return array<string, array{0: array<StepNode>}>
	 */
	public static function data_safe_scenarios(): array {
		return [
			'post commands'   => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp post create --post_title="Hello" --porcelain`', [], 3, 'When' ),
					new StepNode( 'When', 'I run `wp post list --format=csv`', [], 4, 'When' ),
				],
			],
			'core version'    => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp core version`', [], 3, 'When' ),
				],
			],
			'wp-content edit' => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'And', 'a wp-content/mu-plugins/test.php file:', [ new PyStringNode( [ '<?php echo 1;' ], 3 ) ], 3, 'And' ),
				],
			],
		];
	}

	/**
	 * @dataProvider data_modifying_scenarios
	 *
	 * @param array<StepNode> $steps
	 */
	#[DataProvider( 'data_modifying_scenarios' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_scenario_may_modify_wp_core_detects_unsafe_scenarios( array $steps ): void {
		$scenario = new ScenarioNode( 'Modifying scenario', [], $steps, 'Scenario', 1 );

		$this->assertTrue( self::scenario_may_modify_wp_core( $scenario ) );
	}

	/**
	 * @return array<string, array{0: array<StepNode>}>
	 */
	public static function data_modifying_scenarios(): array {
		return [
			'wp-includes path in step'              => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'And', 'a wp-includes/custom.php file:', [ new PyStringNode( [ '<?php // custom' ], 3 ) ], 3, 'And' ),
				],
			],
			'wp-admin path in step'                 => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `rm wp-admin/install.php`', [], 3, 'When' ),
				],
			],
			'wp-includes in PyString'               => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'And', 'a script.php file:', [ new PyStringNode( [ '<?php unlink( "wp-includes/version.php" );' ], 3 ) ], 3, 'And' ),
				],
			],
			'WPINC in PyString'                     => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'And', 'a script.php file:', [ new PyStringNode( [ '<?php unlink( ABSPATH . WPINC . "/version.php" );' ], 3 ) ], 3, 'And' ),
				],
			],
			'BLOCKS_PATH in PyString'               => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'And', 'a script.php file:', [ new PyStringNode( [ '<?php echo BLOCKS_PATH;' ], 3 ) ], 3, 'And' ),
				],
			],
			'core update in TableNode'              => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'And', 'these setup commands:', [ new TableNode( [ [ 'command', 'save' ], [ 'wp core update', '' ] ] ) ], 3, 'And' ),
				],
			],
			'wp core upgrade alias'                 => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp core upgrade`', [], 3, 'When' ),
				],
			],
			'wp core update with intervening flags' => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp --allow-root core --path=foo update`', [], 3, 'When' ),
				],
			],
			'wp core download'                      => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp core download --force`', [], 3, 'When' ),
				],
			],
			'wp core verify-checksums'              => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp core verify-checksums`', [], 3, 'When' ),
				],
			],
			'wp core is-installed'                  => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp core is-installed`', [], 3, 'When' ),
				],
			],
			'wp checksum core'                      => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp checksum core`', [], 3, 'When' ),
				],
			],
			'wp language core'                      => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp language core install de_DE`', [], 3, 'When' ),
				],
			],
			'wp i18n make-pot'                      => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp i18n make-pot . out.pot`', [], 3, 'When' ),
				],
			],
			'wp dist-archive'                       => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp dist-archive .`', [], 3, 'When' ),
				],
			],
			'wp cron event run wp_version_check'    => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp cron event run wp_version_check`', [], 3, 'When' ),
				],
			],
			'wp cron event run --all'               => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp cron event run --all`', [], 3, 'When' ),
				],
			],
			'wp cron test'                          => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp cron test`', [], 3, 'When' ),
				],
			],
			'wp find default'                       => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp find . --format=count`', [], 3, 'When' ),
				],
			],
			'wp find with global flags'             => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp --skip-plugins --path=subdir find .`', [], 3, 'When' ),
				],
			],
			'wp find with quoted global flag'       => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `wp "--path={RUN_DIR}" find . --format=count`', [], 3, 'When' ),
				],
			],
			'INVOKE_WP_CLI find'                    => [
				[
					new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
					new StepNode( 'When', 'I run `{INVOKE_WP_CLI_WITH_PHP_ARGS-} find . --format=count`', [], 3, 'When' ),
				],
			],
		];
	}

	public function test_copy_wp_core_aborts_when_symlink_detachment_fails(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'POSIX directory permissions are required to simulate failed unlink.' );
		}
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Cannot simulate unlink permission failure as root.' );
		}

		$cache_v1 = $this->temp_dir . '/cache-v1';
		$cache_v2 = $this->temp_dir . '/cache-v2';
		foreach ( [ [ $cache_v1, 'v1' ], [ $cache_v2, 'v2' ] ] as $spec ) {
			list( $dir, $ver ) = $spec;
			mkdir( "{$dir}/wp-includes", 0777, true );
			mkdir( "{$dir}/wp-admin/includes", 0777, true );
			file_put_contents( "{$dir}/wp-includes/version.php", "<?php \$wp_version = '{$ver}';" );
			file_put_contents( "{$dir}/wp-admin/includes/admin.php", "<?php // {$ver}" );
		}
		$dest = $this->temp_dir . '/locked-site';
		mkdir( $dest, 0777, true );

		self::copy_wp_core( $cache_v1, $dest, true );
		$this->assertTrue( is_link( "{$dest}/wp-includes" ) );

		// Make $dest read-only so detaching the existing wp-includes symlink fails.
		chmod( $dest, 0555 );

		try {
			$threw = false;
			try {
				self::copy_wp_core( $cache_v2, $dest, false );
			} catch ( RuntimeException $e ) {
				$threw = true;
				$this->assertStringContainsString( 'Could not detach existing symlink', $e->getMessage() );
			}

			$this->assertTrue( $threw, 'Expected RuntimeException when detaching wp-includes symlink fails.' );
			// The v1 cache must remain completely untouched.
			$this->assertStringContainsString( 'v1', (string) file_get_contents( "{$cache_v1}/wp-includes/version.php" ) );
		} finally {
			chmod( $dest, 0755 );
		}
	}

	public function test_scenario_may_modify_wp_core_checks_feature_background(): void {
		$background = new BackgroundNode(
			'Setup',
			[
				new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
				new StepNode( 'And', 'a wp-includes/extra.php file:', [ new PyStringNode( [ '<?php // extra' ], 3 ) ], 3, 'And' ),
			],
			'Background',
			1
		);
		$scenario   = new ScenarioNode(
			'Simple scenario',
			[],
			[ new StepNode( 'When', 'I run `wp post list`', [], 6, 'When' ) ],
			'Scenario',
			5
		);
		$feature    = new FeatureNode( 'Test feature', null, [], $background, [ $scenario ], 'Feature', 'en', null, 1 );

		$this->assertTrue( self::scenario_may_modify_wp_core( $scenario, $feature ) );
	}

	public function test_should_symlink_wp_core_respects_env_override_and_subdir(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'Core symlinking is disabled on Windows.' );
		}

		$original = getenv( 'WP_CLI_TEST_COPY_CORE' );
		putenv( 'WP_CLI_TEST_COPY_CORE' );

		$context  = ( new ReflectionClass( FeatureContext::class ) )->newInstanceWithoutConstructor();
		$scenario = new ScenarioNode(
			'Safe scenario',
			[],
			[
				new StepNode( 'Given', 'a WP installation', [], 2, 'Given' ),
				new StepNode( 'When', 'I run `wp post list`', [], 3, 'When' ),
			],
			'Scenario',
			1
		);

		$set_scenario = Closure::bind(
			static function ( FeatureContext $ctx, ?ScenarioInterface $scen ): void {
				$ctx->scenario = $scen;
			},
			null,
			FeatureContext::class
		);
		$should_link  = Closure::bind(
			static function ( FeatureContext $ctx, string $subdir ): bool {
				return $ctx->should_symlink_wp_core( $subdir );
			},
			null,
			FeatureContext::class
		);

		$set_scenario( $context, $scenario );

		try {
			$this->assertTrue( $should_link( $context, '' ) );
			$this->assertFalse( $should_link( $context, 'subdir' ) );

			putenv( 'WP_CLI_TEST_COPY_CORE=1' );
			$this->assertFalse( $should_link( $context, '' ) );

			putenv( 'WP_CLI_TEST_COPY_CORE=true' );
			$this->assertFalse( $should_link( $context, '' ) );

			putenv( 'WP_CLI_TEST_COPY_CORE=0' );
			$this->assertTrue( $should_link( $context, '' ) );

			putenv( 'WP_CLI_TEST_COPY_CORE=false' );
			$this->assertTrue( $should_link( $context, '' ) );
		} finally {
			putenv( false === $original ? 'WP_CLI_TEST_COPY_CORE' : "WP_CLI_TEST_COPY_CORE={$original}" );
		}
	}

	public function test_opcache_blacklist_excludes_mutable_dirs_but_allows_core_cache(): void {
		$entries = self::get_opcache_blacklist_entries( $this->temp_dir );

		$this->assertContains( "{$this->temp_dir}/wp-cli-test-run-", $entries );
		$this->assertContains( "{$this->temp_dir}/wp-cli-test-suite-", $entries );
		$this->assertContains( "{$this->temp_dir}/wp-cli-home/", $entries );
		$this->assertContains( "{$this->temp_dir}/wp-cli-composer-home/", $entries );
		$this->assertContains( "{$this->temp_dir}/wp-cli-package-test/", $entries );
		$this->assertContains( "{$this->temp_dir}/wp-cli-test-core-install-cache", $entries );
		$this->assertContains( "{$this->temp_dir}/wp-cli-test-extension-cache/", $entries );

		// Must not blanket-blacklist the entire temp directory or the shared core download cache.
		$this->assertNotContains( "{$this->temp_dir}/", $entries );
		foreach ( $entries as $entry ) {
			$this->assertNotSame( '', $entry );
			$this->assertStringStartsNotWith(
				$entry,
				"{$this->temp_dir}/wp-cli-test-core-download-cache-6.8/wp-includes/functions.php"
			);
			$this->assertStringStartsNotWith(
				$entry,
				"{$this->temp_dir}/wp-cli-test-phar/wp-cli.phar"
			);
		}
	}
}
