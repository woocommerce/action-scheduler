<?php
/**
 * Generates docs/hooks.md, the hook reference, from the hook calls and docblocks in the source code.
 *
 * Usage:
 *
 *     composer run docs:hooks            Regenerates docs/hooks.md.
 *     composer run docs:hooks -- --check Changes nothing, but fails if docs/hooks.md is out of date.
 *
 * Needs nothing beyond PHP itself, so there is no need to run `composer install` first if it is called directly.
 *
 * @package ActionScheduler
 */

// This is a command line development tool which never ships, and which runs without WordPress.
// phpcs:disable WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

/**
 * Finds hook calls, and renders them as a Markdown page.
 */
class ActionScheduler_Hook_Docs_Generator {
	const OUTPUT_FILE = 'docs/hooks.md';
	const SOURCE_URL  = 'https://github.com/woocommerce/action-scheduler/blob/trunk/';

	/**
	 * Functions that fire hooks.
	 */
	const HOOK_FUNCTIONS = array(
		'do_action',
		'do_action_ref_array',
		'do_action_deprecated',
		'apply_filters',
		'apply_filters_ref_array',
		'apply_filters_deprecated',
	);

	/**
	 * What to scan. The lib directory is left out, as it holds modified copies of other projects' code.
	 */
	const SOURCES = array( 'action-scheduler.php', 'functions.php', 'classes', 'deprecated' );

	/**
	 * Hook names, as written in the source, that do not belong in the reference. Any other name without one of our
	 * prefixes is an error, so that a hook can never be left out of the page unnoticed.
	 */
	const IGNORED_HOOKS = array(
		'$hook',                // The hook of the scheduled action itself.
		"'admin_memory_limit'", // Belongs to WordPress.
	);

	/**
	 * Sections of the page, with the paths (or the beginnings of paths) whose hooks they hold. The first match wins, and
	 * a hook fired from several files is listed once, in the earliest of their sections.
	 */
	const SECTIONS = array(
		'Scheduling actions'        => array(
			'functions.php',
			'classes/ActionScheduler_ActionFactory.php',
			'classes/ActionScheduler_RecurringActionScheduler.php',
		),
		'Initialization'            => array(
			'action-scheduler.php',
			'classes/abstracts/ActionScheduler.php',
		),
		'Running the queue'         => array(
			'classes/abstracts/ActionScheduler_Abstract_QueueRunner.php',
			'classes/abstracts/ActionScheduler_Lock.php',
			'classes/ActionScheduler_AsyncRequest_QueueRunner.php',
			'classes/ActionScheduler_FatalErrorMonitor.php',
			'classes/ActionScheduler_QueueRunner.php',
			'classes/WP_CLI/',
		),
		'Timeouts and cleanup'      => array(
			'classes/ActionScheduler_QueueCleaner.php',
		),
		'Storage and logging'       => array(
			'classes/abstracts/ActionScheduler_Abstract_Schema.php',
			'classes/abstracts/ActionScheduler_Logger.php',
			'classes/abstracts/ActionScheduler_Store.php',
			'classes/ActionScheduler_ScheduleDeserializer.php',
			'classes/data-stores/ActionScheduler_DB',
		),
		'Admin screens'             => array(
			'classes/ActionScheduler_AdminView.php',
			'classes/ActionScheduler_ListTable.php',
			'classes/Admin/',
		),
		'Migration'                 => array(
			'classes/ActionScheduler_DataController.php',
			'classes/migration/',
		),
		'Legacy post-based storage' => array(
			'classes/data-stores/ActionScheduler_wp',
		),
		'Other'                     => array( '' ),
	);

	/**
	 * Path to the root of the repository, with a trailing slash.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Constructor.
	 *
	 * @param string $root Path to the root of the repository.
	 */
	public function __construct( $root ) {
		$this->root = rtrim( $root, '/' ) . '/';
	}

	/**
	 * Generates or checks the page.
	 *
	 * @param bool $check_only Whether to compare the page with the source code instead of writing it.
	 * @return int Exit code.
	 */
	public function run( $check_only ) {
		$hooks    = $this->get_hooks();
		$markdown = $this->render( $hooks );
		$path     = $this->root . self::OUTPUT_FILE;

		if ( $check_only ) {
			if ( ! is_file( $path ) || file_get_contents( $path ) !== $markdown ) {
				fwrite( STDERR, self::OUTPUT_FILE . " is out of date. Run `composer run docs:hooks` and commit the result.\n" );
				return 1;
			}

			echo self::OUTPUT_FILE . " is up to date.\n";
			return 0;
		}

		if ( false === file_put_contents( $path, $markdown ) ) {
			fwrite( STDERR, 'Could not write ' . self::OUTPUT_FILE . ".\n" );
			return 1;
		}

		$undocumented = 0;
		foreach ( $hooks as $hook ) {
			$undocumented += '' === $hook['doc']['description'] ? 1 : 0;
		}

		printf( "Wrote %d hooks to %s (%d without a description).\n", count( $hooks ), self::OUTPUT_FILE, $undocumented );
		return 0;
	}

	/**
	 * Collects every hook, merging those fired from more than one place.
	 *
	 * @return array[] Hooks, keyed and sorted by name.
	 * @throws RuntimeException If a hook has an unexpected name.
	 */
	private function get_hooks() {
		$hooks = array();

		foreach ( $this->get_files() as $file ) {
			foreach ( $this->get_calls( $file ) as $call ) {
				if ( in_array( $call['name'], self::IGNORED_HOOKS, true ) ) {
					continue;
				}

				if ( ! preg_match( '/^([\'"])((?:action_scheduler|pre_as_).*)\1$/', $call['name'], $matches ) ) {
					throw new RuntimeException(
						"Unexpected hook name {$call['name']} in $file:{$call['line']}. Use one of our prefixes, or add it to IGNORED_HOOKS."
					);
				}

				$name    = $matches[2];
				$section = $this->get_section( $file );

				if ( ! isset( $hooks[ $name ] ) ) {
					$hooks[ $name ] = $call + array(
						'files'   => array(),
						'section' => $section,
					);
				} elseif ( $this->score( $call['doc'] ) > $this->score( $hooks[ $name ]['doc'] ) ) {
					// Describe the hook using the most complete docblock, and the call it belongs to.
					$hooks[ $name ] = array_merge( $hooks[ $name ], $call );
				}

				$hooks[ $name ]['files'][ $file ] = $file;
				$hooks[ $name ]['section']        = min( $hooks[ $name ]['section'], $section );
			}
		}

		ksort( $hooks, SORT_STRING );
		return $hooks;
	}

	/**
	 * Lists the PHP files to scan.
	 *
	 * @return string[] Sorted paths, relative to the root.
	 */
	private function get_files() {
		$files = array();

		foreach ( self::SOURCES as $source ) {
			if ( is_file( $this->root . $source ) ) {
				$files[] = $source;
				continue;
			}

			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $this->root . $source, FilesystemIterator::SKIP_DOTS )
			);

			foreach ( $iterator as $file ) {
				if ( 'php' === $file->getExtension() ) {
					$files[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $this->root ) ) );
				}
			}
		}

		// The order must not depend on the filesystem, as it can affect the output.
		sort( $files, SORT_STRING );
		return $files;
	}

	/**
	 * Finds the hooks fired by a file.
	 *
	 * @param string $file Path, relative to the root.
	 * @return array[] Calls, each with the name (as written in the source), function, code, doc and line.
	 */
	private function get_calls( $file ) {
		$tokens   = token_get_all( file_get_contents( $this->root . $file ) );
		$calls    = array();
		$docblock = '';
		$previous = null;

		foreach ( $tokens as $index => $token ) {
			if ( is_array( $token ) && T_WHITESPACE === $token[0] ) {
				continue;
			}

			if ( is_array( $token ) && T_DOC_COMMENT === $token[0] ) {
				$docblock = $token[1];
			} elseif ( in_array( $token, array( ';', '{', '}' ), true ) ) {
				// A docblock only describes the statement that follows it.
				$docblock = '';
			} elseif ( $this->is_hook_call( $tokens, $index, $previous ) ) {
				$call     = $this->read_call( $tokens, $index );
				$calls[]  = $call + array(
					'function' => ltrim( $token[1], '\\' ),
					'doc'      => $this->parse_docblock( $docblock ),
					'line'     => $token[2],
				);
				$docblock = '';
			}

			$previous = $token;
		}

		return $calls;
	}

	/**
	 * Checks if a token is the name of a hook function that is being called.
	 *
	 * @param array             $tokens   All tokens in the file.
	 * @param int               $index    Index of the token.
	 * @param array|string|null $previous The last token before it that is not whitespace.
	 * @return bool
	 */
	private function is_hook_call( $tokens, $index, $previous ) {
		if ( ! is_array( $tokens[ $index ] ) || ! in_array( ltrim( $tokens[ $index ][1], '\\' ), self::HOOK_FUNCTIONS, true ) ) {
			return false;
		}

		// Rule out methods and declarations that share a name with a hook function.
		if ( is_array( $previous ) && in_array( $previous[0], array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ), true ) ) {
			return false;
		}

		$next = $tokens[ $index + 1 ];
		if ( is_array( $next ) && T_WHITESPACE === $next[0] ) {
			$next = $tokens[ $index + 2 ];
		}

		return '(' === $next;
	}

	/**
	 * Reads the hook name and the source code of a call.
	 *
	 * @param array $tokens All tokens in the file.
	 * @param int   $index  Index of the function name.
	 * @return array Name and code.
	 */
	private function read_call( $tokens, $index ) {
		$name  = '';
		$code  = '';
		$depth = 0;
		$count = count( $tokens );

		for ( $i = $index; $i < $count; $i++ ) {
			$text = is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ];

			if ( is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}

			// Calls that span several lines are shown on one.
			$code .= is_array( $tokens[ $i ] ) && T_WHITESPACE === $tokens[ $i ][0] ? ' ' : $text;

			if ( in_array( $text, array( '(', '[' ), true ) ) {
				++$depth;
			} elseif ( in_array( $text, array( ')', ']' ), true ) ) {
				--$depth;

				if ( 0 === $depth ) {
					break;
				}
			} elseif ( ',' === $text && 1 === $depth && '' === $name ) {
				$name = substr( $code, 0, -1 );
			}
		}

		if ( '' === $name ) {
			$name = substr( $code, 0, -1 );
		}

		return array(
			'name' => trim( substr( $name, strpos( $name, '(' ) + 1 ) ),
			'code' => ltrim( preg_replace( '/ {2,}/', ' ', $code ), '\\' ),
		);
	}

	/**
	 * Splits a docblock into its description and tags.
	 *
	 * @param string $docblock The docblock, or an empty string if there is none.
	 * @return array Description, plus the text of each param, since and deprecated tag.
	 */
	private function parse_docblock( $docblock ) {
		$doc = array(
			'description' => '',
			'param'       => array(),
			'since'       => array(),
			'deprecated'  => array(),
		);

		// Pointers to a docblock elsewhere say nothing about the hook.
		if ( preg_match( '/documented in/i', $docblock ) ) {
			return $doc;
		}

		$docblock = preg_replace( '#^/\*\*|\*/$#', '', $docblock );
		$tag      = 'description';

		foreach ( preg_split( '/\R/', $docblock ) as $line ) {
			$line = rtrim( preg_replace( '/^\s*\* ?/', '', $line ) );

			if ( preg_match( '/^@([\w-]+)\s*(.*)$/', $line, $matches ) ) {
				$tag = $matches[1];

				if ( isset( $doc[ $tag ] ) ) {
					$doc[ $tag ][] = $matches[2];
				}
			} elseif ( 'description' === $tag ) {
				$doc['description'] .= $line . "\n";
			} elseif ( isset( $doc[ $tag ] ) && '' !== $line ) {
				$doc[ $tag ][ count( $doc[ $tag ] ) - 1 ] .= ' ' . ltrim( $line );
			}
		}

		$doc['description'] = trim( $doc['description'] );
		return $doc;
	}

	/**
	 * Rates how complete a docblock is.
	 *
	 * @param array $doc Parsed docblock.
	 * @return int
	 */
	private function score( $doc ) {
		return ( '' !== $doc['description'] ? 4 : 0 ) + ( $doc['param'] ? 2 : 0 ) + ( $doc['since'] ? 1 : 0 );
	}

	/**
	 * Finds the section a file belongs to.
	 *
	 * @param string $file Path, relative to the root.
	 * @return int Position of the section.
	 */
	private function get_section( $file ) {
		foreach ( array_values( self::SECTIONS ) as $position => $prefixes ) {
			foreach ( $prefixes as $prefix ) {
				if ( '' === $prefix || 0 === strpos( $file, $prefix ) ) {
					return $position;
				}
			}
		}
	}

	/**
	 * Renders the page.
	 *
	 * @param array[] $hooks Hooks, keyed by name.
	 * @return string
	 */
	private function render( $hooks ) {
		$contents = '';
		$body     = '';

		foreach ( array_keys( self::SECTIONS ) as $position => $title ) {
			$entries = '';

			foreach ( $hooks as $name => $hook ) {
				if ( $position === $hook['section'] ) {
					$entries .= $this->render_hook( $name, $hook );
				}
			}

			if ( '' !== $entries ) {
				$contents .= "- [$title](#" . strtolower( str_replace( ' ', '-', $title ) ) . ")\n";
				$body     .= "\n## $title\n$entries";
			}
		}

		return <<<MARKDOWN
---
description: Reference guide for the action and filter hooks provided by the Action Scheduler job queue for WordPress.
---
<!-- Generated from the source code: do not edit. To change it, edit the docblocks and run `composer run docs:hooks`. -->
<!-- {% raw %} -->
# Hook Reference

Action Scheduler fires the following action and filter hooks, which can be used to observe or change its behavior.

This page is generated from the source code, and describes the current development version: check the version noted for each hook, where there is one, against the version you are using. Some hooks have not been documented yet. They are listed with the code that fires them, which shows the arguments they pass.

$contents$body
<!-- {% endraw %} -->

MARKDOWN;
	}

	/**
	 * Renders a single hook.
	 *
	 * @param string $name Hook name.
	 * @param array  $hook Hook details.
	 * @return string
	 */
	private function render_hook( $name, $hook ) {
		$doc    = $hook['doc'];
		$type   = 0 === strpos( $hook['function'], 'do_action' ) ? 'Action' : 'Filter';
		$output = "\n### `$name`\n\n*$type*";

		foreach ( $doc['deprecated'] as $deprecated ) {
			$output .= "\n\n**Deprecated:** " . $this->escape( $deprecated );
		}

		$output .= "\n\n```php\n{$hook['code']}\n```\n\n";
		$output .= ( '' === $doc['description'] ? '*Not yet documented.*' : $this->escape( $doc['description'] ) ) . "\n";

		if ( $doc['param'] ) {
			$output .= "\nParameters:\n\n";

			foreach ( $doc['param'] as $param ) {
				$output .= $this->render_param( $param );
			}
		}

		if ( $doc['since'] ) {
			$output .= "\nHistory:\n\n";
			usort( $doc['since'], 'version_compare' );

			foreach ( $doc['since'] as $since ) {
				list( $version, $change ) = array_pad( preg_split( '/\s+/', $since, 2 ), 2, '' );

				$output .= "- $version: " . ( '' === $change ? 'Introduced.' : $this->escape( $change ) ) . "\n";
			}
		}

		$links = array();
		foreach ( $hook['files'] as $file ) {
			$links[] = "[$file](" . self::SOURCE_URL . "$file)";
		}

		return $output . "\nSource: " . implode( ', ', $links ) . "\n";
	}

	/**
	 * Renders a parameter as a list item.
	 *
	 * @param string $param Text of the param tag.
	 * @return string
	 */
	private function render_param( $param ) {
		// The type and the name are sometimes swapped around.
		if ( preg_match( '/^(?<type>[^\s$]+)\s+(?<name>\$\w+)\s*(?<text>.*)$/', $param, $matches )
			|| preg_match( '/^(?<name>\$\w+)\s+(?<type>\S+)\s*(?<text>.*)$/', $param, $matches ) ) {
			return rtrim( "- `{$matches['name']}` (`{$matches['type']}`) " . $this->escape( $matches['text'] ) ) . "\n";
		}

		return '- ' . $this->escape( $param ) . "\n";
	}

	/**
	 * Stops text from being treated as HTML. Docblocks may use Markdown, so inline and fenced code is left alone.
	 *
	 * @param string $text Text from a docblock.
	 * @return string
	 */
	private function escape( $text ) {
		$parts = preg_split( '/(```.*?```|`[^`\n]*`)/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE );

		foreach ( $parts as $index => $part ) {
			if ( 0 === $index % 2 ) {
				$parts[ $index ] = str_replace( '<', '&lt;', $part );
			}
		}

		return implode( '', $parts );
	}
}

try {
	exit( ( new ActionScheduler_Hook_Docs_Generator( dirname( __DIR__, 2 ) ) )->run( in_array( '--check', $argv, true ) ) );
} catch ( RuntimeException $exception ) {
	fwrite( STDERR, $exception->getMessage() . "\n" );
	exit( 1 );
}
