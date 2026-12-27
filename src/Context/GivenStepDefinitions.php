<?php

namespace WP_CLI\Tests\Context;

use Behat\Gherkin\Node\PyStringNode;
use Behat\Gherkin\Node\TableNode;
use Behat\Step\Given;
use RuntimeException;
use WP_CLI\Utils;
use WP_CLI\Path;

trait GivenStepDefinitions {

	/**
	 * Creates an empty directory.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given an empty directory
	 *   ...
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'an empty directory' )]
	public function given_an_empty_directory(): void {
		$this->create_run_dir();
	}

	/**
	 * Creates or deletes a specific directory.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given an empty foo-plugin directory
	 *   And a non-existent bar-plugin directory
	 *   ...
	 * ```
	 *
	 * @access public
	 *
	 * @param string $empty_or_nonexistent
	 * @param string $dir
	 */
	#[Given( '/^an? (empty|non-existent) ([^\s]+) directory$/' )]
	public function given_a_specific_directory( $empty_or_nonexistent, $dir ): void {
		$dir = $this->replace_variables( $dir );
		if ( ! Path::is_absolute( $dir ) ) {
			$dir = $this->variables['RUN_DIR'] . "/$dir";
		}

		// Mac OS X can prefix the `/var` folder to turn it into `/private/var`.
		$dir = preg_replace( '|^/private/var/|', '/var/', $dir ) ?? $dir;

		$temp_dir_original = Path::normalize( sys_get_temp_dir() );
		$temp_dir_real     = realpath( sys_get_temp_dir() );
		$temp_dir_real     = $temp_dir_real ? Path::normalize( $temp_dir_real ) : $temp_dir_original;
		$dir               = Path::normalize( $dir );

		// Also normalize temp dir for Mac OS X.
		$temp_dir_original = preg_replace( '|^/private/var/|', '/var/', $temp_dir_original ) ?? $temp_dir_original;
		$temp_dir_real     = preg_replace( '|^/private/var/|', '/var/', $temp_dir_real ) ?? $temp_dir_real;

		$is_windows = Utils\is_windows();

		$in_temp = 0 === ( $is_windows ? stripos( $dir, $temp_dir_original ) : strpos( $dir, $temp_dir_original ) )
			|| 0 === ( $is_windows ? stripos( $dir, $temp_dir_real ) : strpos( $dir, $temp_dir_real ) )
			|| 0 === ( $is_windows ? stripos( $dir, "/private{$temp_dir_original}" ) : strpos( $dir, "/private{$temp_dir_original}" ) )
			|| 0 === ( $is_windows ? stripos( $dir, "/private{$temp_dir_real}" ) : strpos( $dir, "/private{$temp_dir_real}" ) );

		if ( ! $in_temp ) {
			throw new RuntimeException(
				sprintf(
					"Attempted to delete directory '%s' that is not in the temp directory '%s'. " . __FILE__ . ':' . __LINE__,
					$dir,
					$temp_dir_real
				)
			);
		}

		self::remove_dir( $dir );
		if ( 'empty' === $empty_or_nonexistent ) {
			mkdir( $dir, 0777, true /*recursive*/ );
		}
	}

	/**
	 * Clears the WP-CLI cache directory.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given an empty cache
	 *   ...
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'an empty cache' )]
	public function given_an_empty_cache(): void {
		$this->variables['SUITE_CACHE_DIR'] = FeatureContext::create_cache_dir();
	}

	/**
	 * Creates a file with the given contents.
	 *
	 * The file can be created either in the current working directory
	 * or in the cache directory.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a wp-cli.yml file:
	 *     """
	 *     @foo:
	 *       path: foo
	 *       user: admin
	 *     """
	 * ```
	 *
	 * @access public
	 *
	 * @param string $path
	 * @param string $type
	 * @param PyStringNode $content
	 */
	#[Given( '/^an? ("[^"]+"|[^\s]+) (file|cache file):$/' )]
	public function given_a_specific_file( $path, $type, PyStringNode $content ): void {
		// An undefined variable would turn into an empty string, and could make the path absolute.
		if ( preg_match_all( '/\{([A-Z_][A-Z_0-9]*)\}/', (string) $path, $matches ) ) {
			foreach ( $matches[1] as $key ) {
				if ( ! array_key_exists( $key, $this->variables ) ) {
					throw new RuntimeException( "The {{$key}} variable in the file path is not defined." );
				}
			}
		}

		$path    = trim( $this->replace_variables( (string) $path ), '"' );
		$content = $this->replace_variables( (string) $content ) . "\n";
		if ( 'cache file' === $type ) {
			$full_path = $this->variables['SUITE_CACHE_DIR'] . "/$path";
		} elseif ( Path::is_absolute( $path ) ) {
			// Such as {PLUGIN_DIR}/readme.txt.
			$full_path = $path;
		} else {
			$full_path = $this->variables['RUN_DIR'] . "/$path";
		}
		$dir = dirname( $full_path );
		if ( ! file_exists( $dir ) ) {
			mkdir( $dir, 0777, true /*recursive*/ );
		}
		file_put_contents( $full_path, $content );
	}

	/**
	 * Search and replace a string in a file using regex.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given "Foo" replaced with "Bar" in the readme.html file
	 *   ...
	 * ```
	 *
	 * @access public
	 *
	 * @param string $search
	 * @param string $replace
	 * @param string $path
	 */
	#[Given( '/^"([^"]+)" replaced with "([^"]+)" in the ([^\s]+) file$/' )]
	public function given_string_replaced_with_string_in_a_specific_file( $search, $replace, $path ): void {
		$full_path = $this->variables['RUN_DIR'] . "/$path";
		$contents  = (string) file_get_contents( $full_path );
		$contents  = str_replace( $search, $replace, $contents );
		file_put_contents( $full_path, $contents );
	}

	/**
	 * Mock HTTP requests to a given URL.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given that HTTP requests to https://api.github.com/repos/wp-cli/wp-cli/releases?per_page=100 will respond with:
	 *     """
	 *     HTTP/1.1 200
	 *     Content-Type: application/json
	 *
	 *     { "foo": "bar" }
	 *     """
	 * ```
	 *
	 * @access public
	 *
	 * @param string $url_or_pattern
	 * @param PyStringNode $content
	 */
	#[Given( '/^that HTTP requests to (.*?) will respond with:$/' )]
	public function given_a_request_to_a_url_respond_with_file( $url_or_pattern, PyStringNode $content ): void {
		if ( ! isset( $this->variables['RUN_DIR'] ) ) {
			$this->create_run_dir();
		}

		$mock_file = $this->variables['RUN_DIR'] . '/mock-requests.php';
		$data_file = $this->variables['RUN_DIR'] . '/mock-requests-data.php';
		$dir       = dirname( $mock_file );

		if ( ! file_exists( $dir ) ) {
			mkdir( $dir, 0777, true /*recursive*/ );
		}

		$this->mocked_requests[ $url_or_pattern ] = (string) $content;

		file_put_contents(
			$data_file,
			'<?php' . PHP_EOL . 'return ' . var_export( $this->mocked_requests, true /* return */ ) . ';' . PHP_EOL
		);

		copy( __DIR__ . '/templates/mock-requests.php', $mock_file );
	}

	/**
	 * Download WordPress files without installing.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given an empty directory
	 *   And WP files
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'WP files' )]
	public function given_wp_files(): void {
		$this->download_wp();
	}

	/**
	 * Create a wp-config.php file using `wp config create`.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given an empty directory
	 *   And WP files
	 *   And wp-config.php
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'wp-config.php' )]
	public function given_wp_config_php(): void {
		$this->create_config();
	}

	/**
	 * Creates an empty database.
	 *
	 * Has no effect when tests run with SQLite.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a database
	 *   ...
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'a database' )]
	public function given_a_database(): void {
		$this->create_db();
	}

	/**
	 * Installs WordPress.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation
	 *   ...
	 *
	 * Scenario: My other scenario
	 *   Given a WP install
	 *   ...
	 *
	 * Scenario: My version-specific scenario
	 *   Given a WP 6.4.2 installation
	 *   ...
	 * ```
	 *
	 * @access public
	 *
	 * @param string $version Optional version number (may include leading space)
	 */
	#[Given( '/^a WP( \d[^\s]+)? install(?:ation)?$/' )]
	public function given_a_wp_installation( $version = '' ): void {
		$this->install_wp( '', trim( $version ) );
	}

	/**
	 * Installs WordPress in a given directory.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation in 'foo'
	 *   ...
	 *
	 * Scenario: My other scenario
	 *   Given a WP install in 'bar'
	 *   ...
	 *
	 * Scenario: My version-specific scenario
	 *   Given a WP 6.4.2 installation in 'subdir'
	 *   ...
	 * ```
	 *
	 * @access public
	 *
	 * @param string $version Optional version number (may include leading space)
	 * @param string $subdir
	 */
	#[Given( '/^a WP( [^\s]+)? install(?:ation)? in [\'"]?([^\'"]+)[\'"]?$/' )]
	public function given_a_wp_installation_in_a_specific_folder( $version = '', $subdir = '' ): void {
		$this->install_wp( $subdir, trim( $version ) );
	}

	/**
	 * Installs WordPress with Composer.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation with Composer
	 *   ...
	 *
	 * Scenario: My other scenario
	 *   Given a WP install with Composer
	 *   ...
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'a WP install(ation) with Composer' )]
	public function given_a_wp_installation_with_composer(): void {
		$this->install_wp_with_composer();
	}

	/**
	 * Installs WordPress with Composer and a custom vendor directory.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation with Composer and a custom vendor directory 'vendor-custom'
	 *   ...
	 *
	 * Scenario: My other scenario
	 *   Given a WP install with Composer with Composer and a custom vendor directory 'vendor-custom'
	 *   ...
	 * ```
	 *
	 * @access public
	 *
	 * @param string $vendor_directory
	 */
	#[Given( 'a WP install(ation) with Composer and a custom vendor directory :vendor_directory' )]
	public function given_a_wp_installation_with_composer_and_a_custom_vendor_folder( $vendor_directory ): void {
		$this->install_wp_with_composer( $vendor_directory );
	}

	/**
	 * Installs WordPress Multisite.
	 *
	 * Supports either subdirectory or subdomain installation.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP multisite subdomain installation
	 *   ...
	 *
	 * Scenario: My other scenario
	 *   Given a WP subdirectory install
	 *   ...
	 * ```
	 *
	 * @access public
	 *
	 * @param string $type Multisite installation type.
	 */
	#[Given( '/^a WP multisite (subdirectory|subdomain)?\s?(?:install|installation)$/' )]
	public function given_a_wp_multisite_installation( $type = 'subdirectory' ): void {
		$this->install_wp();
		$subdomains = ! empty( $type ) && 'subdomain' === $type ? 1 : 0;
		$this->proc(
			'wp core install-network',
			array(
				'title'      => 'WP CLI Network',
				'subdomains' => $subdomains,
			)
		)->run_check();
	}

	/**
	 * Removes all themes and installs, and optionally activates, the listed ones instead.
	 *
	 * Takes the same lines as `Given these installed themes:`. This replaces running
	 * `wp theme delete --all --force` followed by one or more `wp theme install` commands.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation
	 *   And only these installed themes:
	 *     """
	 *     twentysixteen
	 *     twentyseventeen
	 *     """
	 * ```
	 *
	 * @access public
	 *
	 * @param string       $kind Either 'themes' or 'and active themes'.
	 * @param PyStringNode $stream
	 */
	#[Given( '/^only these installed (themes|and active themes):$/' )]
	public function given_only_these_installed_themes( $kind, PyStringNode $stream ): void {
		$lines    = array_filter( array_map( 'trim', explode( "\n", $this->replace_variables( (string) $stream ) ) ) );
		$activate = 'and active themes' === $kind;

		$this->remove_all_themes();
		$this->install_extensions( 'theme', $lines, $activate );
	}

	/**
	 * Installs and optionally activates one or more plugins or themes.
	 *
	 * Plugins and themes from WordPress.org are downloaded once and copied from a local cache
	 * afterwards. Each line holds a slug, optionally followed by `--version=<version>` and `--force`. Other
	 * lines, like a URL or a path to a ZIP file, are installed with `wp plugin install` or
	 * `wp theme install` every time.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation
	 *   And these installed and active plugins:
	 *     """
	 *     akismet
	 *     wordpress-importer
	 *     """
	 *
	 * Scenario: My other scenario
	 *   Given a WP installation
	 *   And these installed themes:
	 *     """
	 *     twentysixteen
	 *     twentyseventeen --version=1.0
	 *     """
	 * ```
	 *
	 * @access public
	 *
	 * @param string       $active
	 * @param string       $type
	 * @param PyStringNode $stream
	 */
	#[Given( '/^these installed (and active )?(plugins|themes):$/' )]
	public function given_these_installed_plugins_or_themes( $active, $type, PyStringNode $stream ): void {
		$lines    = array_filter( array_map( 'trim', explode( "\n", $this->replace_variables( (string) $stream ) ) ) );
		$type     = 'plugins' === $type ? 'plugin' : 'theme';
		$activate = '' !== trim( $active );

		$this->install_extensions( $type, $lines, $activate );
	}

	/**
	 * Runs several setup commands in a single process.
	 *
	 * Avoids loading WordPress once per command when a scenario needs several fixtures. The `command`
	 * column holds the WP-CLI commands, which all have to succeed. The optional `save` column names a
	 * variable to save the command's STDOUT into, which later commands in the same table can use.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation
	 *   And these setup commands:
	 *     | command                                                | save     |
	 *     | wp post create --post_title="First post" --porcelain   | POST_ID  |
	 *     | wp post meta add {POST_ID} color blue                  |          |
	 *     | wp term create category Fruit --porcelain              | TERM_ID  |
	 * ```
	 *
	 * @access public
	 *
	 * @param TableNode $table
	 */
	#[Given( 'these setup commands:' )]
	public function given_these_setup_commands( TableNode $table ): void {
		$commands = [];
		foreach ( $table->getHash() as $row ) {
			if ( ! isset( $row['command'] ) ) {
				throw new RuntimeException( 'The setup commands table needs a "command" column.' );
			}
			$commands[] = [ $row['command'], trim( $row['save'] ?? '', '{} ' ) ];
		}

		$this->run_commands_in_single_process( $commands );
	}

	/**
	 * Configure a custom `wp-content` directory.
	 *
	 * Defines the `WP_CONTENT_DIR`, `WP_PLUGIN_DIR`, and `WPMU_PLUGIN_DIR` constants.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP install
	 *   And a custom wp-content directory
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'a custom wp-content directory' )]
	public function given_a_custom_wp_directory(): void {
		$wp_config_path = $this->variables['RUN_DIR'] . '/wp-config.php';

		$wp_config_code = (string) file_get_contents( $wp_config_path );

		$this->move_files( 'wp-content', 'my-content' );
		$this->add_line_to_wp_config(
			$wp_config_code,
			"define( 'WP_CONTENT_DIR', dirname(__FILE__) . '/my-content' );"
		);

		$this->move_files( 'my-content/plugins', 'my-plugins' );
		$this->add_line_to_wp_config(
			$wp_config_code,
			"define( 'WP_PLUGIN_DIR', __DIR__ . '/my-plugins' );"
		);

		$this->move_files( 'my-content/mu-plugins', 'my-mu-plugins' );
		$this->add_line_to_wp_config(
			$wp_config_code,
			"define( 'WPMU_PLUGIN_DIR', __DIR__ . '/my-mu-plugins' );"
		);

		file_put_contents( $wp_config_path, $wp_config_code );

		$this->set_content_dir_variables( $this->variables['RUN_DIR'] . '/my-content', $this->variables['RUN_DIR'] . '/my-plugins' );

		if ( 'sqlite' === self::$db_type ) {
			$db_dropin = $this->variables['RUN_DIR'] . '/my-content/db.php';

			/* similar to https://github.com/WordPress/sqlite-database-integration/blob/3306576c9b606bc23bbb26c15383fef08e03ab11/activate.php#L95 */
			$file_contents = str_replace(
				'mu-plugins/',
				'../my-mu-plugins/',
				(string) file_get_contents( $db_dropin )
			);

			file_put_contents( $db_dropin, $file_contents );
		}
	}

	/**
	 * Download multiple files into the given destinations.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given download:
	 *     | path                | url                                   |
	 *     | {CACHE_DIR}/foo.jpg | https://example.com/foo.jpg           |
	 *     | {CACHE_DIR}/bar.png | https://example.com/another-image.png |
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'download:' )]
	public function given_a_download( TableNode $table ): void {
		foreach ( $table->getHash() as $row ) {
			$path = $this->replace_variables( $row['path'] );
			if ( file_exists( $path ) ) {
				// Assume it's the same file and skip re-download.
				continue;
			}

			self::download_file( $row['url'], $path );
		}
	}

	/**
	 * Download a file, trying again if the server is temporarily unavailable.
	 *
	 * `Utils\http_request()` only retries failed connections, not error responses.
	 *
	 * @param string $url         URL to download.
	 * @param string $path        Path to save the file to. Only created if the download succeeds.
	 * @param int    $retry_delay Seconds to wait before the first retry. Doubles with each retry.
	 */
	private static function download_file( string $url, string $path, int $retry_delay = 2 ): void {
		$max_attempts = 5;
		$temp_path    = $path . uniqid( '.', true );

		try {
			for ( $attempt = 1; $attempt <= $max_attempts; $attempt++ ) {
				$status_code = (int) Utils\http_request( 'GET', $url, null, [], [ 'filename' => $temp_path ] )->status_code;

				if ( 200 === $status_code ) {
					if ( ! rename( $temp_path, $path ) ) {
						throw new RuntimeException( "Could not save {$url} to {$path}" );
					}
					return;
				}

				if ( ! in_array( $status_code, [ 429, 500, 502, 503, 504 ], true ) || $attempt === $max_attempts ) {
					throw new RuntimeException( "Could not download {$url} (HTTP code {$status_code})" );
				}

				sleep( $retry_delay );
				$retry_delay *= 2;
			}
		} finally {
			if ( file_exists( $temp_path ) ) {
				unlink( $temp_path );
			}
		}
	}

	/**
	 * Store STDOUT or STDERR contents in a variable.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   When I run `wp package path`
	 *   Then save STDOUT as {PACKAGE_PATH}
	 *
	 * Scenario: My other scenario
	 *   When I run `wp core download`
	 *   Then save STDOUT 'Downloading WordPress ([\d\.]+)' as {VERSION}
	 * ```
	 *
	 * @access public
	 *
	 * @param string $stream
	 * @param string $output_filter
	 * @param string $key
	 */
	#[Given( '/^save (STDOUT|STDERR) ([\'].+[^\'])?\s?as \{(\w+)\}$/' )]
	public function given_saved_stdout_stderr( $stream, $output_filter, $key ): void {
		$stream = strtolower( $stream );

		if ( $output_filter ) {
			$output_filter = '/' . trim( str_replace( '%s', '(.+[^\b])', $output_filter ), "' " ) . '/';
			if ( false !== preg_match( $output_filter, $this->result->$stream, $matches ) ) {
				$output = (string) array_pop( $matches );
			} else {
				$output = '';
			}
		} else {
			$output = $this->result->$stream;
		}
		$this->variables[ $key ] = trim( $output, "\n" );
	}

	/**
	 * Build a new WP-CLI Phar file with a given version.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given an empty directory
	 *   And a new Phar with version "2.11.0"
	 * ```
	 *
	 * @access public
	 *
	 * @param string $version
	 */
	#[Given( '/^a new Phar with (?:the same version|version "([^"]+)")$/' )]
	public function given_a_new_phar_with_a_specific_version( $version = 'same' ): void {
		$this->build_phar( $version );
	}

	/**
	 * Download a specific WP-CLI Phar version from GitHub.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given an empty directory
	 *   And a downloaded Phar with version "2.11.0"
	 *
	 * Scenario: My other scenario
	 *   Given an empty directory
	 *   And a downloaded Phar with the same version
	 * ```
	 *
	 * @access public
	 *
	 * @param string $version
	 */
	#[Given( '/^a downloaded Phar with (?:the same version|version "([^"]+)")$/' )]
	public function given_a_downloaded_phar_with_a_specific_version( $version = 'same' ): void {
		$this->download_phar( $version );
	}

	/**
	 * Stores the contents of the given file in a variable.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation with Composer
	 *   And save the {RUN_DIR}/composer.json file as {COMPOSER_JSON}
	 * ```
	 *
	 * @access public
	 *
	 * @param string $filepath
	 * @param string $output_filter
	 * @param string $key
	 */
	#[Given( '/^save the (.+) file ([\'].+[^\'])?as \{(\w+)\}$/' )]
	public function given_saved_a_specific_file( $filepath, $output_filter, $key ): void {
		$full_file = (string) file_get_contents( $this->replace_variables( $filepath ) );

		if ( $output_filter ) {
			$output_filter = '/' . trim( str_replace( '%s', '(.+[^\b])', $output_filter ), "' " ) . '/';
			if ( false !== preg_match( $output_filter, $full_file, $matches ) ) {
				$output = (string) array_pop( $matches );
			} else {
				$output = '';
			}
		} else {
			$output = $full_file;
		}
		$this->variables[ $key ] = trim( $output, "\n" );
	}

	/**
	 * Modify wp-config.php to set `WP_CONTENT_DIR` to an empty string.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP install
	 *   And a misconfigured WP_CONTENT_DIR constant directory
	 *  ```
	 *
	 * @access public
	 */
	#[Given( 'a misconfigured WP_CONTENT_DIR constant directory' )]
	public function given_a_misconfigured_wp_content_dir_constant_directory(): void {
		$wp_config_path = $this->variables['RUN_DIR'] . '/wp-config.php';

		$wp_config_code = (string) file_get_contents( $wp_config_path );

		$this->add_line_to_wp_config(
			$wp_config_code,
			"define( 'WP_CONTENT_DIR', '' );"
		);

		file_put_contents( $wp_config_path, $wp_config_code );
	}

	/**
	 * Add `wp-cli/wp-cli` as a Composer dependency.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation with Composer
	 *   And a dependency on current wp-cli
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'a dependency on current wp-cli' )]
	public function given_a_dependency_on_wp_cli(): void {
		$this->composer_require_current_wp_cli();
	}

	/**
	 * Start a PHP built-in web server in the current directory.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation
	 *   And a PHP built-in web server
	 * ```
	 *
	 * @access public
	 */
	#[Given( 'a PHP built-in web server' )]
	public function given_a_php_built_in_web_server(): void {
		$this->start_php_server();
	}

	/**
	 * Start a PHP built-in web server in the given subdirectory.
	 *
	 * ```
	 * Scenario: My example scenario
	 *   Given a WP installation
	 *   And a PHP built-in web server to serve 'WordPress'
	 * ```
	 *
	 * @access public
	 *
	 * @param string $subdir
	 */
	#[Given( 'a PHP built-in web server to serve :subdir' )]
	public function given_a_php_built_in_web_server_to_serve_a_specific_folder( $subdir ): void {
		$this->start_php_server( $subdir );
	}
}
