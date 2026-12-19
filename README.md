wp-cli/wp-cli-tests
===================

WP-CLI testing framework

[![Testing](https://github.com/wp-cli/wp-cli-tests/actions/workflows/testing.yml/badge.svg)](https://github.com/wp-cli/wp-cli-tests/actions/workflows/testing.yml) [![Code Coverage](https://codecov.io/gh/wp-cli/wp-cli-tests/branch/main/graph/badge.svg)](https://codecov.io/gh/wp-cli/wp-cli-tests/tree/main)

Quick links: [Using](#using) | [Contributing](#contributing) | [Support](#support)

## Using

To make use of the WP-CLI testing framework, you need to complete the following steps from within the package you want to add them to:

1. Add the testing framework as a development requirement:
    ```bash
    composer require --dev wp-cli/wp-cli-tests
    ```

2. Add the required test scripts to the `composer.json` file:
    ```json
    "scripts": {
        "behat": "run-behat-tests",
        "behat-rerun": "rerun-behat-tests",
        "lint": "run-linter-tests",
        "lint-gherkin": "run-gherkin-lint-tests",
        "phpcs": "run-phpcs-tests",
        "phpcbf": "run-phpcbf-cleanup",
        "phpstan": "run-phpstan-tests",
        "phpunit": "run-php-unit-tests",
        "prepare-tests": "install-package-tests",
        "test": [
            "@lint",
            "@lint-gherkin",
            "@phpcs",
            "@phpstan",
            "@phpunit",
            "@behat"
        ]
    }
    ```
    You can of course remove the ones you don't need.

3. Optionally add a modified process timeout to the `composer.json` file to make sure scripts can run until their work is completed:
    ```json
    "config": {
        "process-timeout": 1800
    },
    ```
    The timeout is expressed in seconds.

4. Optionally add a `behat.yml` file to the package root with the following content:
    ```yaml
    default:
      suites:
        default:
          contexts:
            - WP_CLI\Tests\Context\FeatureContext
          paths:
            - features
    ```
    This will make sure that the automated Behat system works across all platforms. This is needed on Windows.

5. Optionally add a `phpcs.xml.dist` file to the package root to enable code style and best practice checks using PHP_CodeSniffer.

    Example of a minimal custom ruleset based on the defaults set in the WP-CLI testing framework:
    ```xml
    <?xml version="1.0"?>
    <ruleset name="WP-CLI-PROJECT-NAME">
    <description>Custom ruleset for WP-CLI PROJECT NAME</description>

        <!-- What to scan. -->
        <file>.</file>

        <!-- Show progress. -->
        <arg value="p"/>

        <!-- Strip the filepaths down to the relevant bit. -->
        <arg name="basepath" value="./"/>

        <!-- Check up to 8 files simultaneously. -->
        <arg name="parallel" value="8"/>

        <!-- For help understanding the `testVersion` configuration setting:
             https://github.com/PHPCompatibility/PHPCompatibility#sniffing-your-code-for-compatibility-with-specific-php-versions -->
        <config name="testVersion" value="5.4-"/>

        <!-- Rules: Include the base ruleset for WP-CLI projects. -->
        <rule ref="WP_CLI_CS"/>

    </ruleset>
    ```

    All other [PHPCS configuration options](https://github.com/PHPCSStandards/PHP_CodeSniffer/wiki/Annotated-Ruleset) are, of course, available.
    The PHP snippets embedded in your feature files are checked along with the rest of the package. See [Checking the code style of the PHP blocks in feature files](#checking-the-code-style-of-the-php-blocks-in-feature-files) below.

6. Optionally add a `phpstan-feature-files.neon.dist` file to the package root to also run PHPStan over the PHP snippets embedded in your feature files. See [Analysing the PHP blocks in feature files](#analysing-the-php-blocks-in-feature-files) below.

7. Update your composer dependencies and regenerate your autoloader and binary folders:
    ```bash
    composer update
    ```

You are now ready to use the testing framework from within your package.

### Launching the tests

You can use the following commands to control the tests:

* `composer prepare-tests` - Set up the database that is needed for running the functional tests. This is only needed once.
* `composer test` - Run all test suites.
* `composer lint` - Run only the linting test suite.
* `composer lint-gherkin` - Run only the Gherkin linter over the feature files.
* `composer phpcs` - Run only the code sniffer test suite.
* `composer phpcbf` - Run only the code sniffer cleanup.
* `composer phpstan` - Run only the static analysis.
* `composer phpunit` - Run only the unit test suite.
* `composer behat` - Run only the functional test suite.

### Behat 3 and Behat 4

The testing framework works with both Behat 3 and Behat 4. Composer installs Behat 4 on PHP 8.2 and
later, and Behat 3 on older PHP versions, and a package that only uses the steps of the framework
does not need to change anything for either.

Behat 4 dropped a few things that the framework bridges, within limits:

* Behat 4 only reads its configuration from a `behat.php` (or `behat.dist.php`) file. For a package
  that only has a `behat.yml`, `composer behat` hands the `default` profile of that file to Behat 4
  through the `BEHAT_PARAMS` environment variable, with anything that variable already holds
  merged over it. Other profiles and `imports` are not carried over; a package that needs those
  adds a `behat.php` next to its `behat.yml`, or names a configuration file with `--config`.
* Behat 4 only reads step definitions and hooks from attributes (`#[Given( '...' )]`), not from
  annotations (`@Given ...`) anymore. This matters to packages with a context class of their own.
  Behat 3 reads attributes as well, but only on PHP 8, and it defines a step twice, which is an
  error, when a method has both. A context that has to run on PHP 7 too can do what
  `WP_CLI\Tests\Context\FeatureContext` does: declare everything with attributes, and repeat the
  declarations as annotations on an interface that the context only implements on PHP 7. Behat
  3.15, the last release for PHP 8.0, has no attributes for the `BeforeSuite` and `AfterSuite`
  hooks yet. There the context implements a second interface instead, which only carries the
  annotations of those two hooks; implementing the full one would define every step twice.
* A class extending `WP_CLI\Tests\Context\FeatureContext` that overrides one of its steps or hooks
  keeps the definition without repeating the attribute, except with Behat 3.15 to 3.17 on PHP 8,
  which do not look at the method that is overridden. In practice that is PHP 8.0.
* Behat 4 fails a step whose regular expression captures more values than its method has
  parameters, where Behat 3 dropped the extra ones. Use non-capturing groups (`(?:...)`) for those.

To keep a package on Behat 3 for the time being, require it explicitly:

```bash
composer require --dev behat/behat:^3.15
```

### Analysing the PHP blocks in feature files

Feature files embed PHP snippets in docstrings, which none of the static analysis tools normally
look at:

```gherkin
Given a wp-content/mu-plugins/test-harness.php file:
  """
  <?php
  WP_CLI::add_command( 'test-harness', 'Test_Harness' );
  """
```

Adding a `phpstan-feature-files.neon.dist` file to the package root makes `composer phpstan` analyse
those snippets as well. The blocks are extracted into standalone PHP files that are padded so their
line numbers match the feature file, which is what allows errors to be reported against the feature
file itself:

```text
 features/command.feature
  438    Parameter #1 $message of static method WP_CLI::log() expects string, int<0, max> given.
         🪪  argument.type
```

The defaults in `phpstan/feature-files.neon` are applied first, so the file only needs to hold what
it wants to change. An empty file is enough to run with the defaults, and a level of its own looks
like this:

```neon
parameters:
	level: 4
```

Do note that snippets in feature files are fixtures, not production code, and that they run inside a
WordPress installation the analysis knows nothing about. Expect to have to ignore errors that are
not actually wrong, such as functions a scenario deliberately leaves undefined.

An ignore matches against the extracted file rather than the feature file it came from. Those files
are named `<feature file>_L<first line>_E<last line>.php`, with the feature file relative to the
`features` directory, so ignoring an error for a whole feature file takes a pattern:

```neon
parameters:
	ignoreErrors:
		-
			identifier: function.notFound
			path: */shutdown-handler.feature_L*.php
```

Since the blocks are analysed in more than one run (see below), an ignore that no run matches is not
reported. A pattern that matches nothing at all therefore goes unnoticed, so it is worth checking
that the error it targets is really gone.

Two kinds of blocks are left out of the analysis, and are listed at the end of the run:

* Blocks that are not standalone PHP, such as snippets holding a placeholder that Behat substitutes
  (`get_the_title( {POST_ID} )`) or code that is deliberately broken to test error handling. PHPStan
  stops analysing altogether when a single file fails to parse, so these have to be skipped.
* Docstrings that neither belong to a step creating a `.php` file nor open with `<?php`, since those
  are not necessarily PHP at all. The second rule covers PHP files that are not named `*.php`, such
  as the `.maintenance` file of a WordPress installation.

Blocks that declare the same class or function as another block are analysed separately from each
other, so that PHPStan does not resolve a name to the wrong block's declaration.

### Checking the code style of the PHP blocks in feature files

`composer phpcs` also checks the PHP snippets that feature files embed in docstrings, and
`composer phpcbf` fixes them in place. No configuration is needed, and like the analysis above the
blocks are padded so that findings are reported against the feature file itself:

```text
FILE: features/command.feature
----------------------------------------------------------------------
FOUND 1 ERROR AFFECTING 1 LINE
----------------------------------------------------------------------
 438 | ERROR | [x] Expected 1 space after IF keyword; 0 found
----------------------------------------------------------------------
```

Only a docstring belonging to a step that creates a `.php` file is checked:

```gherkin
Given a wp-content/mu-plugins/test-harness.php file:
  """
  <?php
  WP_CLI::add_command( 'test-harness', 'Test_Harness' );
  """
```

Unlike the analysis above, a docstring that merely opens with `<?php` does not count. Those are
routinely an expectation about the contents of a file rather than a file, and reformatting one would
make it stop matching what it is checked against.

Feature files indent with spaces, so the sniffs that would indent a block with tabs are turned around
for this run: a block is checked, and fixed, as the space-indented code it is, and a tab that does
find its way into one is reported and fixed like any other violation. Trailing whitespace is reported
too, as the fixer leaves some behind wherever it breaks a line.

All of this is the `WP_CLI_CS_Feature_Files` ruleset, which is `WP_CLI_CS` with the sniffs that
indent turned around, and with the sniffs that look at a block as if it were a file of its own left
out, along with those that ask of a fixture what is only worth asking of production code. The check
and the fixer both use it, so that the two cannot disagree over which sniff applies to a block. A
package replaces it wholesale by adding a `phpcs-feature-files.xml` (or
`phpcs-feature-files.xml.dist`) ruleset to its root:

```xml
<?xml version="1.0"?>
<ruleset name="WP-CLI-PROJECT-NAME-feature-files">
    <arg name="warning-severity" value="0"/>

    <rule ref="WP_CLI_CS_Feature_Files">
        <exclude name="Generic.Files.InlineHTML"/>
        <exclude name="Squiz.Commenting.FileComment"/>
    </rule>
</ruleset>
```

Starting from `WP_CLI_CS_Feature_Files`, as above, keeps the defaults and adds to them. Starting
from `WP_CLI_CS` instead gives up all of them, including the space indentation, and leaves the
package to say for itself what a padded block cannot satisfy.

The blocks are left alone when a run is narrowed down to a path, as in `composer phpcs -- src/`,
since such an argument is about the files of the package itself.

### Controlling what to test

To send one or more arguments to one of the test tools, prepend the argument(s) with a double dash. As an example, here's how to run the functional tests for a specific feature file only:
```bash
composer behat -- features/cli-info.feature
```

Prepending with the double dash is needed because the arguments would otherwise be sent to Composer itself, not the tool that Composer executes.

The same mechanism works for narrowing a run down further, or for bailing out early:
```bash
# A single scenario, identified by the line it starts on.
composer behat -- features/cli-info.feature:12

# Every scenario carrying a given tag.
composer behat -- --tags=@require-wp-5.0

# Stop at the first failing scenario instead of running the whole suite.
composer behat -- --stop-on-failure

# Re-run only the scenarios that failed the last time.
composer behat-rerun
```

### Running scenarios in parallel

Set `WP_CLI_TEST_PARALLEL` to a number of workers to spread the scenarios over that many Behat processes:
```bash
WP_CLI_TEST_PARALLEL=4 composer behat
```

Every worker but the first gets its own temporary directory, and with it its own home directory, caches and run directories, as well as its own test database, named after the test database with a numeric suffix (`wp_cli_test_1`, `wp_cli_test_2`, ...). Run `composer prepare-tests` once to allow the test user to create these databases. Without that permission, the scenarios are run one after the other, as they are when collecting code coverage or when selecting scenarios by path or name.

Scenarios that rely on resources shared across the system, such as a fixed port or a fixed path in the system's temporary directory, are all run by the first worker, one after the other. `composer behat-rerun` re-runs exactly the scenarios that failed in the last parallel run.

Set `WP_CLI_TEST_DOCKER` to run the scenarios in throwaway Docker containers instead, every worker in its own:
```bash
WP_CLI_TEST_DOCKER=auto WP_CLI_TEST_PARALLEL=4 composer behat
```

| `WP_CLI_TEST_DOCKER`                | Effect                                                                                           |
|-------------------------------------|--------------------------------------------------------------------------------------------------|
| not set (default), `0`, `no`, `off` | The scenarios run without Docker.                                                                |
| `auto`                              | The scenarios run in containers where possible, and without Docker otherwise, which is reported. |
| `1`, `yes`, `on`                    | The scenarios run in containers, and the run fails where that is not possible.                   |

Docker is not used on Windows, when collecting code coverage, when step debugging, when Docker is not available, when the image cannot be built or when the database server cannot be identified.

With `WP_CLI_TEST_DOCKER=auto`, Docker is also skipped when the total expected cost of the scenarios to run is below `1200`, since container setup overhead outweighs what containers save for small suites. In that case the runner reports why and falls back to parallel workers on the host (or serial execution when worker databases cannot be created). Set `WP_CLI_TEST_DOCKER_MIN_COST` to override the threshold, or to `0` to disable it. Explicit Docker runs (`WP_CLI_TEST_DOCKER=1`), runs targeting another PHP version via `WP_CLI_TEST_DOCKER_PHP`, and runs requesting a specific database image via `WP_CLI_TEST_DOCKER_DB` never skip Docker for suite size.

Each worker gets its own network, temporary directory and database server, of the same type and version as the one configured through the `WP_CLI_TEST_DB*` variables (or set the image through `WP_CLI_TEST_DOCKER_DB`, e.g. `mysql:8.0`, so that the host needs neither a database server nor a client). Nothing is shared between workers, so they can run any scenario. The database servers keep their data in memory. Scenarios selected by path or name run in a single container.

The containers are removed when the run ends, also when it is stopped with Ctrl+C or a termination signal (with the `pcntl` extension). Containers of a run that was killed outright are removed by the next run on the same host, which only removes those whose run is no longer going.

The containers run the same PHP version as the host, unless `WP_CLI_TEST_DOCKER_PHP` sets another one:
```bash
WP_CLI_TEST_DOCKER=1 WP_CLI_TEST_DOCKER_PHP=7.4 WP_CLI_TEST_PARALLEL=4 composer behat
```

The project's Composer dependencies are then installed for that PHP version in a separate directory, the way CI installs them without a lock file, and refreshed once a day. Dependencies that are linked to local checkouts, as in `wp-cli/wp-cli-dev`, come from their published versions in that case, which is reported.

Worker images are pulled from `ghcr.io/wp-cli/wp-cli-tests-php` (tagged with the PHP version and a hash of `utils/docker/`) when available, and built locally otherwise. Set `WP_CLI_TEST_DOCKER_IMAGE_PREFIX` to use a different image repository, or to an empty string to always build locally.

### Linting the feature files

`composer lint-gherkin` checks `features/` with
[gherkin-lint-plus](https://www.npmjs.com/package/gherkin-lint-plus), against the
`.gherkin-lintrc` ruleset shipped with this package. A project that needs
different rules can override it by committing its own `.gherkin-lintrc`.

The linter is a Node package, so it is run through `npx` and needs Node.js 20 or
later. Where `npx` is not available the check reports that it is skipping, rather
than failing a suite that is otherwise entirely PHP. Its version is pinned in
this package's `package.json`, which exists only to hold that pin.

### Controlling the amount of output

Two environment variables make the test tools less chatty. Both are unset by default, which leaves the output exactly as it has always been.

* `NO_COLOR` (the [no-color.org](https://no-color.org/) convention) turns off the ANSI color codes in the output of every runner. Set this when capturing output to a file or a pipe, where the escape sequences are noise.
* `WP_CLI_TEST_QUIET` switches the reporters to their most compact form: PHP_CodeSniffer reports one `file:line:col` line per violation with no progress ticker, PHPStan reports one `file:line:message` line per error with no progress bar and no result table. This covers the analysis of the PHP files themselves; the checks over the PHP blocks embedded in feature files keep their own reports, which are rewritten to point back at the feature file a block came from. Behat's own output is already minimal, so it is unaffected.

`NO_COLOR` also covers the Gherkin linter, which colors its report unconditionally and has no plain output format of its own.

```bash
NO_COLOR=1 WP_CLI_TEST_QUIET=1 composer phpstan
```

This is worth setting permanently in environments that read the output back rather than display it, such as an AI coding agent's shell:

```bash
export NO_COLOR=1
export WP_CLI_TEST_QUIET=1
```

### Controlling the test environment

#### Caching for PHPStan and PHPCS

`composer phpstan` and `composer phpcs` store extracted feature-file blocks and tool caches in package-scoped locations under the system temp directory so repeated runs reuse prior results. Passing `--no-cache` or `--cache[=<file>]` to `composer phpcs` overrides its default cache file. Set `WP_CLI_TEST_NO_CACHE=1` to disable persistent runner caching for both `composer phpcs` and `composer phpstan`.

#### WordPress Version

You can run the tests against a specific version of WordPress by setting the `WP_VERSION` environment variable.

This variable understands any numeric version, as well as the special terms `latest` and `trunk`.

Note: This only applies to the Behat functional tests. All other tests never load WordPress.

Here's how to run your tests against the latest trunk version of WordPress:
```bash
WP_VERSION=trunk composer behat
```

Resolving `latest`, or a `X.Y` version without a patch number, needs the
WordPress versions data, which is fetched once and cached in the system temp
directory for a day. Repeated runs do not repeat the request, and a run without
connectivity falls back to the last known copy.
`WP_CLI_TEST_WP_VERSION_CACHE_TTL` sets the lifetime of that cache in seconds;
`0` fetches it every time.

#### WordPress Archive

Instead of downloading WordPress from WordPress.org, you can run the tests against an arbitrary
WordPress ZIP archive by setting the `WP_CLI_TEST_CORE_ZIP` environment variable. It accepts either
a path to a local archive or an HTTP(S) URL.

This is useful to test against a WordPress build that has not been released, such as the ZIP file
produced by the WordPress core build process.

```bash
WP_CLI_TEST_CORE_ZIP=~/Downloads/wordpress.zip composer behat
```

The archive may contain WordPress at its root, or wrapped in a single folder — both `wordpress/`
(as used by WordPress.org releases) and `build/` (as used by some WordPress core build artifacts)
work. Archives are extracted once and then cached, keyed by their contents.

`WP_VERSION` still determines which version-specific tags (`@require-wp-6.4`, `@less-than-wp-6.4`)
are filtered out, since the version of a development build cannot be compared meaningfully. It
defaults to `trunk` when an archive is set, which runs every scenario. Set it explicitly when the
archive holds a specific release:

```bash
WP_VERSION=6.4.2 WP_CLI_TEST_CORE_ZIP=~/Downloads/wordpress-6.4.2.zip composer behat
```

Note that steps requesting an explicit version, such as `Given a WP 6.4.2 installation`, keep
downloading that version from WordPress.org and ignore the archive.

#### Environment-specific scenarios

Some scenarios can only run in certain environments. Tagging them makes the test framework
filter them out everywhere else, rather than having them fail for reasons unrelated to what
they test.

* `@require-wp-stable` — the scenario needs a version of WordPress that WordPress.org knows
  about, such as one verifying an installation against the published checksums. It is
  skipped when `WP_CLI_TEST_CORE_ZIP` is set, and when `WP_VERSION` is `trunk` or `nightly`.
* `@require-mysql-socket` — the scenario connects to the database through a socket. It is
  skipped when there is none, which is the case when the database server runs in a
  container and is only reachable over TCP. Set `WP_CLI_TEST_DBSOCKET` to point at the
  socket if it lives somewhere unusual.
* `@require-bin-<name>` — the scenario runs a command that is not always installed, such as
  `@require-bin-svn` or `@require-bin-ex` for one using `ex` as its editor. It is skipped
  where the command is not available. `@require-composer` does the same for Composer.
* `@require-extension-<name>` — the scenario needs a PHP extension, such as
  `@require-extension-imagick`. It is skipped where the extension is not loaded.
* `@require-download` — the scenario downloads files from WordPress.org. It is skipped where
  WordPress.org cannot be reached.

Requirement tags the test framework does not know are reported with a warning, as they would
not filter anything. When a command fails because a command it runs does not exist, the
failure names the tag to add, and `composer lint-gherkin` lists the scenarios that run
commands which are not always installed without declaring them.

Before the scenarios run, the scenarios that are left out are listed together with the reason,
separating the ones the environment cannot run, such as those needing a PHP extension that is
not loaded, from the ones that are not part of the configuration being tested, such as those
for another database or WordPress version. On GitHub Actions, the list is also added to the
job summary.

Set `WP_CLI_TEST_STRICT_REQUIREMENTS` where the environment is expected to provide everything
the scenarios need, such as on CI. The run then stops before any scenario starts when some of
them cannot run in the environment, or when the database cannot be reached, instead of leaving
those scenarios out or falling back to SQLite.

#### WP-CLI Binary

You can run the tests against a specific WP-CLI binary, instead of using the one that has been built in your project's `vendor/bin` folder.

This can be useful to run your tests against a specific Phar version of WP_CLI.

To do this, you can set the `WP_CLI_BIN_DIR` environment variable to point to a folder that contains an executable `wp` binary. Note: the binary has to be named `wp` to be properly recognized.

As an example, here's how to run your tests against a specific Phar version you've downloaded.
```bash
# Prepare the binary you've downloaded into the ~/wp-cli folder first.
mv ~/wp-cli/wp-cli-1.2.0.phar ~/wp-cli/wp
chmod +x ~/wp-cli/wp

WP_CLI_BIN_DIR=~/wp-cli composer behat
```

#### Project configuration trust

WP-CLI asks for confirmation before acting on directives that can run code or redirect a command, such as `require`, `exec`, `env`, `ssh-args` or SSH aliases, when they come from a project-level `wp-cli.yml` file. Test fixtures create such files all the time and a test run cannot answer an interactive prompt, so the Behat context passes `WP_CLI_TRUST_PROJECT_CONFIG=1` to every command it runs.

Set the `WP_CLI_TRUST_PROJECT_CONFIG` environment variable yourself to override that default for the whole run. Individual scenarios can override it per command:

```gherkin
When I try `WP_CLI_TRUST_PROJECT_CONFIG=false wp cli version`
```

#### Xdebug Step Debugging

Set `WP_CLI_TEST_XDEBUG` to step debug the WP-CLI and WordPress code that the scenarios run, with Xdebug 3:

```bash
WP_CLI_TEST_XDEBUG=true composer behat -- features/cli-info.feature:12
```

Every WP-CLI process launched by the tests then starts a debugging session, which your IDE needs to listen for. The test runner itself is not debugged; set `XDEBUG_MODE` and `XDEBUG_SESSION` for that.

The launched processes get the following environment variables:

* `XDEBUG_MODE`: `debug`, added to the modes set through `XDEBUG_MODE` or `xdebug.mode`, and to `coverage` when collecting code coverage.
* `XDEBUG_SESSION=1`, unless `XDEBUG_SESSION` is set already.
* `XDEBUG_CONFIG`: `log_level=0`, added to the settings in `XDEBUG_CONFIG` unless they set a log level, so that Xdebug does not print warnings into the output the scenarios check when no IDE is listening.

As every process connects to the debugger, run a single scenario or feature file rather than the whole suite, and without parallel workers. Docker is not used when step debugging.

### Setting up the tests in Travis CI

Basic rules for setting up the test framework with Travis CI:

* `composer prepare-tests` needs to be called once per environment.
* `linting and sniffing` is a static analysis, so it shouldn't depend on any specific environment. You should do this only once, as a separate stage, instead of per environment.
* `composer behat || composer behat-rerun` causes the Behat tests to run in their entirety first, and in case their were failed scenarios, a second run is done with only the failed scenarios. This usually gets around intermittent issues like timeouts or similar.

Here's a basic setup of how you can configure Travis CI to work with the test framework (extract):
```yml
install:
  - composer install
  - composer prepare-tests

script:
  - composer phpunit
  - composer behat || composer behat-rerun

jobs:
  include:
    - stage: sniff
      script:
        - composer lint
        - composer phpcs
      env: BUILD=sniff
    - stage: test
      php: 7.2
      env: WP_VERSION=latest
    - stage: test
      php: 7.2
      env: WP_VERSION=3.7.11
    - stage: test
      php: 7.2
      env: WP_VERSION=trunk
```

#### WP-CLI version

You can point the tests to a specific version of WP-CLI through the `WP_CLI_BIN_DIR` constant:
```bash
WP_CLI_BIN_DIR=~/my-custom-wp-cli/bin composer behat
```

#### WordPress version

If you want to run the feature tests against a specific WordPress version, you can use the `WP_VERSION` constant:
```bash
WP_VERSION=4.2 composer behat
```

The `WP_VERSION` constant also understands the `latest` and `trunk` as valid version targets.

#### The database credentials

By default, the tests are run in a database named `wp_cli_test` with the user also named `wp_cli_test` with password `password1`.
This should be set up via the `composer prepare-tests` command.

The following environment variables can be set to override the default database credentials.

  - `WP_CLI_TEST_DBHOST` is the host to use and can include a port, i.e "127.0.0.1:33060" (defaults to "localhost")
  - `WP_CLI_TEST_DBROOTUSER` is the user that has permission to administer databases and users (defaults to "root").
  - `WP_CLI_TEST_DBROOTPASS` is the password to use for the above user (defaults to an empty password).
  - `WP_CLI_TEST_DBNAME` is the database that the tests run under (defaults to "wp_cli_test").
  - `WP_CLI_TEST_DBUSER` is the user that the tests run under (defaults to "wp_cli_test").
  - `WP_CLI_TEST_DBPASS` is the password to use for the above user (defaults to "password1").
  - `WP_CLI_TEST_DBTYPE` is the database engine type to use, i.e. "sqlite" for running tests on SQLite instead of MySQL (defaults to "mysql").
  - `WP_CLI_TEST_OBJECT_CACHE` is the persistent object cache backend to use. Only supports "sqlite".

Environment variables can be set for the whole session via the following syntax: `export WP_CLI_TEST_DBNAME=custom_db`.

They can also be set for a single execution by prepending them before the Behat command: `WP_CLI_TEST_DBNAME=custom_db composer behat`.

## Contributing

We appreciate you taking the initiative to contribute to this project.

Contributing isn’t limited to just code. We encourage you to contribute in the way that best fits your abilities, by writing tutorials, giving a demo at your local meetup, helping other users with their support questions, or revising our documentation.

For a more thorough introduction, [check out WP-CLI's guide to contributing](https://make.wordpress.org/cli/handbook/contributing/). This package follows those policy and guidelines.

### Reporting a bug

Think you’ve found a bug? We’d love for you to help us get it fixed.

Before you create a new issue, you should [search existing issues](https://github.com/wp-cli/wp-cli-tests/issues?q=label%3Abug%20) to see if there’s an existing resolution to it, or if it’s already been fixed in a newer version.

Once you’ve done a bit of searching and discovered there isn’t an open or fixed issue for your bug, please [create a new issue](https://github.com/wp-cli/wp-cli-tests/issues/new). Include as much detail as you can, and clear steps to reproduce if possible. For more guidance, [review our bug report documentation](https://make.wordpress.org/cli/handbook/bug-reports/).

### Creating a pull request

Want to contribute a new feature? Please first [open a new issue](https://github.com/wp-cli/wp-cli-tests/issues/new) to discuss whether the feature is a good fit for the project.

Once you've decided to commit the time to seeing your pull request through, [please follow our guidelines for creating a pull request](https://make.wordpress.org/cli/handbook/pull-requests/) to make sure it's a pleasant experience. See "[Setting up](https://make.wordpress.org/cli/handbook/pull-requests/#setting-up)" for details specific to working on this package locally.

### License

This project is licensed under the MIT License. See the [LICENSE](LICENSE) file for details.

## Support

GitHub issues aren't for general support questions. For support resources and next steps, see the WP-CLI Support page: https://make.wordpress.org/cli/handbook/support/


