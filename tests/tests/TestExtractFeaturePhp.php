<?php

namespace WP_CLI\Tests\Tests;

class TestExtractFeaturePhp extends FeatureFilesTestCase {

	/**
	 * @return string Name of the script.
	 */
	protected function get_script_name(): string {
		return 'extract-feature-php.php';
	}

	/**
	 * The script needs nothing beyond the PHP core, so `php.ini` is left out of
	 * the run to keep the environment it is exercised in predictable.
	 *
	 * @return string[] Flags to pass to the PHP binary.
	 */
	protected function get_php_flags(): array {
		return array( '-n' );
	}

	public function test_extracts_block_with_opening_tag(): void {
		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( array( 'example.feature_L5_E8_HASPHP.php' ), $this->get_extracted_files() );

		// The block is padded with one empty line per preceding line of the
		// feature file, so that reported line numbers keep matching.
		$this->assertSame(
			"\n\n\n\n\n<?php\n\$foo = 'bar';\n",
			$this->get_extracted_contents( 'example.feature_L5_E8_HASPHP.php' )
		);
	}

	public function test_extracts_block_without_opening_tag(): void {
		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( array( 'example.feature_L5_E7_NOPHP.php' ), $this->get_extracted_files() );

		// The added opening tag takes the place of the docstring delimiter, so
		// that it is not overwritten by the first line of code.
		$this->assertSame(
			"\n\n\n\n<?php\n\$foo = 'bar';\n",
			$this->get_extracted_contents( 'example.feature_L5_E7_NOPHP.php' )
		);
	}

	public function test_extracts_multiple_blocks_from_one_feature_file(): void {
		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "\n"
			. "  Scenario: Two PHP blocks\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
			. "    And a second.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$baz = 'qux';\n"
			. "      \"\"\"\n"
		);

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame(
			array(
				'example.feature_L10_E13_HASPHP.php',
				'example.feature_L5_E8_HASPHP.php',
			),
			$this->get_extracted_files()
		);
		$this->assertSame(
			"\n\n\n\n\n<?php\n\$foo = 'bar';\n",
			$this->get_extracted_contents( 'example.feature_L5_E8_HASPHP.php' )
		);
		$this->assertSame(
			"\n\n\n\n\n\n\n\n\n\n<?php\n\$baz = 'qux';\n",
			$this->get_extracted_contents( 'example.feature_L10_E13_HASPHP.php' )
		);
	}

	public function test_extracts_from_nested_directories(): void {
		$this->create_feature_file(
			'sub/nested.feature',
			"Feature: Nested\n"
			. "\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( array( 'sub/nested.feature_L5_E8_HASPHP.php' ), $this->get_extracted_files() );
	}

	public function test_extraction_preserves_relative_indentation_and_empty_lines(): void {
		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "\n"
			. "      if ( true ) {\n"
			. "      \t\$foo = 'bar';\n"
			. "      }\n"
			. "      \"\"\"\n"
		);

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame(
			"\n\n\n\n<?php\n\nif ( true ) {\n\t\$foo = 'bar';\n}\n",
			$this->get_extracted_contents( 'example.feature_L4_E10_HASPHP.php' )
		);
	}

	public function test_extraction_skips_docstrings_that_are_not_php_files(): void {
		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: An expectation about a file\n"
			. "    Then the wp-config.php file should contain:\n"
			. "      \"\"\"\n"
			. "      if ( defined( 'X' ) === false ) { define( 'X', true ); }\n"
			. "      \"\"\"\n"
		);

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( array(), $this->get_extracted_files() );
	}

	public function test_extraction_keeps_empty_lines_before_the_opening_tag(): void {
		$contents = "Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame(
			"\n\n\n\n\n<?php\n\$foo = 'bar';\n",
			$this->get_extracted_contents( 'example.feature_L4_E8_HASPHP.php' )
		);

		$result = $this->run_script( array( 'update', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );
	}

	public function test_extraction_keeps_unrelated_files_in_target_directory(): void {
		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		mkdir( $this->target_dir );
		file_put_contents( $this->target_dir . '/keep-me.txt', 'important' );
		file_put_contents( $this->target_dir . '/stale.feature_L1_E2_HASPHP.php', '<?php' );

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertFileExists( $this->target_dir . '/keep-me.txt' );
		$this->assertSame( 'important', file_get_contents( $this->target_dir . '/keep-me.txt' ) );
		$this->assertFileDoesNotExist( $this->target_dir . '/stale.feature_L1_E2_HASPHP.php' );
	}

	public function test_extraction_refuses_to_use_the_source_directory_as_target(): void {
		$contents = "Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$result = $this->run_script( array( 'extract', 'features', 'features' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertFileExists( $feature_file );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );
	}

	public function test_extraction_refuses_to_use_the_current_directory_as_target(): void {
		$contents = "Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$result = $this->run_script( array( 'extract', 'features', '.' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertDirectoryExists( $this->features_dir );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );

		$extracted_files = array();
		$iterator        = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $this->temp_dir, \FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $file ) {
			/** @var \SplFileInfo $file */
			if ( $file->isFile() && 'php' === $file->getExtension() ) {
				$extracted_files[] = $file->getPathname();
			}
		}
		$this->assertSame( array(), $extracted_files );
	}

	public function test_extraction_reports_unterminated_docstring(): void {
		$this->create_feature_file(
			'unterminated.feature',
			"Feature: Unterminated\n"
			. "  Scenario: Unterminated docstring\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
		);

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertStringContainsString( 'Unterminated docstring', $result['output'] );
		$this->assertSame( array(), $this->get_extracted_files() );
	}

	public function test_directories_are_not_mistaken_for_an_action(): void {
		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$result = $this->run_script( array( 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( array( 'example.feature_L4_E7_HASPHP.php' ), $this->get_extracted_files() );
	}

	public function test_missing_arguments_are_reported(): void {
		$result = $this->run_script( array( 'extract' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertStringContainsString( 'Usage:', $result['output'] );
	}

	public function test_update_syncs_fixes_back_into_the_feature_file(): void {
		$feature_file = $this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo='bar';\n"
			. "      \"\"\"\n"
		);

		$this->run_script( array( 'extract', 'features', 'extracted' ) );

		$extracted = $this->target_dir . '/example.feature_L4_E7_HASPHP.php';
		file_put_contents( $extracted, "\n\n\n\n<?php\n\$foo = 'bar';\n\$baz = 'qux';\n" );

		$result = $this->run_script( array( 'update', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame(
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \$baz = 'qux';\n"
			. "      \"\"\"\n",
			file_get_contents( $feature_file )
		);
	}

	public function test_update_does_not_add_the_generated_opening_tag(): void {
		$feature_file = $this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      \$foo='bar';\n"
			. "      \"\"\"\n"
		);

		$this->run_script( array( 'extract', 'features', 'extracted' ) );

		$extracted = $this->target_dir . '/example.feature_L4_E6_NOPHP.php';
		file_put_contents( $extracted, "\n\n\n<?php\n\$foo = 'bar';\n" );

		$result = $this->run_script( array( 'update', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame(
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n",
			file_get_contents( $feature_file )
		);
	}

	public function test_update_without_changes_leaves_the_feature_file_untouched(): void {
		// Includes a block starting and ending with an empty line, nested
		// directories, and code that is indented relative to the block.
		$contents = "Feature: Example\n"
			. "\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "\n"
			. "      <?php\n"
			. "      if ( true ) {\n"
			. "      \t\$foo = 'bar';\n"
			. "      }\n"
			. "\n"
			. "      \"\"\"\n"
			. "    And a second.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$baz = 'qux';\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'sub/example.feature', $contents );

		$this->run_script( array( 'extract', 'features', 'extracted' ) );
		$result = $this->run_script( array( 'update', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );
	}

	public function test_update_reports_unexpected_content_without_changing_the_feature_file(): void {
		$contents = "Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$this->run_script( array( 'extract', 'features', 'extracted' ) );

		// Shift the whole block, so the padding no longer lines up.
		$extracted = $this->target_dir . '/example.feature_L4_E7_HASPHP.php';
		file_put_contents( $extracted, "\$shifted = true;\n" . (string) file_get_contents( $extracted ) );

		$result = $this->run_script( array( 'update', 'features', 'extracted' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );
	}

	public function test_update_reports_missing_feature_file(): void {
		$feature_file = $this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$this->run_script( array( 'extract', 'features', 'extracted' ) );

		unlink( $feature_file );

		$result = $this->run_script( array( 'update', 'features', 'extracted' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertStringContainsString( 'does not exist', $result['output'] );
	}

	public function test_update_skips_block_when_source_coordinates_mismatch(): void {
		$contents = "Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$this->run_script( array( 'extract', 'features', 'extracted' ) );

		// Modify the feature file so the step preceding the docstring no longer creates a PHP file.
		$modified_contents = str_replace( 'Given a test.php file:', 'Given a non-php step:', $contents );
		file_put_contents( $feature_file, $modified_contents );

		$result = $this->run_script( array( 'update', 'features', 'extracted' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertStringContainsString( 'is no longer the one that was checked', $result['output'] );
		$this->assertSame( $modified_contents, file_get_contents( $feature_file ) );
	}

	public function test_extraction_skips_php_docstrings_that_do_not_belong_to_a_php_file_step(): void {
		// The block opens with `<?php`, but the step it belongs to states an
		// expectation instead of creating a file. Reformatting it would make it
		// stop matching the file it is checked against.
		$contents = "Feature: Example\n"
			. "  Scenario: An expectation about a file\n"
			. "    Then the wp-config.php file should contain:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      define('FOO',true);\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( array(), $this->get_extracted_files() );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );
	}

	public function test_update_preserves_a_block_indented_below_its_opening_tag(): void {
		// The first line of the block is not the one carrying the least
		// indentation, so the indentation to restore cannot be read off it.
		$contents = "Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "    \$foo = 'bar';\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$this->run_script( array( 'extract', 'features', 'extracted' ) );
		$result = $this->run_script( array( 'update', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );
	}

	public function test_update_preserves_mixed_tab_and_space_indentation(): void {
		// Extraction takes a shared prefix off the block rather than a number of
		// characters, so a tab never comes back as a space or the other way round.
		$contents = "Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "\tif ( true ) {}\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$this->run_script( array( 'extract', 'features', 'extracted' ) );
		$result = $this->run_script( array( 'update', 'features', 'extracted' ) );

		$this->assertSame( 0, $result['exit_code'], $result['output'] );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );
	}

	public function test_extraction_refuses_to_use_a_root_directory_as_target(): void {
		$contents = "Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$result = $this->run_script( array( 'extract', 'features', '/' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertStringContainsString( 'Refusing to use', $result['output'] );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );
	}

	public function test_extraction_preserves_mtime_of_unchanged_files_and_removes_stale_blocks(): void {
		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: Two blocks\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
			. "    And a second.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$baz = 'qux';\n"
			. "      \"\"\"\n"
		);

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );
		$this->assertSame( 0, $result['exit_code'], $result['output'] );

		$first_file  = $this->target_dir . '/example.feature_L4_E7_HASPHP.php';
		$second_file = $this->target_dir . '/example.feature_L9_E12_HASPHP.php';

		$past = time() - 3600;
		touch( $first_file, $past );
		touch( $second_file, $past );
		clearstatcache();

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );
		$this->assertSame( 0, $result['exit_code'], $result['output'] );

		clearstatcache();
		$this->assertSame( $past, filemtime( $first_file ) );
		$this->assertSame( $past, filemtime( $second_file ) );

		// Remove the second block while leaving the first block unchanged.
		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: One block\n"
			. "    Given a first.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );
		$this->assertSame( 0, $result['exit_code'], $result['output'] );

		clearstatcache();
		$this->assertSame( $past, filemtime( $first_file ) );
		$this->assertFileDoesNotExist( $second_file );
	}

	public function test_extraction_refuses_to_write_through_symlink(): void {
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'Symlink creation requires elevated privileges on Windows.' );
		}

		$this->create_feature_file(
			'example.feature',
			"Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n"
		);

		$outside = $this->temp_dir . '/outside.txt';
		file_put_contents( $outside, 'original' );

		mkdir( $this->target_dir );
		symlink( $outside, $this->target_dir . '/example.feature_L4_E7_HASPHP.php' );

		$result = $this->run_script( array( 'extract', 'features', 'extracted' ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertStringContainsString( 'Could not write', $result['output'] );
		$this->assertSame( 'original', file_get_contents( $outside ) );
	}

	public function test_remove_extracted_files_preserves_active_block_via_inode_and_realpath(): void {
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'Hardlink inode test requires POSIX semantics.' );
		}

		mkdir( $this->target_dir );

		$upper_path = $this->target_dir . '/Example.feature_L4_E7_HASPHP.php';
		$lower_path = $this->target_dir . '/example.feature_L4_E7_HASPHP.php';
		$alias_path = $this->target_dir . '/other.feature_L1_E3_HASPHP.php';
		$stale_path = $this->target_dir . '/stale.feature_L1_E2_HASPHP.php';

		file_put_contents( $upper_path, "<?php\n\$a = 1;\n" );
		// On case-sensitive filesystems, simulate a case-only rename by linking
		// both spellings to the same inode; on case-insensitive filesystems, the
		// lowercase path already resolves to the existing file.
		if ( ! file_exists( $lower_path ) ) {
			$this->assertTrue( link( $upper_path, $lower_path ) );
		}
		file_put_contents( $alias_path, "<?php\n\$b = 2;\n" );
		file_put_contents( $stale_path, "<?php\n\$c = 3;\n" );

		$helper = dirname( dirname( __DIR__ ) ) . '/utils/feature-php-blocks.php';
		$code   = 'require_once $argv[1]; '
			. '$keep = [ '
			. 'WP_CLI\Tests\normalize_path( $argv[3] ) => true, '
			. 'WP_CLI\Tests\normalize_path( $argv[4] ) => true, '
			. ']; '
			. 'WP_CLI\Tests\remove_extracted_files( $argv[2], "/^(.*\\.feature)_L(\\d+)_E(\\d+)_(HASPHP|NOPHP)\\.php$/", $keep );';

		$command = escapeshellarg( PHP_BINARY )
			. ' -r ' . escapeshellarg( $code )
			. ' -- '
			. escapeshellarg( $helper )
			. ' ' . escapeshellarg( $this->target_dir )
			. ' ' . escapeshellarg( $lower_path )
			. ' ' . escapeshellarg( $this->target_dir . '/./other.feature_L1_E3_HASPHP.php' )
			. ' 2>&1';

		$output    = array();
		$exit_code = 0;
		exec( $command, $output, $exit_code );

		$this->assertSame( 0, $exit_code, implode( "\n", $output ) );
		$this->assertFileExists( $upper_path );
		$this->assertFileExists( $lower_path );
		$this->assertFileExists( $alias_path );
		$this->assertFileDoesNotExist( $stale_path );
	}

	public function test_extraction_refuses_a_target_that_only_resolves_to_a_root(): void {
		$contents = "Feature: Example\n"
			. "  Scenario: A PHP block\n"
			. "    Given a test.php file:\n"
			. "      \"\"\"\n"
			. "      <?php\n"
			. "      \$foo = 'bar';\n"
			. "      \"\"\"\n";

		$feature_file = $this->create_feature_file( 'example.feature', $contents );

		$result = $this->run_script( array( 'extract', 'features', str_repeat( '../', 64 ) ) );

		$this->assertSame( 1, $result['exit_code'] );
		$this->assertStringContainsString( 'Refusing to use', $result['output'] );
		$this->assertSame( $contents, file_get_contents( $feature_file ) );
	}

	public function test_can_be_loaded_alongside_phpstan_feature_files(): void {
		$utils_dir = dirname( dirname( __DIR__ ) ) . '/utils';
		$code      = 'require_once $argv[1]; '
			. 'require_once $argv[2]; '
			. 'echo json_encode( [ '
			. "defined( 'WP_CLI\\\\Tests\\\\FIXABLE_EXTRACTED_FILE_PATTERN' ), "
			. "defined( 'WP_CLI\\\\Tests\\\\EXTRACTED_FILE_PATTERN' ), "
			. 'WP_CLI\Tests\FIXABLE_EXTRACTED_FILE_PATTERN === WP_CLI\Tests\EXTRACTED_FILE_PATTERN, '
			. "function_exists( 'WP_CLI\\\\Tests\\\\extract_fixable_feature_php' ), "
			. "function_exists( 'WP_CLI\\\\Tests\\\\extract_feature_php' ), "
			. '] );';

		$command = escapeshellarg( PHP_BINARY )
			. ' -d display_errors=1 -d error_reporting=-1'
			. ' -r ' . escapeshellarg( $code )
			. ' -- '
			. escapeshellarg( $utils_dir . '/extract-feature-php.php' )
			. ' ' . escapeshellarg( $utils_dir . '/phpstan-feature-files.php' )
			. ' 2>&1';

		$output    = array();
		$exit_code = 0;
		exec( $command, $output, $exit_code );

		$this->assertSame( 0, $exit_code, implode( "\n", $output ) );
		$this->assertSame( '[true,true,false,true,true]', implode( "\n", $output ) );
	}

	public function test_extracts_and_updates_non_php_file_with_php_media_type(): void {
		$feature_file = $this->create_feature_file(
			'shell.feature',
			"Feature: Shell\n"
			. "\n"
			. "  Scenario: PHP-only session\n"
			. "    Given a session file:\n"
			. "      \"\"\"php\n"
			. "      \$a = get_option('home');\n"
			. "      \"\"\"\n"
			. "\n"
			. "  Scenario: Mixed REPL session\n"
			. "    Given a session file:\n"
			. "      \"\"\"\n"
			. "      \$a = 1;\n"
			. "      restart\n"
			. "      \"\"\"\n"
			. "\n"
			. "  Scenario: Expectation with php media type is not extracted for fixing\n"
			. "    Then STDOUT should contain:\n"
			. "      \"\"\"php\n"
			. "      \$a = 1;\n"
			. "      \"\"\"\n"
		);

		$extract = $this->run_script( array( 'extract', 'features', 'extracted' ) );
		$this->assertSame( 0, $extract['exit_code'], $extract['output'] );
		$this->assertSame( array( 'shell.feature_L5_E7_NOPHP.php' ), $this->get_extracted_files() );

		// Simulate phpcbf fixing the extracted block and verify update writes it back while preserving `"""php`.
		$extracted_path = $this->target_dir . '/shell.feature_L5_E7_NOPHP.php';
		file_put_contents( $extracted_path, "\n\n\n\n<?php\n\$a = get_option( 'home' );\n" );

		$update = $this->run_script( array( 'update', 'features', 'extracted' ) );
		$this->assertSame( 0, $update['exit_code'], $update['output'] );

		$updated = (string) file_get_contents( $feature_file );
		$this->assertStringContainsString( "      \"\"\"php\n      \$a = get_option( 'home' );\n      \"\"\"", $updated );
	}
}
