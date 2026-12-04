<?php

namespace WP_CLI\Tests;

/**
 * Finds steps in feature files that no step definition matches, and suggests
 * the closest existing ones.
 *
 * Behat itself only reports such steps after it has set up the scenario, and
 * then suggests snippets for new step definitions, which leads to inventing
 * steps rather than finding the one that exists.
 */
final class StepChecker {

	/**
	 * Behat options that take a value, which may come as the next argument.
	 */
	const VALUE_OPTIONS = [ '-s', '--suite', '-f', '--format', '-o', '--out', '--format-settings', '--editor-url', '--remove-prefix', '--lang', '--name', '--tags', '--tag-expression', '--role', '--narrative', '-d', '--definitions', '--snippets-type', '--order', '-p', '--profile', '-c', '--config' ];

	/**
	 * Splits the given Behat arguments into the paths and the options that pick
	 * the configuration, which the definitions have to be listed with.
	 *
	 * @param string[] $args Command-line arguments, options included.
	 * @return array{paths: string[], config: string[]}
	 */
	public static function split_args( array $args ) {
		$paths  = [];
		$config = [];
		for ( $i = 0, $count = count( $args ); $i < $count; $i++ ) {
			$arg = $args[ $i ];
			if ( '' === $arg ) {
				continue;
			}
			if ( '-' !== $arg[0] ) {
				$paths[] = $arg;
				continue;
			}
			$takes_next = in_array( $arg, self::VALUE_OPTIONS, true ) && $i + 1 < $count;
			if ( preg_match( '/^(?:-[cp]|--config(?:=|$)|--profile(?:=|$))/', $arg ) ) {
				$config[] = $arg;
				if ( $takes_next ) {
					$config[] = $args[ $i + 1 ];
				}
			}
			if ( $takes_next ) {
				++$i;
			}
		}

		return [
			'paths'  => $paths,
			'config' => $config,
		];
	}

	/**
	 * Lists the feature files that the given Behat paths point to, each with the
	 * line ranges that select its scenarios, or null for all of them.
	 *
	 * @param string[] $paths Paths as Behat takes them, such as `features/a.feature:10`.
	 * @return array<string, array<int, array{int, int}>|null>
	 */
	public static function feature_files( array $paths ) {
		if ( empty( $paths ) ) {
			$paths = [ 'features' ];
		}

		$files = [];
		foreach ( $paths as $path ) {
			$range = null;
			if ( preg_match( '/^(.+):(\d+)(?:-(\d+|\*))?$/', $path, $matches ) ) {
				$path  = $matches[1];
				$end   = isset( $matches[3] ) ? ( '*' === $matches[3] ? PHP_INT_MAX : (int) $matches[3] ) : (int) $matches[2];
				$range = [ (int) $matches[2], $end ];
			}

			if ( is_file( $path ) && '.feature' === substr( $path, -8 ) ) {
				if ( null === $range ) {
					$files[ $path ] = null;
				} elseif ( ! array_key_exists( $path, $files ) || null !== $files[ $path ] ) {
					$files[ $path ][] = $range;
				}
			} elseif ( is_dir( $path ) ) {
				$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ) );
				foreach ( $iterator as $file ) {
					if ( '.feature' === substr( $file->getFilename(), -8 ) ) {
						$files[ $file->getPathname() ] = null;
					}
				}
			}
		}
		ksort( $files );

		return $files;
	}

	/**
	 * Reads the definitions from the output of `behat --definitions=l`.
	 *
	 * @param string $listing Output of `behat -dl --no-colors`.
	 * @return array<int, array{label: string, regex: string}>
	 */
	public static function parse_definitions( $listing ) {
		$definitions = [];

		foreach ( preg_split( '/\R/', $listing ) ?: [] as $line ) {
			if ( ! preg_match( '/^\s*\S+\s*\|\s*(Given|When|Then)\s+(.+?)\s*$/', $line, $matches ) ) {
				continue;
			}

			$pattern = $matches[2];
			$regex   = self::is_regex( $pattern ) ? $pattern : self::turnip_to_regex( $pattern );

			$definitions[] = [
				'label' => $matches[1] . ' ' . $pattern,
				'regex' => $regex,
			];
		}

		return $definitions;
	}

	/**
	 * Whether Behat reads a pattern as a regex rather than as Turnip, by the
	 * same rule as its RegexPatternPolicy.
	 *
	 * @param string $pattern
	 * @return bool
	 */
	public static function is_regex( $pattern ) {
		return (bool) preg_match( '/^(?:\\{.*\\}|([~\\/#`]).*\1)[imsxADSUXJu]*$/s', $pattern );
	}

	/**
	 * Converts a Turnip pattern, such as `a WP install(ation) in :subdir`, to a
	 * regex the way Behat's TurnipPatternPolicy does, except that a placeholder
	 * accepts any unquoted word, which can only leave out a false report.
	 *
	 * @param string $pattern
	 * @return string
	 */
	public static function turnip_to_regex( $pattern ) {
		$regex = preg_quote( $pattern, '/' );
		$regex = (string) preg_replace( '/\\\\:(\w+)/', '(?:"[^"]*"|\'[^\']*\'|[^\s"\']+)', $regex );
		// `(word)` is optional, and so are the spaces around it.
		$regex = (string) preg_replace( '/(\s)?\\\\\(([^\\\]+)\\\\\)(\s)?/', '(?:\1)?(?:\2)?(?:\3)?', $regex );
		// `word/other` accepts either word; `\/` is a plain slash.
		$regex = (string) preg_replace( '/(\w+)\\\\\/(\w+)/', '(?:\1|\2)', $regex );
		$regex = str_replace( '\\\/', '/', $regex );

		return '/^' . $regex . '$/iu';
	}

	/**
	 * Lists the steps of a feature file that no definition matches.
	 *
	 * Steps of a scenario outline that hold a `<placeholder>` are only
	 * checked once the placeholder is filled in, so they are left out.
	 *
	 * @param string                                          $contents    Contents of the feature file.
	 * @param array<int, array{label: string, regex: string}> $definitions
	 * @param array<int, array{int, int}>|null                $lines       Line ranges that select scenarios,
	 *                                                                     as in `file.feature:10-20`. Only
	 *                                                                     the scenarios they touch and the
	 *                                                                     backgrounds are checked. Null
	 *                                                                     checks the whole file.
	 * @return array<int, string> Undefined steps, keyed by line number.
	 */
	public static function find_undefined_steps( $contents, array $definitions, $lines = null ) {
		$undefined = [];
		$fence     = null;
		$scenario  = null; // Line of the scenario the steps belong to, 0 for a background.
		$starts    = [];
		$steps     = [];

		foreach ( preg_split( '/\R/', $contents ) ?: [] as $index => $line ) {
			$trimmed = trim( $line );

			// Behat opens and closes a doc string at a line that starts with the delimiter.
			if ( preg_match( '/^("""|```)/', $trimmed, $delimiter ) ) {
				if ( null === $fence ) {
					$fence = $delimiter[1];
					continue;
				}
				if ( $fence === $delimiter[1] ) {
					$fence = null;
					continue;
				}
			}

			if ( null !== $fence ) {
				continue;
			}

			if ( preg_match( '/^(?:(Background)|Scenario(?: Outline| Template)?|Example|(Rule|Feature))\s*:/', $trimmed, $header ) ) {
				$starts[] = $index + 1;
				$scenario = ! empty( $header[1] ) ? 0 : ( ! empty( $header[2] ) ? null : $index + 1 );
				continue;
			}

			if ( preg_match( '/^(?:Given|When|Then|And|But|\*)\s+(.+)$/', $trimmed, $matches ) ) {
				$steps[ $index + 1 ] = [ $matches[1], $trimmed, $scenario ];
			}
		}

		foreach ( $steps as $line => $step ) {
			list( $text, $trimmed, $scenario ) = $step;

			if ( null !== $lines && ( null === $scenario || ( 0 !== $scenario && ! self::is_selected( $scenario, $starts, $lines ) ) ) ) {
				continue;
			}

			if ( self::is_defined( $text, $definitions ) || preg_match( '/<[^>\s]+>/', $text ) ) {
				continue;
			}

			$undefined[ $line ] = $trimmed;
		}

		return $undefined;
	}

	/**
	 * Whether any of the selected line ranges touches the scenario that starts
	 * at the given line, its examples included.
	 *
	 * @param int                         $scenario Line of the scenario.
	 * @param array<int, int>             $starts   Lines at which a scenario, background, rule or feature starts.
	 * @param array<int, array{int, int}> $lines    Selected line ranges.
	 * @return bool
	 */
	private static function is_selected( $scenario, array $starts, array $lines ) {
		$end = PHP_INT_MAX;
		foreach ( $starts as $start ) {
			if ( $start > $scenario ) {
				$end = $start - 1;
				break;
			}
		}

		foreach ( $lines as $range ) {
			if ( $range[0] <= $end && $range[1] >= $scenario ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string                                          $step        Step text without its keyword.
	 * @param array<int, array{label: string, regex: string}> $definitions
	 * @return bool
	 */
	private static function is_defined( $step, array $definitions ) {
		foreach ( $definitions as $definition ) {
			if ( 1 === @preg_match( $definition['regex'], $step ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A definition this cannot parse simply does not match.
				return true;
			}
		}

		return false;
	}

	/**
	 * Picks the definitions that read most like the given step.
	 *
	 * @param string                                          $step        Step, with or without its keyword.
	 * @param array<int, array{label: string, regex: string}> $definitions
	 * @param int                                             $count
	 * @return array<int, string> Labels of the closest definitions, closest first.
	 */
	public static function suggest( $step, array $definitions, $count = 3 ) {
		$step   = strtolower( (string) preg_replace( '/^(?:Given|When|Then|And|But|\*)\s+/', '', trim( $step ) ) );
		$scores = [];

		foreach ( $definitions as $definition ) {
			similar_text( $step, self::readable( $definition['label'], $step ), $percent );
			$scores[ $definition['label'] ] = $percent;
		}

		arsort( $scores );

		return array_slice( array_keys( $scores ), 0, $count );
	}

	/**
	 * Renders a definition the way a step using it would read, as close to the
	 * given step as its alternatives allow, so that the two can be compared.
	 *
	 * @param string $label Definition label, keyword included.
	 * @param string $step  Lowercase step text without its keyword.
	 * @return string
	 */
	private static function readable( $label, $step ) {
		$text = strtolower( (string) preg_replace( '/^(?:Given|When|Then)\s+/', '', $label ) );

		if ( ! self::is_regex( $text ) || ! preg_match( '/^[{~\/#`]\^?(.*?)\$?[}~\/#`][a-z]*$/is', $text, $matches ) ) {
			// A Turnip pattern: placeholders read as a value, optional parts as written.
			return (string) preg_replace( [ '/:\w+/', '/[()]/' ], [ 'x', '' ], $text );
		}

		$text = $matches[1];

		// Innermost groups first: a list of words becomes the one closest to the
		// step, an optional part stays only if the step has it, and anything
		// else that captures a value reads as a value.
		do {
			$text = (string) preg_replace_callback(
				'/\((?:\?:)?([^()]*)\)(\?)?/',
				static function ( $group ) use ( $step ) {
					$alternatives = explode( '|', $group[1] );
					if ( preg_match( '/[\[\\.+*]/', $group[1] ) ) {
						return 'x';
					}
					if ( ! empty( $group[2] ) ) {
						return false !== strpos( $step, trim( $group[1] ) ) ? $group[1] : '';
					}
					$best = $alternatives[0];
					foreach ( $alternatives as $alternative ) {
						if ( '' !== $alternative && false !== strpos( $step, $alternative ) && strlen( $alternative ) > strlen( $best ) ) {
							$best = $alternative;
						}
					}
					return false !== strpos( $step, $best ) ? $best : $alternatives[0];
				},
				$text,
				-1,
				$replaced
			);
		} while ( $replaced > 0 );

		return stripslashes( $text );
	}
}
