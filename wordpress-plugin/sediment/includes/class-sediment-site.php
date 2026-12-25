<?php
/**
 * What is in this site's database, independent of the Index.
 *
 * @package Sediment
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only checks of this site: what autoloads on every request, what is
 * scheduled, and which plugin each of those belongs to as far as the
 * looked-up Index entries can tell.
 */
class Sediment_Site {

	/**
	 * The size at which WordPress's own Site Health starts warning about
	 * autoloaded options (its default since WordPress 6.6).
	 */
	const AUTOLOAD_LIMIT = 800000;

	/**
	 * The autoload column values that mean "loaded on every request".
	 * WordPress 6.6 added on/auto/auto-on next to the older yes.
	 *
	 * @return string[]
	 */
	public static function autoload_values() {
		return function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );
	}

	/**
	 * How many options load on every request, and their combined size.
	 *
	 * @return array{count: int, bytes: int}
	 */
	public static function autoload_total() {
		global $wpdb;

		$auto = self::autoload_values();
		$in   = implode( ',', array_fill( 0, count( $auto ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a read-only sum, placeholders built above.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)), 0) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in)", $auto ) );

		return array(
			'count' => $row ? (int) $row->n : 0,
			'bytes' => $row ? (int) $row->bytes : 0,
		);
	}

	/**
	 * The largest options that load on every request.
	 *
	 * @param int $limit How many to return.
	 * @return array<int, array{name: string, bytes: int}>
	 */
	public static function largest_autoloaded( $limit = 10 ) {
		global $wpdb;

		$auto = self::autoload_values();
		$in   = implode( ',', array_fill( 0, count( $auto ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a read-only listing, placeholders built above.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE autoload IN ($in) ORDER BY bytes DESC LIMIT %d", array_merge( $auto, array( (int) $limit ) ) ) );

		$largest = array();
		foreach ( (array) $rows as $row ) {
			$largest[] = array(
				'name'  => (string) $row->option_name,
				'bytes' => (int) $row->bytes,
			);
		}

		return $largest;
	}

	/**
	 * Every scheduled hook, once, with when it next runs and whether anything
	 * on this site is listening for it right now.
	 *
	 * @return array<string, array{hook: string, next: int, count: int, schedule: string, listening: bool}>
	 */
	public static function scheduled() {
		$hooks = array();
		$cron  = _get_cron_array();

		foreach ( is_array( $cron ) ? $cron : array() as $timestamp => $events ) {
			foreach ( (array) $events as $hook => $instances ) {
				$hook = (string) $hook;
				if ( ! isset( $hooks[ $hook ] ) ) {
					$hooks[ $hook ] = array(
						'hook'      => $hook,
						'next'      => (int) $timestamp,
						'count'     => 0,
						'schedule'  => '',
						'listening' => false !== has_action( $hook ),
					);
				}
				foreach ( (array) $instances as $instance ) {
					++$hooks[ $hook ]['count'];
					if ( '' === $hooks[ $hook ]['schedule'] && ! empty( $instance['schedule'] ) ) {
						$hooks[ $hook ]['schedule'] = (string) $instance['schedule'];
					}
				}
				$hooks[ $hook ]['next'] = min( $hooks[ $hook ]['next'], (int) $timestamp );
			}
		}

		return $hooks;
	}

	/**
	 * A plugin has to have this many names in a family before the family says
	 * anything, and this share of everything known to be in it.
	 *
	 * Measured on simulated sites drawn from 4,300 published plugins, hiding one
	 * name at a time: the right plugin for 84 in 100, the wrong one for 1 in
	 * 1,000. With its real owner not installed, a name was claimed 10 times in
	 * 1,000, nearly all by add-ons that borrow another plugin's name.
	 */
	const FAMILY_NAMES = 3;
	const FAMILY_SHARE = 0.9;

	/** How many option names one page view reads. A database with more shows fewer likely owners. */
	const MAX_NAMES = 20000;

	/** Groups whose names are chosen by their plugin, and so show what it calls its things. */
	const NAMED_GROUPS = array( 'options', 'transients', 'tables', 'cron', 'post_meta', 'user_meta', 'term_meta', 'comment_meta', 'post_types', 'taxonomies', 'roles' );

	/**
	 * Who stores what, from everything looked up or scanned so far: exact
	 * names, names registered as settings, the fixed start of names that end in
	 * a wildcard, and the families of names each owner uses.
	 *
	 * @param array<string, array<string, mixed>> $entries Looked-up or scanned entries by owner: a slug, or a target id.
	 * @return array{exact: array<string, string[]>, setting: array<string, string[]>, prefix: array<string, array<string, string[]>>, family: array<string, array<string, int>>}
	 */
	public static function owners( array $entries ) {
		$owners = array(
			'exact'   => array(),
			'setting' => array(),
			'prefix'  => array(),
			'family'  => array(),
		);

		foreach ( $entries as $id => $entry ) {
			$id    = (string) $id;
			$names = array();
			foreach ( ! empty( $entry['items'] ) && is_array( $entry['items'] ) ? $entry['items'] : array() as $item ) {
				$key = $item['key'];
				if ( false !== strpos( str_replace( '{prefix}', '', $key ), '{' ) || Sediment_Core::owns( $item['group'], $key ) ) {
					continue;
				}
				if ( in_array( $item['group'], self::NAMED_GROUPS, true ) ) {
					$names[ $key ] = true;
				}
				if ( false === strpos( $key, '*' ) ) {
					$owners['exact'][ $item['group'] . ':' . $key ][] = $id;
				} elseif ( '*' === substr( $key, -1 ) && 1 === substr_count( $key, '*' ) && strlen( $key ) > 4 ) {
					// Short prefixes such as "wp_*" would claim half the database.
					$owners['prefix'][ $item['group'] ][ substr( $key, 0, -1 ) ][] = $id;
				}
			}
			foreach ( ! empty( $entry['settings'] ) && is_array( $entry['settings'] ) ? $entry['settings'] : array() as $key ) {
				$names[ $key ]              = true;
				$owners['setting'][ $key ][] = $id;
			}
			foreach ( array_keys( $names ) as $key ) {
				foreach ( self::families( (string) $key ) as $family ) {
					$owners['family'][ $family ][ $id ] = 1 + ( isset( $owners['family'][ $family ][ $id ] ) ? $owners['family'][ $family ][ $id ] : 0 );
				}
			}
		}

		return $owners;
	}

	/**
	 * Whose a stored name is, if anything known says so. Certain when code
	 * names it outright; likely when the code names only its start, registers
	 * it as a setting, or uses a family of names nobody else here does. Two
	 * plugins with an equal claim make it nobody's.
	 *
	 * @param array<string, array<string, mixed>> $owners From owners().
	 * @param string                              $group  Artifact group, such as options or cron.
	 * @param string                              $name   The name as stored, with {prefix} for a table prefix.
	 * @return array{id: string, likely: string, start: string, count: int}|null Likely is "" when certain, else "prefix", "setting" or "family".
	 */
	public static function owner( array $owners, $group, $name ) {
		if ( 'options' === $group && preg_match( '/^_transient_(?:timeout_)?(.+)$/', $name, $match ) ) {
			$group = 'transients';
			$name  = $match[1];
		}
		if ( Sediment_Core::owns( $group, $name ) ) {
			return null;
		}

		if ( isset( $owners['exact'][ $group . ':' . $name ] ) ) {
			return self::claim( $owners['exact'][ $group . ':' . $name ], '' );
		}
		if ( 'options' === $group && isset( $owners['setting'][ $name ] ) ) {
			return self::claim( $owners['setting'][ $name ], 'setting' );
		}

		$longest = '';
		foreach ( isset( $owners['prefix'][ $group ] ) ? $owners['prefix'][ $group ] : array() as $prefix => $ids ) {
			if ( strlen( (string) $prefix ) > strlen( $longest ) && 0 === strpos( $name, (string) $prefix ) ) {
				$longest = (string) $prefix;
			}
		}
		if ( '' !== $longest ) {
			$claim = self::claim( $owners['prefix'][ $group ][ $longest ], 'prefix', $longest );
			if ( count( self::words( $longest ) ) > 1 || null === $claim ) {
				return $claim;
			}
			// "shop_*" would claim everything under one word on the strength of
			// one line, which may be an add-on's: the family has to agree.
			$family = self::family( $owners, $name );

			return null !== $family && $family['id'] === $claim['id'] ? $claim : null;
		}

		return self::family( $owners, $name );
	}

	/**
	 * Whose family of names this one is in.
	 *
	 * @param array<string, array<string, mixed>> $owners From owners().
	 * @param string                              $name   The name as stored.
	 * @return array{id: string, likely: string, start: string, count: int}|null
	 */
	private static function family( array $owners, $name ) {

		// From the longest family the name could be in to the shortest; the
		// first one anybody uses often enough decides.
		foreach ( array_reverse( self::families( $name ) ) as $family ) {
			if ( ! isset( $owners['family'][ $family ] ) ) {
				continue;
			}
			$counts = $owners['family'][ $family ];
			$most   = max( $counts );
			if ( $most / array_sum( $counts ) < self::FAMILY_SHARE ) {
				return null;
			}
			if ( $most >= self::FAMILY_NAMES ) {
				return self::claim( array( (string) array_search( $most, $counts, true ) ), 'family', $family, $most );
			}
		}

		return null;
	}

	/**
	 * Whether a stored name is WordPress's own.
	 *
	 * @param string $group Artifact group, such as options or cron.
	 * @param string $name  The name as stored.
	 * @return bool
	 */
	public static function is_core( $group, $name ) {
		global $wpdb;

		return Sediment_Core::owns( $group, $name )
			|| ( 'options' === $group && $wpdb->prefix . 'user_roles' === $name ); // The one core option named after the table prefix.
	}

	/**
	 * One owner's claim, or null when several have the same one.
	 *
	 * @param string[] $ids    Owners with this claim.
	 * @param string   $likely What makes it likely, or "" when it is certain.
	 * @param string   $start  The start of the name the claim rests on.
	 * @param int      $count  Names of the owner that share it.
	 * @return array{id: string, likely: string, start: string, count: int}|null
	 */
	private static function claim( array $ids, $likely, $start = '', $count = 0 ) {
		$ids = array_unique( $ids );

		return 1 === count( $ids ) ? array(
			'id'     => reset( $ids ),
			'likely' => $likely,
			'start'  => $start,
			'count'  => $count,
		) : null;
	}

	/**
	 * The families a name belongs to, shortest first: "acme_shop_rate" is in
	 * "acme_", "acme_shop_" and "acme_shop_rate_". Read in whole words, so
	 * "acme" says nothing about "acmes_thing". None when it starts with a word
	 * WordPress uses for its own data, such as "wp" or "theme".
	 *
	 * @param string $name A stored name, or one ending in a wildcard.
	 * @return string[]
	 */
	private static function families( $name ) {
		static $common = null;

		if ( null === $common ) {
			$common = array();
			foreach ( Sediment_Core::NAMES as $names ) {
				foreach ( array_keys( $names ) as $core ) {
					$words = self::words( (string) $core );
					if ( $words ) {
						$common[ $words[0] ] = true;
					}
				}
			}
		}

		$words = self::words( rtrim( $name, '*' ) );
		if ( '*' === substr( $name, -1 ) && ! preg_match( '#[_\-.:/ ]\*$#', $name ) ) {
			array_pop( $words ); // "acme_ca*" may be cut in the middle of a word.
		}
		if ( ! $words || isset( $common[ $words[0] ] ) ) {
			return array();
		}

		$families = array();
		$family   = '';
		foreach ( $words as $word ) {
			$family    .= $word . '_';
			$families[] = $family;
		}

		return $families;
	}

	/**
	 * A name's words, without the parts WordPress puts in front of it.
	 *
	 * @param string $name A stored name.
	 * @return string[]
	 */
	private static function words( $name ) {
		$name = (string) preg_replace( '/^(?:\{prefix\}|widget_|_+)+/', '', strtolower( $name ) );

		return (array) preg_split( '#[_\-.:/ ]+#', $name, -1, PREG_SPLIT_NO_EMPTY );
	}

	/**
	 * The names stored on this site that a plugin could have chosen: options
	 * other than transients, tables, and scheduled hooks.
	 *
	 * @return array<int, array{group: string, name: string}>
	 */
	private static function stored() {
		global $wpdb;

		$stored = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a read-only listing of names.
		$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s LIMIT %d", $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%', self::MAX_NAMES ) );
		foreach ( $options as $name ) {
			$stored[] = array(
				'group' => 'options',
				'name'  => (string) $name,
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a read-only listing of names.
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) );
		foreach ( $tables as $name ) {
			$stored[] = array(
				'group' => 'tables',
				'name'  => '{prefix}' . substr( (string) $name, strlen( $wpdb->prefix ) ),
			);
		}
		foreach ( array_keys( self::scheduled() ) as $name ) {
			$stored[] = array(
				'group' => 'cron',
				'name'  => (string) $name,
			);
		}

		return $stored;
	}

	/**
	 * Names in this site's database that are likely an owner's although its
	 * code never spells them out. Names it does spell out, in full or up to a
	 * wildcard, are among its items already.
	 *
	 * @param array<string, array<string, mixed>> $owners From owners().
	 * @return array<string, array<int, array{group: string, key: string, claim: array{id: string, likely: string, start: string, count: int}}>> By owner.
	 */
	public static function likely( array $owners ) {
		$likely = array();
		foreach ( $owners['family'] || $owners['setting'] ? self::stored() : array() as $row ) {
			$claim = self::owner( $owners, $row['group'], $row['name'] );
			if ( null !== $claim && in_array( $claim['likely'], array( 'setting', 'family' ), true ) ) {
				$likely[ $claim['id'] ][] = array(
					'group' => $row['group'],
					'key'   => $row['name'],
					'claim' => $claim,
				);
			}
		}

		return $likely;
	}
}
