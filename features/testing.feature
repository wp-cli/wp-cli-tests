Feature: Test that WP-CLI loads.

  Scenario: WP-CLI loads for your tests
    Given a WP install

    When I run `wp eval 'echo "Hello world.";'`
    Then STDOUT should contain:
      """
      Hello world.
      """

  Scenario: WP Cron is disabled by default
    Given a WP install
    And the wp-config.php file should contain:
      """
      if ( defined( 'DISABLE_WP_CRON' ) === false ) { define( 'DISABLE_WP_CRON', true ); }
      """
    And a test_cron.php file:
      """
      <?php
      $cron_disabled = defined( 'DISABLE_WP_CRON' ) ? DISABLE_WP_CRON : false;
      echo 'DISABLE_WP_CRON is: ' . ( $cron_disabled ? 'true' : 'false' );
      """

    When I run `wp eval-file test_cron.php`
    Then STDOUT should be:
      """
      DISABLE_WP_CRON is: true
      """

  @require-sqlite
  Scenario: Uses SQLite
    Given a WP install
    When I run `wp eval 'echo DB_ENGINE;'`
    Then STDOUT should contain:
      """
      sqlite
      """

  Scenario: Leave files a scenario created before installing out of the installation cache
    Given an empty directory
    And a scenario-files/wp-cli.yml file:
      """
      user: admin
      """
    And a WP installation in 'scenario-files/'
    Then the scenario-files/wp-cli.yml file should exist

    When I run `php -r "rename('scenario-files', 'first');"`

    # Reuse the subdirectory to select the same installation cache.
    Given a WP installation in 'scenario-files/'
    Then the scenario-files/wp-config.php file should exist
    And the scenario-files/wp-cli.yml file should not exist

  @skip-windows
  Scenario: Leave what a scenario linked to before installing out of the installation cache
    Given an empty directory
    And a linked-files/wp-cli.yml file:
      """
      user: admin
      """
    When I run `php -r "mkdir('scenario-links'); symlink(getcwd() . '/linked-files', 'scenario-links/linked');"`

    Given a WP installation in 'scenario-links'
    Then the scenario-links/linked/wp-cli.yml file should exist

    When I run `php -r "rename('scenario-links', 'first');"`

    # Reuse the subdirectory to select the same installation cache.
    Given a WP installation in 'scenario-links'
    Then the scenario-links/wp-config.php file should exist
    And the scenario-links/linked directory should not exist

  @require-sqlite
  Scenario: Restore independent SQLite databases from the installation cache
    Given a WP installation in 'cached'
    When I run `wp eval 'echo substr( defined( "DB_PATH" ) ? DB_PATH : FQDB, strlen( ABSPATH ) );'` from 'cached'
    Then save STDOUT as {DATABASE_PATH}

    When I run `php -r "rename('cached', 'first');"`
    And I run `wp eval 'update_option( "blogname", "First installation" );'` from 'first'

    # Reuse the subdirectory to select the same installation cache.
    Given a WP installation in 'cached'
    Then the cached/{DATABASE_PATH} file should exist
    When I run `wp eval 'echo get_option( "blogname" );'` from 'cached'
    Then STDOUT should be:
      """
      WP CLI Site
      """

    When I run `php -r "rename('cached', 'second');"`
    And I run `wp eval 'update_option( "blogname", "Second installation" );'` from 'second'

    Given a WP installation in 'cached'
    Then the cached/{DATABASE_PATH} file should exist
    When I run `wp eval 'echo get_option( "blogname" );'` from 'cached'
    Then STDOUT should be:
      """
      WP CLI Site
      """

    When I run `wp eval 'echo get_option( "blogname" );'` from 'first'
    Then STDOUT should be:
      """
      First installation
      """
    When I run `wp eval 'echo get_option( "blogname" );'` from 'second'
    Then STDOUT should be:
      """
      Second installation
      """

  @require-mysql
  Scenario: Uses MySQL
    Given a WP install
    When I run `wp eval 'var_export( defined("DB_ENGINE") );'`
    Then STDOUT should be:
      """
      false
      """

  @require-object-cache
  Scenario: Uses Object Cache
    Given a WP install
    When I run `wp eval 'var_export( wp_using_ext_object_cache() );'`
    Then STDOUT should be:
      """
      true
      """

  @require-object-cache
  Scenario: Object cache works with a custom wp-config.php without salts
    Given a WP install
    And a wp-config.php file:
      """
      <?php
      define( 'DB_NAME', '{DB_NAME}' );
      define( 'DB_USER', '{DB_USER}' );
      define( 'DB_PASSWORD', '{DB_PASSWORD}' );
      define( 'DB_HOST', '{DB_HOST}' );
      define( 'DB_CHARSET', 'utf8' );
      define( 'DB_COLLATE', '' );
      $table_prefix = 'wp_';

      require_once ABSPATH . 'wp-settings.php';
      """

    When I run `wp eval 'var_export( [ defined( "AUTH_KEY" ), defined( "AUTH_SALT" ), defined( "WP_CACHE_KEY_SALT" ) ] );'`
    Then STDOUT should be:
      """
      array (
        0 => false,
        1 => false,
        2 => false,
      )
      """

    When I run `wp eval 'echo WP_SQLITE_OBJECT_CACHE_SALT;'`
    Then STDOUT should be:
      """
      wp-cli-tests
      """

    When I run `wp eval 'var_export( wp_using_ext_object_cache() );'`
    Then STDOUT should be:
      """
      true
      """

    When I run `wp eval 'wp_cache_set( "wp_cli_test_key", "wp_cli_test_value" ); echo wp_cache_get( "wp_cli_test_key" );'`
    Then STDOUT should be:
      """
      wp_cli_test_value
      """
    And STDERR should be empty

  @require-sqlite
  Scenario: Custom wp-content directory
    Given a WP install
    And a custom wp-content directory

    When I run `wp eval 'echo DB_ENGINE;'`
    Then STDOUT should contain:
      """
      sqlite
      """

  # Skipped on Windows because of curl getaddrinfo() errors.
  @require-sqlite @skip-windows
  Scenario: Composer installation
    Given a WP install with Composer

    When I run `wp eval 'echo DB_ENGINE;'`
    Then STDOUT should contain:
      """
      sqlite
      """

  Scenario: WP installation with specific version
    Given a WP 6.4.2 installation

    When I run `wp core version`
    Then STDOUT should be:
      """
      6.4.2
      """

  Scenario: WP installation in subdirectory with specific version
    Given a WP 6.3.1 installation in 'wordpress'

    When I run `wp core version --path=wordpress`
    Then STDOUT should be:
      """
      6.3.1
      """

  @skip-mysql
  Scenario: Skip on MySQL databases
    Given a WP install

    When I run `wp eval 'echo "This should only run on MariaDB or SQLite";'`
    Then STDOUT should contain:
      """
      This should only run on MariaDB or SQLite
      """

  @skip-mariadb
  Scenario: Skip on MariaDB databases
    Given a WP install

    When I run `wp eval 'echo "This should only run on MySQL or SQLite";'`
    Then STDOUT should contain:
      """
      This should only run on MySQL or SQLite
      """

  @skip-sqlite
  Scenario: Skip on SQLite databases
    Given a WP install

    When I run `wp eval 'echo "This should only run on MySQL or MariaDB";'`
    Then STDOUT should contain:
      """
      This should only run on MySQL or MariaDB
      """

  Scenario: Verify sys_get_temp_dir() in sub-process
    Given a WP install
    When I run `wp eval 'echo sys_get_temp_dir();'`
    Then STDOUT should not contain:
      """
      C:\Windows
      """


  @skip-windows
  Scenario: Run WP-CLI with a disabled function after it ran without
    Given an empty directory
    When I run `wp cli version`
    And I try `{INVOKE_WP_CLI_WITH_PHP_ARGS--ddisable_functions=ini_set} cli info`
    Then the return code should be 0
    And STDOUT should contain:
      """
      PHP binary
      """
