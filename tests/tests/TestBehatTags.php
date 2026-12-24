<?php

namespace WP_CLI\Tests\Tests;

use WP_CLI\Tests\TestCase;
use WP_CLI\Utils;
use PHPUnit\Framework\Attributes\DataProvider;

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed
class TestBehatTags extends TestCase {

	/**
	 * @var string
	 */
	public $temp_dir;

	protected function set_up(): void {
		parent::set_up();

		$this->temp_dir = Utils\get_temp_dir() . uniqid( 'wp-cli-test-behat-tags-', true );
		mkdir( $this->temp_dir );
		mkdir( $this->temp_dir . DIRECTORY_SEPARATOR . 'features' );
	}

	protected function tear_down(): void {
		if ( $this->temp_dir && file_exists( $this->temp_dir ) ) {
			$this->remove_dir( $this->temp_dir );
		}

		parent::tear_down();
	}

	/**
	 * Recursively removes a directory and its contents.
	 *
	 * @param string $dir The directory to remove.
	 */
	private function remove_dir( $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $iterator as $file ) {
			/** @var \SplFileInfo $file */
			if ( $file->isDir() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}

		rmdir( $dir );
	}

	/**
	 * Runs the behat-tags.php script in a cross-platform way.
	 *
	 * @param string $env Environment variable string to set (e.g., 'WP_VERSION=4.5').
	 * @return string|false The output of the script.
	 */
	private function run_behat_tags_script( $env = '' ) {
		$behat_tags = dirname( dirname( __DIR__ ) ) . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'behat-tags.php';

		// Use the `-n` flag to disable loading of `php.ini` and ensure a clean environment.
		$php_run = escapeshellarg( PHP_BINARY ) . ' -n ' . escapeshellarg( $behat_tags );

		$features_dir = $this->temp_dir . DIRECTORY_SEPARATOR . 'features';

		if ( Utils\is_windows() ) {
			// `set` is internal to `cmd.exe`. Do not escape the values, as `set` doesn't understand quotes from escapeshellarg.
			// Note: `set "VAR=VALUE"` is more robust than `set VAR=VALUE`.
			$command = 'set "BEHAT_FEATURES_FOLDER=' . $features_dir . '" && ';
			if ( ! empty( $env ) ) {
				$command .= 'set "' . $env . '" && ';
			}
		} else {
			// On Unix-like systems, this sets the variable for the duration of the command.
			$command = 'BEHAT_FEATURES_FOLDER=' . escapeshellarg( $features_dir );
			if ( ! empty( $env ) ) {
				$command .= ' ' . $env;
			}
			$command .= ' ';
		}

		$command = 'cd ' . escapeshellarg( $this->temp_dir ) . ' && ' . $command . $php_run . ' 2>' . ( Utils\is_windows() ? 'NUL' : '/dev/null' );
		$output  = exec( $command );

		return $output;
	}
	/**
	 * @dataProvider data_behat_tags_wp_version_github_token
	 *
	 * @param string $env
	 * @param string $expected
	 */
	#[DataProvider( 'data_behat_tags_wp_version_github_token' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_behat_tags_wp_version_github_token( $env, $expected ): void {
		$env_wp_version   = getenv( 'WP_VERSION' );
		$env_github_token = getenv( 'GITHUB_TOKEN' );
		$db_type          = getenv( 'WP_CLI_TEST_DBTYPE' );

		putenv( 'WP_VERSION' );
		putenv( 'GITHUB_TOKEN' );

		$contents = '@require-wp-4.6 @require-wp-4.8 @require-wp-4.9 @less-than-wp-4.6 @less-than-wp-4.8 @less-than-wp-4.9';
		file_put_contents( $this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'wp_version.feature', $contents );

		$output = $this->run_behat_tags_script( $env );

		$expected .= '&&~@broken';
		if ( 'sqlite' !== getenv( 'WP_CLI_TEST_OBJECT_CACHE' ) ) {
			$expected .= '&&~@require-object-cache';
		} else {
			$expected .= '&&~@skip-object-cache';
		}
		if ( in_array( $env, array( 'WP_VERSION=trunk', 'WP_VERSION=nightly' ), true ) ) {
			$expected .= '&&~@broken-trunk';
		}

		switch ( $db_type ) {
			case 'mariadb':
				$expected .= '&&~@require-mysql';
				$expected .= '&&~@require-sqlite';
				$expected .= '&&~@skip-mariadb';
				break;
			case 'sqlite':
				$expected .= '&&~@require-mariadb';
				$expected .= '&&~@require-mysql';
				$expected .= '&&~@require-mysql-or-mariadb';
				$expected .= '&&~@skip-sqlite';
				break;
			case 'mysql':
			default:
				$expected .= '&&~@require-mariadb';
				$expected .= '&&~@require-sqlite';
				$expected .= '&&~@skip-mysql';
				break;
		}

		$this->assertSame( '--tags=' . $expected, $output );

		putenv( false === $env_wp_version ? 'WP_VERSION' : "WP_VERSION=$env_wp_version" );
		putenv( false === $env_github_token ? 'GITHUB_TOKEN' : "GITHUB_TOKEN=$env_github_token" );
	}

	/**
	 * @return array<array{string, string}>
	 */
	public static function data_behat_tags_wp_version_github_token(): array {
		return array(
			array( 'WP_VERSION=4.5', '~@require-wp-4.6&&~@require-wp-4.8&&~@require-wp-4.9&&~@github-api' ),
			array( 'WP_VERSION=4.6', '~@require-wp-4.8&&~@require-wp-4.9&&~@less-than-wp-4.6&&~@github-api' ),
			array( 'WP_VERSION=4.7', '~@require-wp-4.8&&~@require-wp-4.9&&~@less-than-wp-4.6&&~@github-api' ),
			array( 'WP_VERSION=4.8', '~@require-wp-4.9&&~@less-than-wp-4.6&&~@less-than-wp-4.8&&~@github-api' ),
			array( 'WP_VERSION=4.9', '~@less-than-wp-4.6&&~@less-than-wp-4.8&&~@less-than-wp-4.9&&~@github-api' ),
			array( 'WP_VERSION=5.0', '~@less-than-wp-4.6&&~@less-than-wp-4.8&&~@less-than-wp-4.9&&~@github-api' ),
			array( 'WP_VERSION=latest', '~@less-than-wp-4.6&&~@less-than-wp-4.8&&~@less-than-wp-4.9&&~@github-api' ),
			array( 'WP_VERSION=trunk', '~@less-than-wp-4.6&&~@less-than-wp-4.8&&~@less-than-wp-4.9&&~@github-api' ),
			array( 'WP_VERSION=nightly', '~@less-than-wp-4.6&&~@less-than-wp-4.8&&~@less-than-wp-4.9&&~@github-api' ),
			array( '', '~@less-than-wp-4.6&&~@less-than-wp-4.8&&~@less-than-wp-4.9&&~@github-api' ),
			array( 'GITHUB_TOKEN=blah', '~@less-than-wp-4.6&&~@less-than-wp-4.8&&~@less-than-wp-4.9' ),
		);
	}

	public function test_behat_tags_php_version(): void {
		$env_github_token = getenv( 'GITHUB_TOKEN' );

		putenv( 'GITHUB_TOKEN' );

		$php_version = substr( PHP_VERSION, 0, 3 );

		if ( '7.2' === $php_version ) {
			$contents = '@require-php-7.1 @require-php-7.2 @require-php-7.3 @less-than-php-7.1 @less-than-php-7.2 @less-than-php-7.3';
			$expected = '~@require-php-7.3&&~@less-than-php-7.1&&~@less-than-php-7.2';
		} elseif ( '7.3' === $php_version ) {
			$contents = '@require-php-7.2 @require-php-7.3 @require-php-7.4 @less-than-php-7.2 @less-than-php-7.3 @less-than-php-7.4';
			$expected = '~@require-php-7.4&&~@less-than-php-7.2&&~@less-than-php-7.3';
		} elseif ( '7.4' === $php_version ) {
			$contents = '@require-php-7.3 @require-php-7.4 @require-php-8.0 @less-than-php-7.3 @less-than-php-7.4 @less-than-php-8.0';
			$expected = '~@require-php-8.0&&~@less-than-php-7.3&&~@less-than-php-7.4';
		} elseif ( '8.0' === $php_version ) {
			$contents = '@require-php-7.4 @require-php-8.0 @require-php-8.1 @less-than-php-7.4 @less-than-php-8.0 @less-than-php-8.1';
			$expected = '~@require-php-8.1&&~@less-than-php-7.4&&~@less-than-php-8.0';
		} elseif ( '8.1' === $php_version ) {
			$contents = '@require-php-8.0 @require-php-8.1 @require-php-8.2 @less-than-php-8.0 @less-than-php-8.1 @less-than-php-8.2';
			$expected = '~@require-php-8.2&&~@less-than-php-8.0&&~@less-than-php-8.1';
		} elseif ( '8.2' === $php_version ) {
			$contents = '@require-php-8.0 @require-php-8.1 @require-php-8.2 @require-php-8.3 @less-than-php-8.0 @less-than-php-8.1 @less-than-php-8.2 @less-than-php-8.3 @less-than-php-8.4';
			$expected = '~@require-php-8.3&&~@less-than-php-8.0&&~@less-than-php-8.1&&~@less-than-php-8.2';
		} elseif ( '8.3' === $php_version ) {
			$contents = '@require-php-8.1 @require-php-8.2 @require-php-8.3 @require-php-8.4 @less-than-php-8.0 @less-than-php-8.1 @less-than-php-8.2 @less-than-php-8.3 @less-than-php-8.4';
			$expected = '~@require-php-8.4&&~@less-than-php-8.0&&~@less-than-php-8.1&&~@less-than-php-8.2&&~@less-than-php-8.3';
		} elseif ( '8.4' === $php_version ) {
			$contents = '@require-php-8.2 @require-php-8.3 @require-php-8.4 @require-php-8.5 @less-than-php-8.0 @less-than-php-8.1 @less-than-php-8.2 @less-than-php-8.3 @less-than-php-8.4 @less-than-php-8.5';
			$expected = '~@require-php-8.5&&~@less-than-php-8.0&&~@less-than-php-8.1&&~@less-than-php-8.2&&~@less-than-php-8.3&&~@less-than-php-8.4';
		} else {
			$this->markTestSkipped( "No test for PHP_VERSION $php_version." );
		}

		$expected .= '&&~@github-api&&~@broken';
		if ( 'sqlite' !== getenv( 'WP_CLI_TEST_OBJECT_CACHE' ) ) {
			$expected .= '&&~@require-object-cache';
		} else {
			$expected .= '&&~@skip-object-cache';
		}

		$db_type = getenv( 'WP_CLI_TEST_DBTYPE' );
		switch ( $db_type ) {
			case 'mariadb':
				$expected .= '&&~@require-mysql';
				$expected .= '&&~@require-sqlite';
				$expected .= '&&~@skip-mariadb';
				break;
			case 'sqlite':
				$expected .= '&&~@require-mariadb';
				$expected .= '&&~@require-mysql';
				$expected .= '&&~@require-mysql-or-mariadb';
				$expected .= '&&~@skip-sqlite';
				break;
			case 'mysql':
			default:
				$expected .= '&&~@require-mariadb';
				$expected .= '&&~@require-sqlite';
				$expected .= '&&~@skip-mysql';
				break;
		}

		file_put_contents( $this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'php_version.feature', $contents );

		$output = $this->run_behat_tags_script();
		$this->assertSame( '--tags=' . $expected, $output );

		putenv( false === $env_github_token ? 'GITHUB_TOKEN' : "GITHUB_TOKEN=$env_github_token" );
	}

	public function test_behat_tags_extension(): void {
		$env_github_token = getenv( 'GITHUB_TOKEN' );
		$db_type          = getenv( 'WP_CLI_TEST_DBTYPE' );

		putenv( 'GITHUB_TOKEN' );

		file_put_contents( $this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'extension.feature', '@require-extension-imagick @require-extension-curl' );

		$expecteds = array();

		switch ( $db_type ) {
			case 'mariadb':
				$expecteds[] = '~@require-mysql';
				$expecteds[] = '~@require-sqlite';
				$expecteds[] = '~@skip-mariadb';
				break;
			case 'sqlite':
				$expecteds[] = '~@require-mariadb';
				$expecteds[] = '~@require-mysql';
				$expecteds[] = '~@require-mysql-or-mariadb';
				$expecteds[] = '~@skip-sqlite';
				break;
			case 'mysql':
			default:
				$expecteds[] = '~@require-mariadb';
				$expecteds[] = '~@require-sqlite';
				$expecteds[] = '~@skip-mysql';
				break;
		}

		// Check which extensions are loaded in the clean `php -n` environment to build the correct expectation.
		$imagick_loaded_in_script = (bool) exec( 'cd ' . escapeshellarg( $this->temp_dir ) . ' && ' . escapeshellarg( PHP_BINARY ) . ' -n -r "echo (int)extension_loaded(\'imagick\');"' );
		if ( ! $imagick_loaded_in_script ) {
			$expecteds[] = '~@require-extension-imagick';
		}
		$curl_loaded_in_script = (bool) exec( 'cd ' . escapeshellarg( $this->temp_dir ) . ' && ' . escapeshellarg( PHP_BINARY ) . ' -n -r "echo (int)extension_loaded(\'curl\');"' );
		if ( ! $curl_loaded_in_script ) {
			$expecteds[] = '~@require-extension-curl';
		}

		$base_expecteds = array( '~@github-api', '~@broken' );
		if ( 'sqlite' !== getenv( 'WP_CLI_TEST_OBJECT_CACHE' ) ) {
			$base_expecteds[] = '~@require-object-cache';
		} else {
			$base_expecteds[] = '~@skip-object-cache';
		}
		$expected = '--tags=' . implode( '&&', array_merge( $base_expecteds, $expecteds ) );
		$output   = $this->run_behat_tags_script();
		$this->assertSame( $expected, $output );

		putenv( false === $env_github_token ? 'GITHUB_TOKEN' : "GITHUB_TOKEN=$env_github_token" );
	}

	public function test_behat_tags_db_version(): void {
		$db_type = getenv( 'WP_CLI_TEST_DBTYPE' );

		$behat_tags = dirname( dirname( __DIR__ ) ) . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'behat-tags.php';

		// Just to get the get_db_version() function. Point the script at the empty temporary features folder,
		// so that it does not report on the scenarios of this package on STDERR, which output buffering does not catch.
		$env_features_folder = getenv( 'BEHAT_FEATURES_FOLDER' );
		putenv( 'BEHAT_FEATURES_FOLDER=' . $this->temp_dir . DIRECTORY_SEPARATOR . 'features' );
		ob_start();
		require $behat_tags;
		ob_end_clean();
		putenv( false === $env_features_folder ? 'BEHAT_FEATURES_FOLDER' : "BEHAT_FEATURES_FOLDER=$env_features_folder" );

		$db_version         = get_db_version();
		$minimum_db_version = expand_docker_series_version( $db_version ) . '.1';

		$contents  = '';
		$expecteds = array();

		switch ( $db_type ) {
			case 'mariadb':
				$contents    = "@require-mariadb-$minimum_db_version @less-than-mariadb-$db_version";
				$expecteds[] = '~@require-mysql';
				$expecteds[] = '~@require-sqlite';
				$expecteds[] = '~@skip-mariadb';
				$expecteds[] = "~@require-mariadb-$minimum_db_version";
				$expecteds[] = "~@less-than-mariadb-$db_version";
				break;
			case 'sqlite':
				$expecteds[] = '~@require-mariadb';
				$expecteds[] = '~@require-mysql';
				$expecteds[] = '~@require-mysql-or-mariadb';
				$expecteds[] = '~@skip-sqlite';
				break;
			case 'mysql':
			default:
				$contents    = "@require-mysql-$minimum_db_version @less-than-mysql-$db_version";
				$expecteds[] = '~@require-mariadb';
				$expecteds[] = '~@require-sqlite';
				$expecteds[] = '~@skip-mysql';
				$expecteds[] = "~@require-mysql-$minimum_db_version";
				$expecteds[] = "~@less-than-mysql-$db_version";
				break;
		}

		file_put_contents( $this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'extension.feature', $contents );

		$base_expecteds = array( '~@github-api', '~@broken' );
		if ( 'sqlite' !== getenv( 'WP_CLI_TEST_OBJECT_CACHE' ) ) {
			$base_expecteds[] = '~@require-object-cache';
		} else {
			$base_expecteds[] = '~@skip-object-cache';
		}
		$expected = '--tags=' . implode( '&&', array_merge( $base_expecteds, $expecteds ) );
		$output   = $this->run_behat_tags_script();
		$this->assertSame( $expected, $output );
	}

	public function test_behat_tags_docker_db_image(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'The scenarios do not run in Docker containers on Windows.' );
		}

		file_put_contents( $this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'db.feature', '@require-mysql @require-mariadb-10.6 @require-mariadb-11.4 @less-than-mariadb-10.5 @less-than-mariadb-11' );

		$base_expecteds = array( '~@github-api', '~@broken' );
		if ( 'sqlite' !== getenv( 'WP_CLI_TEST_OBJECT_CACHE' ) ) {
			$base_expecteds[] = '~@require-object-cache';
		} else {
			$base_expecteds[] = '~@skip-object-cache';
		}
		$expecteds = array( '~@require-mysql', '~@require-sqlite', '~@skip-mariadb', '~@require-mariadb-11.4', '~@less-than-mariadb-10.5' );
		$expected  = '--tags=' . implode( '&&', array_merge( $base_expecteds, $expecteds ) );
		$output    = $this->run_with_env(
			array(
				'GITHUB_TOKEN'          => null,
				'WP_VERSION'            => null,
				'WP_CLI_TEST_DBTYPE'    => 'mysql',
				'WP_CLI_TEST_DOCKER'    => 'force',
				'WP_CLI_TEST_DOCKER_DB' => 'mariadb:10.11',
			)
		);
		$this->assertSame( $expected, $output );
	}

	/**
	 * @dataProvider data_behat_tags_docker_db_series_granularity
	 *
	 * @param string        $docker_db
	 * @param string        $feature_tags
	 * @param array<string> $expected_db_skips
	 */
	#[DataProvider( 'data_behat_tags_docker_db_series_granularity' )] // phpcs:ignore PHPCompatibility.Attributes.NewAttributes.PHPUnitAttributeFound
	public function test_behat_tags_docker_db_series_granularity( string $docker_db, string $feature_tags, array $expected_db_skips ): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'The scenarios do not run in Docker containers on Windows.' );
		}

		file_put_contents( $this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'db.feature', $feature_tags );

		$base_expecteds = array( '~@github-api', '~@broken' );
		if ( 'sqlite' !== getenv( 'WP_CLI_TEST_OBJECT_CACHE' ) ) {
			$base_expecteds[] = '~@require-object-cache';
		} else {
			$base_expecteds[] = '~@skip-object-cache';
		}

		$expected = '--tags=' . implode( '&&', array_merge( $base_expecteds, $expected_db_skips ) );
		$output   = $this->run_with_env(
			array(
				'GITHUB_TOKEN'          => null,
				'WP_VERSION'            => null,
				'WP_CLI_TEST_DBTYPE'    => 'mysql',
				'WP_CLI_TEST_DOCKER'    => 'force',
				'WP_CLI_TEST_DOCKER_DB' => $docker_db,
			)
		);
		$this->assertSame( $expected, $output );
	}

	/**
	 * @return array<string, array{string, string, array<string>}>
	 */
	public static function data_behat_tags_docker_db_series_granularity(): array {
		return array(
			'rolling mysql minor series satisfies patch requirements' => array(
				'mysql:8.0',
				'@require-mysql-8.0 @require-mysql-8.0.19 @require-mysql-8.4 @less-than-mysql-8.0 @less-than-mysql-8.0.19 @less-than-mysql-8.4',
				array( '~@require-mariadb', '~@require-sqlite', '~@skip-mysql', '~@require-mysql-8.4', '~@less-than-mysql-8.0', '~@less-than-mysql-8.0.19' ),
			),
			'explicit mysql patch tag enforces exact patch version' => array(
				'mysql:8.0.18',
				'@require-mysql-8.0 @require-mysql-8.0.18 @require-mysql-8.0.19 @less-than-mysql-8.0.18 @less-than-mysql-8.0.19',
				array( '~@require-mariadb', '~@require-sqlite', '~@skip-mysql', '~@require-mysql-8.0.19', '~@less-than-mysql-8.0.18' ),
			),
			'rolling mariadb major series satisfies minor and patch requirements' => array(
				'mariadb:11',
				'@require-mariadb-11 @require-mariadb-11.4 @require-mariadb-11.4.2 @require-mariadb-12.0 @less-than-mariadb-11.4 @less-than-mariadb-12.0',
				array( '~@require-mysql', '~@require-sqlite', '~@skip-mariadb', '~@require-mariadb-12.0', '~@less-than-mariadb-11.4' ),
			),
			'rolling mariadb minor series satisfies patch requirements' => array(
				'mariadb:10.11',
				'@require-mariadb-10.11.5 @require-mariadb-11.4 @less-than-mariadb-10.11.5 @less-than-mariadb-11',
				array( '~@require-mysql', '~@require-sqlite', '~@skip-mariadb', '~@require-mariadb-11.4', '~@less-than-mariadb-10.11.5' ),
			),
			'qualified registry image with variant suffix' => array(
				'docker.io/library/mysql:8.0-oracle',
				'@require-mysql-8.0.19 @require-mysql-8.4 @less-than-mysql-8.0.19',
				array( '~@require-mariadb', '~@require-sqlite', '~@skip-mysql', '~@require-mysql-8.4', '~@less-than-mysql-8.0.19' ),
			),
		);
	}

	public function test_docker_db_series_reports_unpadded_version_in_summary(): void {
		if ( Utils\is_windows() ) {
			$this->markTestSkipped( 'The scenarios do not run in Docker containers on Windows.' );
		}

		file_put_contents(
			$this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'db-report.feature',
			"Feature: DB Report\n\n  @require-mysql-8.0.19\n  Scenario: Patch requirement\n    Given a step\n\n  @require-mysql-8.4\n  Scenario: Minor requirement\n    Given a step\n"
		);

		$result = $this->run_behat_tags_script_with_streams(
			array(
				'WP_CLI_TEST_DBTYPE'    => 'mysql',
				'WP_CLI_TEST_DOCKER'    => 'force',
				'WP_CLI_TEST_DOCKER_DB' => 'mysql:8.0',
			)
		);

		$this->assertSame( 0, $result['exit_code'] );
		$this->assertStringNotContainsString( '@require-mysql-8.0.19', $result['stdout'] );
		$this->assertStringContainsString( '~@require-mysql-8.4', $result['stdout'] );
		$this->assertStringContainsString( '@require-mysql-8.4, as the database is MySQL 8.0: ', $result['stderr'] );
		$this->assertStringNotContainsString( '9999', $result['stderr'] );
	}

	public function test_behat_tags_os(): void {
		$env_github_token = getenv( 'GITHUB_TOKEN' );
		$db_type          = getenv( 'WP_CLI_TEST_DBTYPE' );

		putenv( 'GITHUB_TOKEN' );

		file_put_contents( $this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'os.feature', '@require-windows @skip-windows @require-macos @skip-macos @require-linux @skip-linux' );

		$expecteds = array();

		switch ( $db_type ) {
			case 'mariadb':
				$expecteds[] = '~@require-mysql';
				$expecteds[] = '~@require-sqlite';
				$expecteds[] = '~@skip-mariadb';
				break;
			case 'sqlite':
				$expecteds[] = '~@require-mariadb';
				$expecteds[] = '~@require-mysql';
				$expecteds[] = '~@require-mysql-or-mariadb';
				$expecteds[] = '~@skip-sqlite';
				break;
			case 'mysql':
			default:
				$expecteds[] = '~@require-mariadb';
				$expecteds[] = '~@require-sqlite';
				$expecteds[] = '~@skip-mysql';
				break;
		}

		$is_windows = 'Windows' === PHP_OS_FAMILY;
		$is_macos   = 'Darwin' === PHP_OS_FAMILY;
		$is_linux   = 'Linux' === PHP_OS_FAMILY;

		if ( ! $is_windows ) {
			$expecteds[] = '~@require-windows';
		}
		if ( $is_windows ) {
			$expecteds[] = '~@skip-windows';
		}
		if ( ! $is_macos ) {
			$expecteds[] = '~@require-macos';
		}
		if ( $is_macos ) {
			$expecteds[] = '~@skip-macos';
		}
		if ( ! $is_linux ) {
			$expecteds[] = '~@require-linux';
		}
		if ( $is_linux ) {
			$expecteds[] = '~@skip-linux';
		}

		$base_expecteds = array( '~@github-api', '~@broken' );
		if ( 'sqlite' !== getenv( 'WP_CLI_TEST_OBJECT_CACHE' ) ) {
			$base_expecteds[] = '~@require-object-cache';
		} else {
			$base_expecteds[] = '~@skip-object-cache';
		}
		$expected = '--tags=' . implode( '&&', array_merge( $base_expecteds, $expecteds ) );
		$output   = $this->run_behat_tags_script();
		$this->assertSame( $expected, $output );

		putenv( false === $env_github_token ? 'GITHUB_TOKEN' : "GITHUB_TOKEN=$env_github_token" );
	}

	public function test_behat_tags_skip_db_type(): void {
		$env_github_token = getenv( 'GITHUB_TOKEN' );
		$db_type          = getenv( 'WP_CLI_TEST_DBTYPE' );

		putenv( 'GITHUB_TOKEN' );

		file_put_contents( $this->temp_dir . '/features/skip_db.feature', '@skip-mysql @skip-mariadb @skip-sqlite' );

		$expecteds = array();

		switch ( $db_type ) {
			case 'mariadb':
				$expecteds[] = '~@require-mysql';
				$expecteds[] = '~@require-sqlite';
				$expecteds[] = '~@skip-mariadb';
				break;
			case 'sqlite':
				$expecteds[] = '~@require-mariadb';
				$expecteds[] = '~@require-mysql';
				$expecteds[] = '~@require-mysql-or-mariadb';
				$expecteds[] = '~@skip-sqlite';
				break;
			case 'mysql':
			default:
				$expecteds[] = '~@require-mariadb';
				$expecteds[] = '~@require-sqlite';
				$expecteds[] = '~@skip-mysql';
				break;
		}

		$base_expecteds = array( '~@github-api', '~@broken' );
		if ( 'sqlite' !== getenv( 'WP_CLI_TEST_OBJECT_CACHE' ) ) {
			$base_expecteds[] = '~@require-object-cache';
		} else {
			$base_expecteds[] = '~@skip-object-cache';
		}
		$expected = '--tags=' . implode( '&&', array_merge( $base_expecteds, $expecteds ) );
		$output   = $this->run_behat_tags_script();
		$this->assertSame( $expected, $output );

		putenv( false === $env_github_token ? 'GITHUB_TOKEN' : "GITHUB_TOKEN=$env_github_token" );
	}

	/**
	 * Write a feature file carrying the given tag.
	 *
	 * @param string $tag
	 */
	private function write_tagged_feature( $tag ): void {
		file_put_contents(
			$this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'tagged.feature',
			$tag . "\nFeature: Tagged\n"
		);
	}

	/**
	 * Run the script with the given environment, restoring it afterwards.
	 *
	 * @param array<string, ?string> $env Variables to set, or null to unset.
	 * @return string|false
	 */
	private function run_with_env( array $env ) {
		$previous = array();

		foreach ( $env as $name => $value ) {
			$current           = getenv( $name );
			$previous[ $name ] = false === $current ? null : $current;

			putenv( null === $value ? $name : "{$name}={$value}" );
		}

		try {
			return $this->run_behat_tags_script();
		} finally {
			foreach ( $previous as $name => $value ) {
				putenv( null === $value ? $name : "{$name}={$value}" );
			}
		}
	}

	public function test_require_wp_stable_is_skipped_for_an_archive(): void {
		$this->write_tagged_feature( '@require-wp-stable' );

		$output = $this->run_with_env(
			array(
				'WP_VERSION'           => '6.4.2',
				'WP_CLI_TEST_CORE_ZIP' => $this->temp_dir . DIRECTORY_SEPARATOR . 'wordpress.zip',
			)
		);

		$this->assertStringContainsString( '~@require-wp-stable', (string) $output );
	}

	public function test_require_wp_stable_is_skipped_on_trunk(): void {
		$this->write_tagged_feature( '@require-wp-stable' );

		$output = $this->run_with_env(
			array(
				'WP_VERSION'           => 'trunk',
				'WP_CLI_TEST_CORE_ZIP' => null,
			)
		);

		$this->assertStringContainsString( '~@require-wp-stable', (string) $output );
	}

	public function test_require_wp_stable_runs_on_a_release(): void {
		$this->write_tagged_feature( '@require-wp-stable' );

		$output = $this->run_with_env(
			array(
				'WP_VERSION'           => '6.4.2',
				'WP_CLI_TEST_CORE_ZIP' => null,
			)
		);

		$this->assertStringNotContainsString( '@require-wp-stable', (string) $output );
	}

	public function test_require_mysql_socket_is_skipped_without_a_socket(): void {
		$this->write_tagged_feature( '@require-mysql-socket' );

		$output = $this->run_with_env(
			array( 'WP_CLI_TEST_DBSOCKET' => $this->temp_dir . DIRECTORY_SEPARATOR . 'missing.sock' )
		);

		$this->assertStringContainsString( '~@require-mysql-socket', (string) $output );
	}

	public function test_require_mysql_socket_runs_with_a_socket(): void {
		$this->write_tagged_feature( '@require-mysql-socket' );

		$socket = $this->temp_dir . DIRECTORY_SEPARATOR . 'mysql.sock';
		touch( $socket );

		$output = $this->run_with_env( array( 'WP_CLI_TEST_DBSOCKET' => $socket ) );

		$this->assertStringNotContainsString( '@require-mysql-socket', (string) $output );
	}

	/**
	 * A socket given only as part of WP_CLI_TEST_DBHOST is not one the scenarios using this tag
	 * can find, so it must not count as available.
	 */
	public function test_require_mysql_socket_ignores_a_socket_in_the_host(): void {
		foreach ( array( '/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock' ) as $location ) {
			if ( file_exists( $location ) ) {
				$this->markTestSkipped( "A socket exists at {$location}, which counts as available regardless of the host." );
			}
		}

		$this->write_tagged_feature( '@require-mysql-socket' );

		$socket = $this->temp_dir . DIRECTORY_SEPARATOR . 'mysql.sock';
		touch( $socket );

		$output = $this->run_with_env(
			array(
				'WP_CLI_TEST_DBSOCKET' => null,
				'WP_CLI_TEST_DBHOST'   => 'localhost:' . $socket,
			)
		);

		$this->assertStringContainsString( '~@require-mysql-socket', (string) $output );
	}

	/**
	 * Tags no scenario carries do not need to be filtered out.
	 */
	public function test_unused_tags_are_not_filtered_out(): void {
		$this->write_tagged_feature( '@some-other-tag' );

		$output = $this->run_with_env(
			array(
				'WP_VERSION'           => 'trunk',
				'WP_CLI_TEST_DBSOCKET' => $this->temp_dir . DIRECTORY_SEPARATOR . 'missing.sock',
			)
		);

		$this->assertStringNotContainsString( '@require-wp-stable', (string) $output );
		$this->assertStringNotContainsString( '@require-mysql-socket', (string) $output );
	}

	/**
	 * Run the script and capture its output streams and exit code.
	 *
	 * @param array<string, string> $env Additional environment variables.
	 * @return array{stdout: string, stderr: string, exit_code: int}
	 */
	private function run_behat_tags_script_with_streams( array $env = array() ): array {
		$behat_tags = dirname( dirname( __DIR__ ) ) . DIRECTORY_SEPARATOR . 'utils' . DIRECTORY_SEPARATOR . 'behat-tags.php';
		$command    = escapeshellarg( PHP_BINARY ) . ' -n ' . escapeshellarg( $behat_tags );

		$env = array_merge(
			getenv(),
			array( 'BEHAT_FEATURES_FOLDER' => $this->temp_dir . DIRECTORY_SEPARATOR . 'features' ),
			$env
		);

		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$this->temp_dir,
			$env
		);
		$this->assertIsResource( $process );

		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );

		return array(
			'stdout'    => $stdout,
			'stderr'    => $stderr,
			'exit_code' => proc_close( $process ),
		);
	}

	public function test_filtered_scenarios_are_reported(): void {
		file_put_contents(
			$this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'report.feature',
			"Feature: Report\n\n  @require-extension-wpclinonexistent\n  Scenario: Needs an extension\n    Given a step\n\n  @broken\n  Scenario: Broken\n    Given a step\n\n  Scenario: Runs\n    Given a step\n      \"\"\"\n      Scenario: Not a scenario of this file\n      \"\"\"\n"
		);

		$result = $this->run_behat_tags_script_with_streams();

		$this->assertSame( 0, $result['exit_code'] );
		$this->assertStringContainsString( '~@require-extension-wpclinonexistent', $result['stdout'] );
		$this->assertStringContainsString( 'Not running 2 of 3 scenarios:', $result['stderr'] );
		$this->assertStringContainsString( 'Not available in this environment:', $result['stderr'] );
		$this->assertStringContainsString( '@require-extension-wpclinonexistent, as the PHP extension "wpclinonexistent" is not loaded: ', $result['stderr'] );
		$this->assertStringContainsString( 'report.feature:4', $result['stderr'] );
		$this->assertStringContainsString( 'Not part of this configuration:', $result['stderr'] );
		$this->assertStringContainsString( 'report.feature:8', $result['stderr'] );
	}

	public function test_strict_requirements_stop_before_the_run(): void {
		file_put_contents(
			$this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'strict.feature',
			"Feature: Strict\n\n  @require-extension-wpclinonexistent\n  Scenario: Needs an extension\n    Given a step\n"
		);

		$result = $this->run_behat_tags_script_with_streams( array( 'WP_CLI_TEST_STRICT_REQUIREMENTS' => '1' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertSame( '', $result['stdout'] );
		$this->assertStringContainsString( 'Stopping, as WP_CLI_TEST_STRICT_REQUIREMENTS is set and 1 scenarios cannot run in this environment.', $result['stderr'] );
	}

	public function test_strict_requirements_allow_other_configurations(): void {
		file_put_contents(
			$this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'strict.feature',
			"Feature: Strict\n\n  @broken\n  Scenario: Broken\n    Given a step\n"
		);

		$result = $this->run_behat_tags_script_with_streams( array( 'WP_CLI_TEST_STRICT_REQUIREMENTS' => '1' ) );

		$this->assertSame( 0, $result['exit_code'] );
		$this->assertStringContainsString( '~@broken', $result['stdout'] );
	}

	public function test_missing_commands_are_filtered_out_and_reported(): void {
		file_put_contents(
			$this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'commands.feature',
			"Feature: Commands\n\n  @require-bin-wpclinonexistentcommand\n  Scenario: Needs a missing command\n    Given a step\n\n  @require-bin-php\n  Scenario: Needs PHP\n    Given a step\n"
		);

		$result = $this->run_behat_tags_script_with_streams();

		$this->assertStringContainsString( '~@require-bin-wpclinonexistentcommand', $result['stdout'] );
		$this->assertStringNotContainsString( '@require-bin-php', $result['stdout'] );
		$this->assertStringContainsString( '@require-bin-wpclinonexistentcommand, as the command "wpclinonexistentcommand" is not available: ', $result['stderr'] );
	}

	public function test_unknown_requirement_tags_are_warned_about(): void {
		file_put_contents(
			$this->temp_dir . DIRECTORY_SEPARATOR . 'features' . DIRECTORY_SEPARATOR . 'unknown.feature',
			"Feature: Unknown\n\n  @require-wpclinonexistent\n  Scenario: Has an unknown requirement\n    Given a step\n"
		);

		$result = $this->run_behat_tags_script_with_streams();

		$this->assertStringContainsString( 'Warning: @require-wpclinonexistent is not a known requirement and does not filter anything: ', $result['stderr'] );
		$this->assertStringContainsString( 'unknown.feature:4', $result['stderr'] );
	}
}
