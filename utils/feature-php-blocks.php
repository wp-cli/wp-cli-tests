<?php
/**
 * Reading the PHP blocks that Behat .feature files embed in docstrings.
 *
 * Shared by `extract-feature-php.php`, which checks and fixes their code style,
 * and by `phpstan-feature-files.php`, which analyses them. What the two tools do
 * with a block differs, but they have to agree on which docstrings hold one and
 * on where a block may be extracted to, so that lives here.
 *
 * The file is not part of the autoloader. Both callers are stand-alone scripts
 * that pull it in themselves.
 */

namespace WP_CLI\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Bring a path into the form used to compare it against another path.
 *
 * @param string $path Path to normalize.
 * @return string Normalized path.
 */
function normalize_path( $path ) {
	$path = rtrim( str_replace( '\\', '/', $path ), '/' );

	// Windows paths are not case sensitive.
	return DIRECTORY_SEPARATOR === '\\' ? strtolower( $path ) : $path;
}

/**
 * Determine whether a path is the root of a filesystem or of a drive.
 *
 * @param string $path Path to check.
 * @return bool Whether the path is a root directory.
 */
function is_root_dir( $path ) {
	if ( '' === $path ) {
		return false;
	}

	// A Windows drive root, such as `C:`, `C:\`, or `C:/`.
	if ( preg_match( '/^[a-z]:[\\\\\/]?$/i', $path ) ) {
		return true;
	}

	return '' === rtrim( $path, '/\\' );
}

/**
 * Determine whether a directory can be used as extraction target.
 *
 * Extraction removes previously extracted files from the target directory,
 * so guard against pointing it at a directory holding actual project files.
 *
 * @param string $target_dir Target directory to output extracted .php files.
 * @param string $source_dir Source directory containing .feature files.
 * @return bool Whether the target directory can be used.
 */
function is_valid_target_dir( $target_dir, $source_dir ) {
	if ( '' === $target_dir || '.' === $target_dir || '..' === $target_dir ) {
		return false;
	}

	if ( is_root_dir( $target_dir ) ) {
		return false;
	}

	$target_real = realpath( $target_dir );

	// Also covers a path that only resolves to a root, such as `features/../..`.
	if ( false !== $target_real && is_root_dir( $target_real ) ) {
		return false;
	}

	// A directory that does not exist yet gets created during extraction.
	if ( false === $target_real ) {
		return true;
	}

	$cwd = getcwd();
	if ( false !== $cwd && realpath( $cwd ) === $target_real ) {
		return false;
	}

	$source_real = realpath( $source_dir );
	if ( false === $source_real ) {
		return true;
	}

	if ( $source_real === $target_real ) {
		return false;
	}

	// The target directory contains the feature files themselves. A root
	// directory already ends in a separator, so appending another one would
	// keep the comparison below from ever matching it.
	$target_prefix = rtrim( $target_real, '/\\' ) . DIRECTORY_SEPARATOR;
	if ( 0 === strpos( $source_real . DIRECTORY_SEPARATOR, $target_prefix ) ) {
		return false;
	}

	return true;
}

/**
 * Determine whether a step creates a file.
 *
 * Matches any `Given/When/Then/And/But/* a(n) <path> [cache ]file:` step so
 * non-`.php` file steps (such as `session` or `extra-config`) can opt into
 * PHPCS and PHPStan checks via a Gherkin `"""php` docstring media type without
 * matching expectation steps like `Then STDOUT should contain:`.
 *
 * @param string $line Line preceding a docstring.
 * @return bool Whether the line is a step creating a file.
 */
function is_file_step( $line ) {
	return 1 === preg_match( '/^\s*(?:Given|When|Then|And|But|\*)\s+an?\s+[\w\/.-]+\s+(?:cache\s+)?file:\s*$/i', $line );
}

/**
 * Determine whether a step creates a PHP file.
 *
 * The docstring following such a step holds the contents of a PHP file, while
 * docstrings following other steps -- an expectation about the contents of a
 * file, for example -- are not necessarily PHP code and must not be touched.
 *
 * This is the primary thing that makes a docstring a fixable PHP block here,
 * alongside any file-creation step whose docstring explicitly carries the
 * Gherkin `php` media type (`"""php` / `'''php`). The analysis in
 * `phpstan-feature-files.php` also takes one that opens with `<?php` or uses
 * `"""php` on any step, which it can afford because it only ever reads.
 *
 * @param string $line Line preceding a docstring.
 * @return bool Whether the line is a step creating a PHP file.
 */
function is_php_file_step( $line ) {
	return 1 === preg_match( '/^\s*(?:Given|When|Then|And|But|\*)\s+an?\s+[\w\/.-]+\.php\s+(?:cache\s+)?file:\s*$/i', $line );
}

/**
 * Determine whether a docstring delimiter explicitly tags the block as PHP
 * via the Gherkin docstring media type (e.g. `"""php` or `'''php`).
 *
 * @param string $line Opening docstring delimiter line.
 * @return bool Whether the delimiter declares a `php` media type.
 */
function is_php_docstring_delimiter( $line ) {
	return 1 === preg_match( '/^\s*(?:"""|\'\'\')\s*php\s*$/i', $line );
}

/**
 * Find the feature files of a source directory.
 *
 * @param string $source_dir Source directory containing .feature files.
 * @return string[] Sorted paths of the feature files, with forward slashes.
 */
function find_feature_files( $source_dir ) {
	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $source_dir, FilesystemIterator::SKIP_DOTS )
	);

	$feature_files = [];

	foreach ( $iterator as $file ) {
		/** @var SplFileInfo $file */
		if ( $file->isFile() && 'feature' === $file->getExtension() ) {
			$feature_files[] = str_replace( '\\', '/', $file->getPathname() );
		}
	}

	// A stable order keeps the results of a run comparable to those of the next.
	sort( $feature_files );

	return $feature_files;
}

/**
 * Determine the indentation that all lines holding code share.
 *
 * This is what extraction takes off a block and what syncing puts back, so it
 * is determined as an actual prefix rather than as a number of characters: a
 * block mixing tabs and spaces would otherwise come back with one swapped for
 * the other. Blank lines carry no indentation of their own and are left out.
 *
 * @param string[] $lines Lines to compare.
 * @return string|null Shared indentation, or null if no line holds code.
 */
function get_common_indent( array $lines ) {
	$common = null;

	foreach ( $lines as $line ) {
		if ( '' === trim( $line ) ) {
			continue;
		}

		preg_match( '/^[ \t]*/', $line, $matches );
		$indent = $matches[0] ?? '';

		if ( null === $common ) {
			$common = $indent;
			continue;
		}

		$length = min( strlen( $common ), strlen( $indent ) );
		while ( $length > 0 && substr( $common, 0, $length ) !== substr( $indent, 0, $length ) ) {
			--$length;
		}

		$common = substr( $common, 0, $length );

		if ( '' === $common ) {
			break;
		}
	}

	return $common;
}

/**
 * Collect the PHP blocks contained in a single feature file.
 *
 * A docstring holds a PHP block when the step it belongs to creates a `.php`
 * file, when its opening delimiter carries the Gherkin `php` media type
 * (`"""php` / `'''php`), or when it opens with `<?php`, which covers PHP files
 * that are not named `*.php`, such as the `.maintenance` file of a WordPress
 * install.
 *
 * `from_step` is true only when the step creates a `.php` file or creates a
 * file with a `"""php` / `'''php` docstring delimiter: a tool writing a block
 * back cannot afford to reformat an expectation docstring, which would make it
 * stop matching the output or file it is checked against.
 *
 * @param string[] $lines Lines of the feature file.
 * @return array<int, array{start: int, end: int, lines: array<int, string>, from_step: bool, has_php_tag: bool}>|null Blocks, or null on an unterminated docstring.
 */
function collect_blocks( array $lines ) {
	$blocks          = [];
	$in_docstring    = false;
	$from_step       = false;
	$has_php_media   = false;
	$has_php_tag     = false;
	$has_content     = false;
	$start_line      = 0;
	$docstring_lines = [];

	foreach ( $lines as $index => $line ) {
		$trimmed = trim( $line );

		if ( 0 === strpos( $trimmed, '"""' ) || 0 === strpos( $trimmed, "'''" ) ) {
			if ( ! $in_docstring ) {
				$in_docstring    = true;
				$prev_line       = $index > 0 ? $lines[ $index - 1 ] : '';
				$has_php_media   = is_php_docstring_delimiter( $line );
				$from_step       = is_php_file_step( $prev_line ) || ( $has_php_media && is_file_step( $prev_line ) );
				$has_php_tag     = false;
				$has_content     = false;
				$docstring_lines = [];
				$start_line      = $index;
			} else {
				$in_docstring = false;

				if ( ( $from_step || $has_php_tag || $has_php_media ) && ! empty( $docstring_lines ) ) {
					$blocks[] = [
						'start'       => $start_line,
						'end'         => $index,
						'lines'       => $docstring_lines,
						'from_step'   => $from_step,
						'has_php_tag' => $has_php_tag,
					];
				}
			}
			continue;
		}

		if ( $in_docstring ) {
			if ( ! $has_content && 0 === strpos( $trimmed, '<?php' ) ) {
				$has_php_tag = true;
			}

			if ( '' !== $trimmed ) {
				$has_content = true;
			}

			// Every line is kept, including the empty ones leading up to
			// an opening tag, so that line numbers keep matching.
			$docstring_lines[ $index ] = $line;
		}
	}

	return $in_docstring ? null : $blocks;
}

/**
 * Write a file only when it does not already hold the expected contents.
 *
 * Leaving an unchanged file untouched preserves its modification time so
 * static analysis and code-style caches can reuse results across runs.
 * Symlinks are rejected so writes never follow a link outside the target
 * directory.
 *
 * @param string $path     File path to write.
 * @param string $contents Expected file contents.
 * @return bool Whether the file now holds the expected contents.
 */
function write_file_if_changed( $path, $contents ) {
	if ( is_link( $path ) ) {
		return false;
	}

	if ( is_file( $path ) && is_readable( $path ) && file_get_contents( $path ) === $contents ) {
		return true;
	}

	return false !== file_put_contents( $path, $contents );
}

/**
 * Remove files of a previous extraction from the target directory.
 *
 * Only files created by this script are removed, so that an unrelated file in
 * the target directory is never lost. Directories are removed once they are
 * empty, which includes an empty directory that was already there.
 *
 * @param string              $target_dir Target directory containing extracted .php files.
 * @param string              $pattern    Pattern matching the names of the extracted files.
 * @param array<string, true> $keep       Normalized paths of extracted files to keep.
 * @return void
 */
function remove_extracted_files( $target_dir, $pattern, array $keep = [] ) {
	if ( ! is_dir( $target_dir ) ) {
		return;
	}

	// The caller is expected to have rejected such a directory already, but
	// the walk below is not something to start on a whole filesystem by
	// accident.
	$target_real = realpath( $target_dir );
	if ( is_root_dir( $target_dir ) || ( false !== $target_real && is_root_dir( $target_real ) ) ) {
		return;
	}

	// Build canonical realpath and device/inode lookup sets for kept paths so
	// case-only renames on case-insensitive filesystems (e.g. macOS APFS)
	// never unlink an active extracted block.
	$keep_realpaths = [];
	$keep_inodes    = [];
	foreach ( array_keys( $keep ) as $kept_path ) {
		if ( ! is_link( $kept_path ) ) {
			$real = realpath( $kept_path );
			if ( false !== $real ) {
				$keep_realpaths[ normalize_path( $real ) ] = true;
			}
		}

		if ( file_exists( $kept_path ) || is_link( $kept_path ) ) {
			$stat = lstat( $kept_path );
			if ( false !== $stat && isset( $stat['dev'], $stat['ino'] ) && 0 !== (int) $stat['ino'] ) {
				$keep_inodes[ $stat['dev'] . ':' . $stat['ino'] ] = true;
			}
		}
	}

	$files = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $target_dir, RecursiveDirectoryIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $files as $fileinfo ) {
		/** @var SplFileInfo $fileinfo */
		$pathname = $fileinfo->getPathname();

		if ( $fileinfo->isDir() ) {
			$contents = new FilesystemIterator( $pathname );
			if ( ! $contents->valid() ) {
				rmdir( $pathname );
			}
		} elseif ( preg_match( $pattern, $fileinfo->getFilename() ) ) {
			$is_kept = isset( $keep[ normalize_path( $pathname ) ] );

			if ( ! $is_kept && ! $fileinfo->isLink() ) {
				$real = realpath( $pathname );
				if ( false !== $real && isset( $keep_realpaths[ normalize_path( $real ) ] ) ) {
					$is_kept = true;
				}
			}

			if ( ! $is_kept && ! empty( $keep_inodes ) && ( file_exists( $pathname ) || is_link( $pathname ) ) ) {
				$stat = lstat( $pathname );
				if ( false !== $stat && isset( $stat['dev'], $stat['ino'] ) && 0 !== (int) $stat['ino'] && isset( $keep_inodes[ $stat['dev'] . ':' . $stat['ino'] ] ) ) {
					$is_kept = true;
				}
			}

			if ( ! $is_kept ) {
				unlink( $pathname );
			}
		}
	}
}
