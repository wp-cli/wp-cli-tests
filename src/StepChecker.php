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
			$regex   = preg_match( '/^\/.*\/[a-zA-Z]*$/', $pattern ) ? $pattern : self::turnip_to_regex( $pattern );

			$definitions[] = [
				'label' => $matches[1] . ' ' . $pattern,
				'regex' => $regex,
			];
		}

		return $definitions;
	}

	/**
	 * Converts a Turnip pattern, such as `a WP install(ation) in :subdir`, to a regex.
	 *
	 * @param string $pattern
	 * @return string
	 */
	public static function turnip_to_regex( $pattern ) {
		$words = [];

		foreach ( explode( ' ', $pattern ) as $word ) {
			// `foo/bar` accepts either word, unless the word holds a placeholder.
			if ( false !== strpos( $word, '/' ) && false === strpos( $word, ':' ) ) {
				$words[] = '(?:' . implode( '|', array_map( [ self::class, 'turnip_word_to_regex' ], explode( '/', $word ) ) ) . ')';
				continue;
			}

			$words[] = self::turnip_word_to_regex( $word );
		}

		return '/^' . implode( ' ', $words ) . '$/';
	}

	/**
	 * @param string $word
	 * @return string
	 */
	private static function turnip_word_to_regex( $word ) {
		$regex  = '';
		$offset = 0;

		preg_match_all( '/:(\w+)|\(([^)]*)\)/', $word, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		foreach ( $matches as $match ) {
			$regex .= preg_quote( substr( $word, $offset, $match[0][1] - $offset ), '/' );

			if ( isset( $match[2] ) && -1 !== $match[2][1] ) {
				$regex .= '(?:' . preg_quote( $match[2][0], '/' ) . ')?';
			} else {
				$regex .= '(?:"[^"]*"|\'[^\']*\'|[^\s"\']+)';
			}

			$offset = $match[0][1] + strlen( $match[0][0] );
		}

		return $regex . preg_quote( substr( $word, $offset ), '/' );
	}

	/**
	 * Lists the steps of a feature file that no definition matches.
	 *
	 * Steps of a scenario outline that hold a `<placeholder>` are only
	 * checked once the placeholder is filled in, so they are left out.
	 *
	 * @param string                                          $contents    Contents of the feature file.
	 * @param array<int, array{label: string, regex: string}> $definitions
	 * @return array<int, string> Undefined steps, keyed by line number.
	 */
	public static function find_undefined_steps( $contents, array $definitions ) {
		$undefined = [];
		$fence     = null;

		foreach ( preg_split( '/\R/', $contents ) ?: [] as $index => $line ) {
			$trimmed = trim( $line );

			if ( null !== $fence ) {
				if ( $trimmed === $fence ) {
					$fence = null;
				}
				continue;
			}

			if ( '"""' === $trimmed || '```' === $trimmed ) {
				$fence = $trimmed;
				continue;
			}

			if ( ! preg_match( '/^(?:Given|When|Then|And|But|\*)\s+(.+)$/', $trimmed, $matches ) ) {
				continue;
			}

			$step = $matches[1];

			if ( self::is_defined( $step, $definitions ) || preg_match( '/<[^>\s]+>/', $step ) ) {
				continue;
			}

			$undefined[ $index + 1 ] = $trimmed;
		}

		return $undefined;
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

		if ( ! preg_match( '/^\/\^?(.*?)\$?\/[a-z]*$/', $text, $matches ) ) {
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
