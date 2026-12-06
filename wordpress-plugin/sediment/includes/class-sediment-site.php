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
	 * Who stores what, from every plugin looked up so far: exact names, and
	 * the fixed start of names that end in a wildcard.
	 *
	 * @param array<string, array<string, mixed>> $cache Looked-up Index entries by slug.
	 * @return array{exact: array<string, string>, prefix: array<string, array<string, string>>}
	 */
	public static function owners( array $cache ) {
		$owners = array(
			'exact'  => array(),
			'prefix' => array(),
		);

		foreach ( $cache as $slug => $entry ) {
			if ( empty( $entry['items'] ) || ! is_array( $entry['items'] ) ) {
				continue;
			}
			foreach ( $entry['items'] as $item ) {
				$key = $item['key'];
				if ( false !== strpos( $key, '{' ) ) {
					continue;
				}
				if ( false === strpos( $key, '*' ) ) {
					$owners['exact'][ $item['group'] . ':' . $key ] = (string) $slug;
				} elseif ( '*' === substr( $key, -1 ) && 1 === substr_count( $key, '*' ) && strlen( $key ) > 4 ) {
					// Short prefixes such as "wp_*" would claim half the database.
					$owners['prefix'][ $item['group'] ][ substr( $key, 0, -1 ) ] = (string) $slug;
				}
			}
		}

		return $owners;
	}

	/**
	 * The slug of the plugin that stores a name, if any looked-up plugin does.
	 *
	 * @param array{exact: array<string, string>, prefix: array<string, array<string, string>>} $owners From owners().
	 * @param string                                                                         $group  Artifact group, such as options or cron.
	 * @param string                                                                         $name   The name as stored.
	 * @return string|null
	 */
	public static function owner( array $owners, $group, $name ) {
		if ( 'options' === $group && preg_match( '/^_transient_(?:timeout_)?(.+)$/', $name, $match ) ) {
			$group = 'transients';
			$name  = $match[1];
		}
		if ( isset( $owners['exact'][ $group . ':' . $name ] ) ) {
			return $owners['exact'][ $group . ':' . $name ];
		}
		if ( isset( $owners['prefix'][ $group ] ) ) {
			foreach ( $owners['prefix'][ $group ] as $prefix => $slug ) {
				if ( 0 === strpos( $name, (string) $prefix ) ) {
					return $slug;
				}
			}
		}

		return null;
	}
}
