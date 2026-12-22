<?php

namespace WP_CLI\Tests;

use Behat\Gherkin\Filter\LineFilter;
use Behat\Gherkin\Filter\LineRangeFilter;
use Behat\Gherkin\Filter\NameFilter;
use Behat\Gherkin\Filter\TagFilter;
use Behat\Gherkin\Keywords\CachedArrayKeywords;
use Behat\Gherkin\Lexer;
use Behat\Gherkin\Node\FeatureNode;
use Behat\Gherkin\Node\OutlineNode;
use Behat\Gherkin\Node\ScenarioInterface;
use Behat\Gherkin\Parser;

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
	 * Splits the given Behat arguments into the paths, the filters that select
	 * scenarios, and the options that pick the configuration, which the
	 * definitions have to be listed with.
	 *
	 * `skip` is set when the run selects its scenarios in a way this cannot
	 * follow: with a tag expression, a role or narrative filter, or a profile,
	 * suite or configuration file that may have paths of its own.
	 *
	 * @param string[] $args Command-line arguments, options included.
	 * @return array{paths: string[], config: string[], tags: string[], names: string[], skip: bool}
	 */
	public static function split_args( array $args ) {
		$result         = [
			'paths'  => [],
			'config' => [],
			'tags'   => [],
			'names'  => [],
			'skip'   => false,
		];
		$selects_config = false;

		for ( $i = 0, $count = count( $args ); $i < $count; $i++ ) {
			$arg = $args[ $i ];
			if ( '' === $arg ) {
				continue;
			}
			if ( '-' !== $arg[0] ) {
				$result['paths'][] = $arg;
				continue;
			}

			$takes_next = in_array( $arg, self::VALUE_OPTIONS, true ) && $i + 1 < $count;
			$value      = $takes_next ? $args[ $i + 1 ] : (string) substr( $arg, (int) strpos( $arg, '=' ) + 1 );
			$option     = $takes_next || false === strpos( $arg, '=' ) ? $arg : substr( $arg, 0, (int) strpos( $arg, '=' ) );

			if ( preg_match( '/^(?:-[cps]|--config(?:=|$)|--profile(?:=|$)|--suite(?:=|$))/', $arg ) ) {
				$selects_config = true;
				if ( ! preg_match( '/^(?:-s|--suite)/', $arg ) ) {
					$result['config'][] = $arg;
					if ( $takes_next ) {
						$result['config'][] = $args[ $i + 1 ];
					}
				}
			} elseif ( '--tags' === $option ) {
				$result['tags'][] = $value;
			} elseif ( '--name' === $option ) {
				$result['names'][] = $value;
			} elseif ( in_array( $option, [ '--tag-expression', '--role', '--narrative' ], true ) ) {
				$result['skip'] = true;
			}

			if ( $takes_next ) {
				++$i;
			}
		}

		if ( $selects_config && empty( $result['paths'] ) ) {
			$result['skip'] = true;
		}

		return $result;
	}

	/**
	 * Whether the Behat configuration might filter scenarios of its own.
	 *
	 * Behat applies the filters of the configuration on top of the ones on
	 * the command line, which the checker does not follow. It treats any
	 * mention of filters, or any import that might hold them, in the
	 * configuration files or in BEHAT_PARAMS as a filter.
	 *
	 * @param string[] $config       Configuration options from split_args().
	 * @param string   $dir          Directory Behat runs in.
	 * @param string   $behat_params Value of BEHAT_PARAMS.
	 * @return bool
	 */
	public static function config_may_filter( array $config, $dir, $behat_params ) {
		if ( false !== stripos( $behat_params, 'filter' ) ) {
			return true;
		}

		$files = [];
		for ( $i = 0, $count = count( $config ); $i < $count; $i++ ) {
			if ( in_array( $config[ $i ], [ '-c', '--config' ], true ) && $i + 1 < $count ) {
				$files[] = $config[ ++$i ];
			} elseif ( 0 === strpos( $config[ $i ], '--config=' ) ) {
				$files[] = substr( $config[ $i ], strlen( '--config=' ) );
			} elseif ( preg_match( '/^-c(.+)$/', $config[ $i ], $matches ) ) {
				$files[] = $matches[1];
			}
		}
		if ( empty( $files ) ) {
			foreach ( [ '', 'config/' ] as $folder ) {
				foreach ( [ 'behat.php', 'behat.dist.php', 'behat.yaml', 'behat.yml', 'behat.yaml.dist', 'behat.yml.dist', 'behat.dist.yaml', 'behat.dist.yml' ] as $name ) {
					$files[] = $folder . $name;
				}
			}
		}

		foreach ( $files as $file ) {
			$path = preg_match( '#^(?:/|[A-Za-z]:[\\\\/])#', $file ) ? $file : $dir . '/' . $file;
			if ( is_file( $path ) && preg_match( '/filter|import/i', (string) file_get_contents( $path ) ) ) {
				return true;
			}
		}

		return false;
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
			$paths = [ getenv( 'BEHAT_FEATURES_FOLDER' ) ?: 'features' ];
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
					/** @var \SplFileInfo $file */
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
	 * regex the way Behat's TurnipPatternPolicy does, with the same token for
	 * a placeholder: a quoted value, or a word of letters, digits, `.` and `,`.
	 *
	 * @param string $pattern
	 * @return string
	 */
	public static function turnip_to_regex( $pattern ) {
		$regex = preg_quote( $pattern, '/' );
		// Behat's own token: a quoted value, also inside quotes of the pattern itself, or a single word.
		$regex = (string) preg_replace( '/\\\\:(\w+)/', '["\']?(?:(?<=")[^"]*(?=")|(?<=\')[^\']*(?=\')|\-?[\w\.\,]+)[\'"]?', $regex );
		// `(word)` is optional, and so are the spaces around it.
		$regex = (string) preg_replace( '/(\s)?\\\\\(([^\\\]+)\\\\\)(\s)?/', '(?:\1)?(?:\2)?(?:\3)?', $regex );
		// `word/other` accepts either word; `\/` is a plain slash.
		$regex = (string) preg_replace( '/(\w+)\\\\\/(\w+)/', '(?:\1|\2)', $regex );
		$regex = str_replace( '\\\/', '/', $regex );

		return '/^' . $regex . '$/iu';
	}

	/**
	 * Lists the steps of a feature file that no definition matches, in the
	 * scenarios that Behat would run with the same paths and filters.
	 *
	 * The scenarios are selected with Behat's own Gherkin parser and filters,
	 * and the steps of a scenario outline are checked once per example, with
	 * its values filled in.
	 *
	 * @param string                                          $contents    Contents of the feature file.
	 * @param array<int, array{label: string, regex: string}> $definitions
	 * @param array<int, array{int, int}>|null                $lines       Line ranges that select scenarios,
	 *                                                                     as in `file.feature:10-20`, or
	 *                                                                     null for all of them.
	 * @param string[]                                        $tags        Values of `--tags`, all of which
	 *                                                                     have to match.
	 * @param string[]                                        $names       Values of `--name`, all of which
	 *                                                                     have to match.
	 * @return array<int, string> Undefined steps, with their keyword, keyed by line number.
	 */
	public static function find_undefined_steps( $contents, array $definitions, $lines = null, array $tags = [], array $names = [] ) {
		// A project can configure the Gherkin compatibility mode, which may read a file differently, so
		// only steps that are undefined however the file is read are reported, in the default reading.
		$undefined = null;
		foreach ( self::parse( $contents ) as $feature ) {
			$found     = self::undefined_steps_in( $feature, $definitions, $lines, $tags, $names );
			$undefined = null === $undefined ? $found : array_intersect_key( $undefined, $found );
		}

		return (array) $undefined;
	}

	/**
	 * @param FeatureNode                                     $feature
	 * @param array<int, array{label: string, regex: string}> $definitions
	 * @param array<int, array{int, int}>|null                $lines
	 * @param string[]                                        $tags
	 * @param string[]                                        $names
	 * @return array<int, string>
	 */
	private static function undefined_steps_in( FeatureNode $feature, array $definitions, $lines, array $tags, array $names ) {
		$filters = [];
		foreach ( $tags as $tag ) {
			$filters[] = new TagFilter( $tag );
		}
		foreach ( $names as $name ) {
			$filters[] = new NameFilter( $name );
		}
		foreach ( $filters as $filter ) {
			$feature = $filter->filterFeature( $feature );
		}

		// Each path is a run of its own, so the scenarios its lines select add up. Two paths can select
		// different examples of one outline, so the scenarios are kept apart even when they share a line.
		$scenarios = [];
		$selected  = null === $lines ? [ $feature ] : [];
		foreach ( (array) $lines as $range ) {
			$filter     = $range[0] === $range[1] ? new LineFilter( $range[0] ) : new LineRangeFilter( $range[0], PHP_INT_MAX === $range[1] ? '*' : $range[1] );
			$selected[] = $filter->filterFeature( $feature );
		}
		// The background of a rule only applies to the scenarios of that rule.
		$backgrounds = [];
		foreach ( $selected as $filtered ) {
			$get_scenarios = [ $filtered, 'getScenarios' ];
			// Newer versions of behat/gherkin deprecate getScenarios() for this.
			$children = is_callable( [ $filtered, 'getExecutableChildren' ] ) ? $filtered->getExecutableChildren() : call_user_func( $get_scenarios );
			foreach ( $children as $child ) {
				if ( $child instanceof ScenarioInterface ) {
					$scenarios[] = $child;
				} elseif ( is_object( $child ) && is_callable( [ $child, 'getExecutableChildren' ] ) ) {
					foreach ( $child->getExecutableChildren() as $scenario ) {
						// As in Behat, the steps of the background come first, and an outline fills in its examples in them too.
						if ( is_callable( [ $scenario, 'extractFromRule' ] ) ) {
							$scenario = $scenario->extractFromRule( $child );
						} elseif ( is_callable( [ $child, 'getBackground' ] ) && null !== $child->getBackground() ) {
							$backgrounds[ $child->getBackground()->getLine() ] = $child->getBackground();
						}
						$scenarios[] = $scenario;
					}
				}
			}
		}

		if ( empty( $scenarios ) ) {
			return [];
		}

		$feature_background = $feature->getBackground();
		$steps              = null !== $feature_background ? $feature_background->getSteps() : [];
		foreach ( $backgrounds as $background ) {
			$steps = array_merge( $steps, $background->getSteps() );
		}
		foreach ( $scenarios as $scenario ) {
			if ( $scenario instanceof OutlineNode ) {
				foreach ( $scenario->getExamples() as $example ) {
					$steps = array_merge( $steps, $example->getSteps() );
				}
			} else {
				$steps = array_merge( $steps, $scenario->getSteps() );
			}
		}

		$undefined = [];
		foreach ( $steps as $step ) {
			if ( ! isset( $undefined[ $step->getLine() ] ) && ! self::is_defined( $step->getText(), $definitions ) ) {
				$undefined[ $step->getLine() ] = rtrim( $step->getKeyword() ) . ' ' . $step->getText();
			}
		}
		ksort( $undefined );

		return $undefined;
	}

	/**
	 * Parses a feature file in every Gherkin compatibility mode that can.
	 *
	 * The reading of the mode the Behat installation uses by default comes
	 * first. None if no mode can parse the file, which Behat then reports.
	 *
	 * @param string $contents Contents of the feature file.
	 * @return FeatureNode[]
	 */
	private static function parse( $contents ) {
		$parser = self::parser();
		$modes  = [ null ];
		$enum   = 'Behat\\Gherkin\\GherkinCompatibilityMode';
		if ( class_exists( $enum ) && method_exists( $parser, 'setGherkinCompatibilityMode' ) ) {
			// Newest first. Behat 4 parses like recent cucumber/gherkin versions by default, Behat 3 in the legacy mode.
			$modes  = array_reverse( call_user_func( [ $enum, 'cases' ] ) );
			$legacy = constant( $enum . '::LEGACY' );
			$behat  = class_exists( '\\Composer\\InstalledVersions' ) && \Composer\InstalledVersions::isInstalled( 'behat/behat' ) ? (string) \Composer\InstalledVersions::getVersion( 'behat/behat' ) : '';
			if ( version_compare( $behat, '4', '<' ) ) {
				$others = array_filter(
					$modes,
					function ( $mode ) use ( $legacy ) {
						return $mode !== $legacy;
					}
				);
				$modes  = array_merge( [ $legacy ], $others );
			}
		}

		$features = [];
		foreach ( $modes as $mode ) {
			if ( null !== $mode ) {
				$parser->setGherkinCompatibilityMode( $mode );
			}
			try {
				$feature = $parser->parse( $contents );
			} catch ( \Exception $exception ) {
				continue;
			}
			if ( $feature instanceof FeatureNode ) {
				$features[] = $feature;
			}
		}

		return $features;
	}

	/**
	 * The Gherkin parser of the Behat installation.
	 *
	 * @return Parser
	 */
	private static function parser() {
		// Older versions of behat/gherkin ship the keywords in their root folder, newer ones still do.
		$dir = dirname( (string) ( new \ReflectionClass( CachedArrayKeywords::class ) )->getFileName() );
		while ( ! file_exists( $dir . '/i18n.php' ) && dirname( $dir ) !== $dir ) {
			$dir = dirname( $dir );
		}

		return new Parser( new Lexer( new CachedArrayKeywords( $dir . '/i18n.php' ) ) );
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
