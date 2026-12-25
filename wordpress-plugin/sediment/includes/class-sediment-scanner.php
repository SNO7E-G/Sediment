<?php
/**
 * The quick scan: what a plugin or theme the Index does not cover stores,
 * read from its source on this site.
 *
 * @package Sediment
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads PHP source with PHP's own tokenizer and picks out the WordPress calls
 * that store data, where the name is written out in the code. It never runs,
 * includes or changes a scanned file.
 *
 * It is a quick scan, not the analyzer: it does not follow constants,
 * variables, helper functions or an uninstall hook, so it names less and its
 * results are never graded. The scanning itself (scan_path() and what it
 * calls) uses no WordPress functions, so it can be tested and measured
 * against the full analyzer outside WordPress.
 */
class Sediment_Scanner {

	/** The option holding scan results. */
	const OPTION = 'sediment_scan_cache';

	/** Files read per plugin or theme before the scan stops and says so. */
	const MAX_FILES = 8000;

	/** Larger files are skipped: generated or bundled code, rarely a key. Tokenizing costs about 45 times a file's size in memory. */
	const MAX_BYTES = 600000;

	/** Seconds one request spends scanning before it hands back. */
	const BUDGET = 15;

	/**
	 * Calls that store something: function => array( group, argument holding the name ).
	 */
	const WRITES = array(
		'add_option'                   => array( 'options', 0 ),
		'update_option'                => array( 'options', 0 ),
		'add_site_option'              => array( 'options', 0 ),
		'update_site_option'           => array( 'options', 0 ),
		'add_network_option'           => array( 'options', 1 ),
		'update_network_option'        => array( 'options', 1 ),
		'set_transient'                => array( 'transients', 0 ),
		'set_site_transient'           => array( 'transients', 0 ),
		'wp_schedule_event'            => array( 'cron', 2 ),
		'wp_schedule_single_event'     => array( 'cron', 1 ),
		'as_schedule_single_action'    => array( 'actions', 1 ),
		'as_schedule_recurring_action' => array( 'actions', 2 ),
		'as_schedule_cron_action'      => array( 'actions', 2 ),
		'as_enqueue_async_action'      => array( 'actions', 0 ),
		'add_post_meta'                => array( 'post_meta', 1 ),
		'update_post_meta'             => array( 'post_meta', 1 ),
		'add_user_meta'                => array( 'user_meta', 1 ),
		'update_user_meta'             => array( 'user_meta', 1 ),
		'add_term_meta'                => array( 'term_meta', 1 ),
		'update_term_meta'             => array( 'term_meta', 1 ),
		'add_comment_meta'             => array( 'comment_meta', 1 ),
		'update_comment_meta'          => array( 'comment_meta', 1 ),
		'register_post_type'           => array( 'post_types', 0 ),
		'register_taxonomy'            => array( 'taxonomies', 0 ),
		'add_role'                     => array( 'roles', 0 ),
	);

	/**
	 * Calls that remove something, read in uninstall.php only.
	 */
	const REMOVES = array(
		'delete_option'             => array( 'options', 0 ),
		'delete_site_option'        => array( 'options', 0 ),
		'delete_network_option'     => array( 'options', 1 ),
		'delete_transient'          => array( 'transients', 0 ),
		'delete_site_transient'     => array( 'transients', 0 ),
		'wp_clear_scheduled_hook'   => array( 'cron_clear', 0 ),
		'wp_unschedule_hook'        => array( 'cron', 0 ),
		'as_unschedule_all_actions' => array( 'actions', 0 ),
		'as_unschedule_action'      => array( 'actions', 0 ),
		'delete_post_meta_by_key'   => array( 'post_meta', 0 ),
		'remove_role'               => array( 'roles', 0 ),
	);

	/** Directories the analyzer skips too: bundled libraries, tests and build output, which a plugin is not blamed for. */
	const SKIP_DIRS = array( 'vendor', 'node_modules', 'tests', 'test', 'dist', 'build', '.git', '.github', '.svn' );

	/**
	 * Everything installed on this site that stores data: plugins, must-use
	 * plugins, drop-ins and themes.
	 *
	 * @return array<string, array<string, mixed>> By id, such as "plugin:akismet/akismet.php".
	 */
	public static function targets() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$targets = array();
		foreach ( get_plugins() as $file => $data ) {
			$dir                          = dirname( $file );
			$targets[ 'plugin:' . $file ] = array(
				'kind'    => 'plugin',
				'file'    => (string) $file,
				'name'    => isset( $data['Name'] ) && '' !== $data['Name'] ? (string) $data['Name'] : $file,
				'version' => isset( $data['Version'] ) ? (string) $data['Version'] : '',
				'path'    => WP_PLUGIN_DIR . '/' . ( '.' === $dir ? $file : $dir ),
				'slug'    => Sediment_Index::slug_of( $file ),
				'active'  => is_plugin_active( $file ),
				'parent'  => '',
			);
		}
		foreach ( get_mu_plugins() as $file => $data ) {
			$targets[ 'mu:' . $file ] = array(
				'kind'    => 'mu',
				'name'    => isset( $data['Name'] ) && '' !== $data['Name'] ? (string) $data['Name'] : $file,
				'version' => isset( $data['Version'] ) ? (string) $data['Version'] : '',
				'path'    => WPMU_PLUGIN_DIR . '/' . $file,
				'slug'    => null,
				'active'  => true,
				'parent'  => '',
			);
		}
		foreach ( get_dropins() as $file => $data ) {
			$targets[ 'dropin:' . $file ] = array(
				'kind'    => 'dropin',
				'name'    => $file,
				'version' => '',
				'path'    => WP_CONTENT_DIR . '/' . $file,
				'slug'    => null,
				'active'  => true,
				'parent'  => '',
			);
		}
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$parent                          = $theme->parent();
			$targets[ 'theme:' . $stylesheet ] = array(
				'kind'    => 'theme',
				'name'    => (string) $theme->get( 'Name' ),
				'version' => (string) $theme->get( 'Version' ),
				'path'    => $theme->get_stylesheet_directory(),
				'theme'   => (string) $stylesheet, // "collection/example" for a theme in a subfolder: its theme_mods_ name.
				'slug'    => null,
				'active'  => get_stylesheet() === $stylesheet || get_template() === $stylesheet,
				'parent'  => $parent ? (string) $parent->get( 'Name' ) : '',
			);
		}
		foreach ( $targets as $id => $target ) {
			// Who a stored name belongs to: the slug where there is one, as in the Index.
			$targets[ $id ]['owner'] = null !== $target['slug'] ? $target['slug'] : $id;
		}

		return $targets;
	}

	/**
	 * Scan results so far, by target id.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function cached() {
		$cache = get_option( self::OPTION, array() );

		return is_array( $cache ) ? $cache : array();
	}

	/**
	 * Quick-scan the given targets, on a host where the full analyzer cannot run, oldest result first, within a time budget,
	 * and store what each one stores.
	 *
	 * @param array<string, array<string, mixed>> $targets Targets by id, from targets().
	 * @return int How many were scanned before the budget ran out.
	 */
	public static function scan( array $targets ) {
		$cache = self::cached();
		uasort(
			$targets,
			static function ( $a, $b ) {
				return strcmp( $a['name'], $b['name'] );
			}
		);
		$ids = array_keys( $targets );
		usort(
			$ids,
			static function ( $a, $b ) use ( $cache ) {
				return ( isset( $cache[ $a ]['scanned'] ) ? $cache[ $a ]['scanned'] : 0 ) - ( isset( $cache[ $b ]['scanned'] ) ? $cache[ $b ]['scanned'] : 0 );
			}
		);

		$deadline = microtime( true ) + self::BUDGET;
		$done     = 0;
		foreach ( $ids as $id ) {
			if ( microtime( true ) > $deadline ) {
				break;
			}
			++$done;

			// Saved as failed first: a target that runs out of memory or time
			// then sorts last on the next run instead of blocking every scan.
			$target       = $targets[ $id ];
			$cache[ $id ] = array(
				'status'  => 'error',
				'version' => $target['version'],
				'scanned' => time(),
			);
			update_option( self::OPTION, $cache, false );

			$path = self::inside_roots( $target['path'] );
			if ( null !== $path && function_exists( 'token_get_all' ) ) {
				$cache[ $id ] = self::scan_path( $path, 'theme' === $target['kind'] ? $target['theme'] : '' ) + $cache[ $id ];
				update_option( self::OPTION, $cache, false );
			}
		}

		return $done;
	}

	/**
	 * The real path of a file or directory, if it lies inside a place
	 * WordPress loads code from; null for anything else, so a scan can never
	 * be pointed elsewhere on the server.
	 *
	 * @param string $path A plugin, theme, must-use plugin or drop-in path.
	 * @return string|null
	 */
	public static function inside_roots( $path ) {
		$real = realpath( $path );
		if ( false === $real ) {
			return null;
		}
		$real = wp_normalize_path( $real );
		// get_plugins(), get_mu_plugins() and get_dropins() list files relative
		// to these constants. Themes can live in any registered theme directory,
		// so each theme's own root counts.
		$roots = array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR );
		foreach ( wp_get_themes() as $theme ) {
			$roots[] = $theme->get_theme_root();
		}
		$roots = array_unique( $roots );
		foreach ( $roots as $root ) {
			$root = realpath( $root );
			if ( false !== $root && 0 === strpos( $real, trailingslashit( wp_normalize_path( $root ) ) ) ) {
				return $real;
			}
		}
		// Drop-ins sit directly in wp-content.
		$content = realpath( WP_CONTENT_DIR );
		if ( false !== $content && is_file( $real ) && wp_normalize_path( dirname( $real ) ) === wp_normalize_path( $content ) ) {
			return $real;
		}

		return null;
	}

	/**
	 * Scan one plugin or theme: a directory, or a single file.
	 *
	 * @param string $path       Directory or PHP file.
	 * @param string $stylesheet For a theme, its directory name: its theme_mods_ option is its own.
	 * @return array<string, mixed>
	 */
	public static function scan_path( $path, $stylesheet = '' ) {
		$files     = self::php_files( $path );
		$truncated = count( $files ) > self::MAX_FILES;
		$files     = array_slice( $files, 0, self::MAX_FILES );
		$wanted    = '/\b(?:' . implode( '|', array_keys( self::WRITES ) ) . '|register_uninstall_hook|set_theme_mod)\b|CREATE\s+TABLE/i';

		$items         = array();
		$named         = 0;
		$unnamed       = 0;
		$skipped       = 0;
		$hook          = false;
		$theme_mods    = false;
		$uninstall     = is_dir( $path ) ? $path . '/uninstall.php' : '';
		$has_uninstall = '' !== $uninstall && is_file( $uninstall ) && ! is_link( $uninstall ); // Like every other file read here: never through a link.

		foreach ( $files as $file ) {
			if ( filesize( $file ) > self::MAX_BYTES ) {
				++$skipped;
				continue;
			}
			$source = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local PHP file to tokenize it, never a URL.
			if ( ! preg_match( $wanted, $source ) ) {
				continue;
			}

			foreach ( self::calls( $source, self::WRITES ) as $call ) {
				list( $group, $index ) = self::WRITES[ $call['function'] ];
				$key                   = isset( $call['args'][ $index ] ) ? self::name_of( $call['args'][ $index ] ) : null;
				if ( null === $key ) {
					++$unnamed;
					continue;
				}
				++$named;
				if ( Sediment_Core::owns( $group, $key ) ) {
					continue;
				}
				$id = $group . ':' . $key;
				// An event scheduled with arguments outlives wp_clear_scheduled_hook( $hook ) without them.
				$args          = 'cron' === $group && isset( $call['args'][ $index + 1 ] ) ? $call['args'][ $index + 1 ] : array();
				$items[ $id ] = array(
					'group' => $group,
					'key'   => $key,
					'args'  => ! empty( $items[ $id ]['args'] ) || ! self::is_empty_array( $args ),
				);
			}

			foreach ( self::tables( $source, 'CREATE' ) as $table ) {
				++$named;
				if ( ! Sediment_Core::owns( 'tables', $table ) ) {
					$items[ 'tables:' . $table ] = array(
						'group' => 'tables',
						'key'   => $table,
					);
				}
			}

			$hook       = $hook || false !== stripos( $source, 'register_uninstall_hook' );
			$theme_mods = $theme_mods || false !== stripos( $source, 'set_theme_mod' ) || false !== strpos( $source, '->add_setting' );
		}

		// A theme's Customizer settings land in theme_mods_<its directory>.
		if ( '' !== $stylesheet && $theme_mods ) {
			$items[ 'options:theme_mods_' . $stylesheet ] = array(
				'group' => 'options',
				'key'   => 'theme_mods_' . $stylesheet,
			);
		}

		$removed = array(
			'names'    => array(),
			'prefixes' => array(),
		);
		if ( $has_uninstall ) {
			$removed = self::removals( (string) file_get_contents( $uninstall ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a local PHP file to tokenize it, never a URL.
		}

		$summary = array();
		foreach ( $items as $item ) {
			$summary[] = array(
				'group'      => $item['group'],
				'key'        => $item['key'],
				'cleaned'    => self::is_removed( $item, $removed ),
				'confidence' => 'quick',
			);
		}
		usort(
			$summary,
			static function ( $a, $b ) {
				return strcmp( $a['group'] . ':' . $a['key'], $b['group'] . ':' . $b['key'] );
			}
		);

		return array(
			'status'         => 'scanned',
			'items'          => $summary,
			'named'          => $named,
			'unnamed'        => $unnamed,
			'files'          => count( $files ),
			'skipped'        => $skipped,
			'truncated'      => $truncated,
			'has_uninstall'  => $has_uninstall,
			'uninstall_hook' => $hook,
		);
	}

	/**
	 * PHP files under a directory, or the file itself.
	 *
	 * @param string $path Directory or file.
	 * @return string[]
	 */
	private static function php_files( $path ) {
		if ( is_file( $path ) ) {
			return '.php' === strtolower( substr( $path, -4 ) ) ? array( $path ) : array();
		}
		if ( ! is_dir( $path ) ) {
			return array();
		}

		$files    = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
				static function ( $entry ) {
					return ! $entry->isLink() && ! ( $entry->isDir() && in_array( strtolower( $entry->getFilename() ), self::SKIP_DIRS, true ) );
				}
			),
			RecursiveIteratorIterator::LEAVES_ONLY,
			RecursiveIteratorIterator::CATCH_GET_CHILD // An unreadable folder is skipped, not fatal.
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isFile() && 'php' === strtolower( $entry->getExtension() ) ) {
				$files[] = $entry->getPathname();
				if ( count( $files ) > self::MAX_FILES ) {
					break;
				}
			}
		}
		sort( $files );

		return $files;
	}

	/**
	 * What uninstall.php removes: names by group, and option-name prefixes
	 * deleted with a LIKE.
	 *
	 * @param string $source The file's source.
	 * @return array{names: array<string, array<string, true>>, prefixes: string[]}
	 */
	private static function removals( $source ) {
		$removed = array(
			'names'    => array(),
			'prefixes' => array(),
		);

		foreach ( self::calls( $source, self::REMOVES + array( 'delete_metadata' => array( '', 0 ) ) ) as $call ) {
			if ( 'delete_metadata' === $call['function'] ) {
				// delete_metadata( 'user', 0, 'acme_key', '', true ).
				$type  = isset( $call['args'][0] ) ? self::name_of( $call['args'][0] ) : null;
				$key   = isset( $call['args'][2] ) ? self::name_of( $call['args'][2] ) : null;
				$group = in_array( $type, array( 'post', 'user', 'term', 'comment' ), true ) ? $type . '_meta' : null;
			} else {
				list( $group, $index ) = self::REMOVES[ $call['function'] ];
				$key                   = isset( $call['args'][ $index ] ) ? self::name_of( $call['args'][ $index ] ) : null;
			}
			if ( null !== $group && null !== $key ) {
				$removed['names'][ $group ][ $key ] = true;
			}
		}

		foreach ( self::tables( $source, 'DROP' ) as $table ) {
			$removed['names']['tables'][ $table ] = true;
		}

		if ( preg_match_all( '/option_name\s+LIKE\s+[\'"]([A-Za-z0-9_\-]{3,})%[\'"]/i', $source, $likes ) ) {
			$removed['prefixes'] = array_merge( $removed['prefixes'], $likes[1] );
		}
		if ( preg_match_all( '/esc_like\(\s*[\'"]([A-Za-z0-9_\-]{3,})[\'"]\s*\)\s*\.\s*[\'"]%/', $source, $likes ) ) {
			$removed['prefixes'] = array_merge( $removed['prefixes'], $likes[1] );
		}

		return $removed;
	}

	/**
	 * Whether uninstall.php removes an item.
	 *
	 * @param array<string, mixed>                                                  $item    A found item.
	 * @param array{names: array<string, array<string, true>>, prefixes: string[]} $removed From removals().
	 * @return bool
	 */
	private static function is_removed( array $item, array $removed ) {
		$group = $item['group'];
		$key   = $item['key'];
		if ( isset( $removed['names'][ $group ][ $key ] ) ) {
			return true;
		}
		if ( 'cron' === $group ) {
			return empty( $item['args'] ) && isset( $removed['names']['cron_clear'][ $key ] );
		}
		if ( 'options' !== $group && 'transients' !== $group ) {
			return false;
		}
		// The row name a LIKE matches: transients live as _transient_<key>.
		$row = 'transients' === $group ? '_transient_' . $key : $key;
		foreach ( $removed['prefixes'] as $prefix ) {
			if ( 0 === strpos( rtrim( $row, '*' ), $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Tables named in CREATE TABLE or DROP TABLE statements, with
	 * {prefix} where the code uses the WordPress table prefix.
	 *
	 * @param string $source PHP source.
	 * @param string $verb   CREATE or DROP.
	 * @return string[]
	 */
	private static function tables( $source, $verb ) {
		$prefix = '(?:\{?\$wpdb->(?:base_)?prefix\}?|\{?\$table_prefix\}?|[\'"]\s*\.\s*\$wpdb->(?:base_)?prefix\s*\.\s*[\'"])';
		$guard  = 'CREATE' === $verb ? '(?:IF\s+NOT\s+EXISTS\s+)?' : '(?:IF\s+EXISTS\s+)?';
		if ( ! preg_match_all( '/' . $verb . '\s+TABLE\s+' . $guard . '`?(' . $prefix . ')?([A-Za-z][A-Za-z0-9_]{2,63})\b/i', $source, $matches, PREG_SET_ORDER ) ) {
			return array();
		}

		$tables = array();
		foreach ( $matches as $match ) {
			// Without the prefix, only a name with an underscore: "CREATE TABLE for" is prose.
			if ( '' !== $match[1] || false !== strpos( $match[2], '_' ) ) {
				$tables[] = ( '' !== $match[1] ? '{prefix}' : '' ) . $match[2];
			}
		}

		return array_values( array_unique( $tables ) );
	}

	/**
	 * Calls to the given functions, each with its arguments as token lists.
	 *
	 * @param string                           $source    PHP source.
	 * @param array<string, array{0: string, 1: int}> $functions Function names, as keys.
	 * @return array<int, array{function: string, args: array<int, array<int, mixed>>}>
	 */
	private static function calls( $source, array $functions ) {
		$tokens = token_get_all( $source );
		$count  = count( $tokens );
		$calls  = array();
		$skip   = array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT );
		$before = array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW );
		if ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ) {
			$before[] = T_NULLSAFE_OBJECT_OPERATOR;
		}
		$qualified = defined( 'T_NAME_FULLY_QUALIFIED' ) ? T_NAME_FULLY_QUALIFIED : null;

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) || ( T_STRING !== $token[0] && $qualified !== $token[0] ) ) {
				continue;
			}
			$function = strtolower( ltrim( $token[1], '\\' ) );
			if ( ! isset( $functions[ $function ] ) ) {
				continue;
			}

			// A method, a declaration or a class named like the function is not a call.
			$p = $i - 1;
			while ( $p >= 0 && is_array( $tokens[ $p ] ) && in_array( $tokens[ $p ][0], $skip, true ) ) {
				--$p;
			}
			if ( $p >= 0 && is_array( $tokens[ $p ] ) && in_array( $tokens[ $p ][0], $before, true ) ) {
				continue;
			}
			$n = $i + 1;
			while ( $n < $count && is_array( $tokens[ $n ] ) && in_array( $tokens[ $n ][0], $skip, true ) ) {
				++$n;
			}
			if ( $n >= $count || '(' !== $tokens[ $n ] ) {
				continue;
			}

			$args  = array();
			$arg   = array();
			$depth = 0;
			for ( $k = $n + 1; $k < $count; $k++ ) {
				$t    = $tokens[ $k ];
				$text = is_array( $t ) ? $t[1] : $t;
				if ( '(' === $text || '[' === $text || '{' === $text || '${' === $text ) {
					++$depth;
				} elseif ( ')' === $text || ']' === $text || '}' === $text ) {
					if ( 0 === $depth ) {
						break;
					}
					--$depth;
				} elseif ( ',' === $text && 0 === $depth ) {
					$args[] = $arg;
					$arg    = array();
					continue;
				}
				if ( ! is_array( $t ) || ! in_array( $t[0], $skip, true ) ) {
					$arg[] = $t;
				}
			}
			$args[] = $arg;

			$calls[] = array(
				'function' => $function,
				'args'     => $args,
			);
		}

		return $calls;
	}

	/**
	 * The name an argument spells out: the literal itself, or its fixed start
	 * followed by * when the rest is computed. Null when the source does not
	 * say.
	 *
	 * @param array<int, mixed> $arg The argument's tokens.
	 * @return string|null
	 */
	private static function name_of( array $arg ) {
		if ( ! $arg ) {
			return null;
		}
		$first = $arg[0];

		if ( is_array( $first ) && T_CONSTANT_ENCAPSED_STRING === $first[0] ) {
			$value = self::unquote( $first[1] );
			if ( '' === $value ) {
				return null;
			}
			if ( 1 === count( $arg ) ) {
				return $value;
			}

			return '.' === $arg[1] && strlen( $value ) >= 4 ? $value . '*' : null;
		}

		// "acme_{$id}": the text before the first variable is fixed. Like Sediment_Site::owners(), a prefix
		// shorter than four characters ("wp_") would claim rows that are not the plugin's.
		if ( '"' === $first && isset( $arg[1] ) && is_array( $arg[1] ) && T_ENCAPSED_AND_WHITESPACE === $arg[1][0] && strlen( $arg[1][1] ) >= 4 ) {
			return stripcslashes( $arg[1][1] ) . '*';
		}

		return null;
	}

	/**
	 * Whether an argument is missing or an empty array: array() or [].
	 *
	 * @param array<int, mixed> $arg The argument's tokens.
	 * @return bool
	 */
	private static function is_empty_array( array $arg ) {
		$text = '';
		foreach ( $arg as $token ) {
			$text .= is_array( $token ) ? $token[1] : $token;
		}

		return in_array( strtolower( $text ), array( '', 'array()', '[]' ), true );
	}

	/**
	 * A quoted PHP string literal's value.
	 *
	 * @param string $literal The literal as written, quotes included.
	 * @return string
	 */
	private static function unquote( $literal ) {
		$body = substr( $literal, 1, -1 );

		return "'" === $literal[0]
			? strtr( $body, array( "\\'" => "'", '\\\\' => '\\' ) )
			: stripcslashes( $body );
	}
}
