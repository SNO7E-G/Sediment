<?php
/**
 * Reading the published Sediment Index.
 *
 * @package Sediment
 */

defined( 'ABSPATH' ) || exit;

/**
 * Looks plugins up in the Index and keeps a compact copy of what it says.
 *
 * Nothing here runs on its own: lookups happen only when an administrator asks
 * for them on the Sediment screen, and the results live in an option that the
 * plugin's uninstall.php removes.
 */
class Sediment_Index {

	/**
	 * Where the dataset is published. JSON data read on the server with
	 * wp_safe_remote_get(), never an asset served to visitors.
	 */
	const BASE_URL = 'https://raw.githubusercontent.com/SNO7E-G/Sediment/index-data/'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- data fetched server-side on an admin's request, not offloaded content.

	/** The option holding lookup results. */
	const OPTION = 'sediment_index_cache';

	/**
	 * A manifest's path in the dataset. The Index files manifests under the
	 * slug's first two characters, because GitHub lists at most 1,000 entries
	 * per directory; this must match IndexCommand::publishedPath() in the
	 * analyzer, and a test there holds the two together.
	 *
	 * @param string $slug Plugin slug.
	 * @return string
	 */
	public static function manifest_path( $slug ) {
		return 'manifests/' . substr( $slug, 0, 2 ) . '/' . $slug . '.json';
	}

	/**
	 * The wordpress.org slug of an installed plugin: its directory. A plugin
	 * that is a single file has no directory and cannot be matched.
	 *
	 * @param string $plugin_file Path relative to the plugins directory.
	 * @return string|null
	 */
	public static function slug_of( $plugin_file ) {
		$slug = dirname( $plugin_file );

		return ( '.' !== $slug && preg_match( '/^[a-z0-9][a-z0-9\-]*$/', $slug ) ) ? $slug : null;
	}

	/**
	 * Everything looked up so far, keyed by slug.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function cached() {
		$cache = get_option( self::OPTION, array() );

		return is_array( $cache ) ? $cache : array();
	}

	/**
	 * Fetch the Index entry for each slug and store a summary of it.
	 *
	 * @param string[] $slugs Plugin slugs to look up.
	 * @return int How many were looked up before the time budget ran out.
	 */
	public static function lookup( array $slugs ) {
		$cache = self::cached();

		// Oldest first, within a time budget a shared host's request limit
		// allows: a site with many plugins finishes over a few clicks instead
		// of timing out on one.
		usort(
			$slugs,
			static function ( $a, $b ) use ( $cache ) {
				return ( isset( $cache[ $a ]['checked'] ) ? $cache[ $a ]['checked'] : 0 ) - ( isset( $cache[ $b ]['checked'] ) ? $cache[ $b ]['checked'] : 0 );
			}
		);
		$deadline = time() + 20;
		$done     = 0;

		foreach ( $slugs as $slug ) {
			if ( time() > $deadline ) {
				break;
			}
			++$done;

			$response = wp_safe_remote_get(
				self::BASE_URL . self::manifest_path( $slug ),
				array(
					'timeout'     => 8,
					'redirection' => 0,
				)
			);

			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			if ( 404 === $code ) {
				$cache[ $slug ] = array(
					'status'  => 'missing',
					'checked' => time(),
				);
				continue;
			}

			$manifest = 200 === $code ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
			$summary  = is_array( $manifest ) ? self::summarize( $manifest ) : null;

			$cache[ $slug ] = null !== $summary
				? $summary + array(
					'status'  => 'found',
					'checked' => time(),
				)
				: array(
					'status'  => 'error',
					'checked' => time(),
				);
		}

		update_option( self::OPTION, $cache, false );

		return $done;
	}

	/**
	 * Keep only what the screen shows. A manifest also carries source lines
	 * for every finding, which would make the stored copy many times larger;
	 * a scan of this site keeps the first, as proof of where a name was found.
	 *
	 * @param array<string, mixed> $manifest A manifest as published.
	 * @param bool                 $proof    Whether to keep each item's first source line, as "at".
	 * @return array<string, mixed>|null Null when it is not a manifest.
	 */
	public static function summarize( array $manifest, $proof = false ) {
		if ( ! isset( $manifest['grade'], $manifest['creates'], $manifest['coverage'] ) || ! is_array( $manifest['creates'] ) ) {
			return null;
		}

		$items = array();
		foreach ( $manifest['creates'] as $group => $entries ) {
			foreach ( (array) $entries as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['key'] ) ) {
					continue;
				}
				$item = array(
					'group'      => (string) $group,
					'key'        => (string) $entry['key'],
					'cleaned'    => ! empty( $entry['cleaned'] ),
					'confidence' => isset( $entry['confidence'] ) ? (string) $entry['confidence'] : '',
				);
				if ( $proof && isset( $entry['sources'][0]['file'], $entry['sources'][0]['line'] ) ) {
					$item['at'] = $entry['sources'][0]['file'] . ':' . $entry['sources'][0]['line'];
				}
				$items[] = $item;
			}
		}

		$cleanup = isset( $manifest['cleanup'] ) && is_array( $manifest['cleanup'] ) ? $manifest['cleanup'] : array();

		return array(
			'version'          => isset( $manifest['plugin']['version'] ) ? (string) $manifest['plugin']['version'] : '',
			'scanned_at'       => isset( $manifest['plugin']['scanned_at'] ) ? (string) $manifest['plugin']['scanned_at'] : '',
			'grade'            => (string) $manifest['grade'],
			'resolution_rate'  => isset( $manifest['coverage']['resolution_rate'] ) ? (float) $manifest['coverage']['resolution_rate'] : 0.0,
			'has_uninstall'    => ! empty( $cleanup['has_uninstall_php'] ) || ! empty( $cleanup['has_uninstall_hook'] ),
			'condition_option' => ! empty( $cleanup['conditional'] ) && isset( $cleanup['condition_option'] ) ? (string) $cleanup['condition_option'] : '',
			'items'            => $items,
		);
	}

	/**
	 * Meta groups and the $wpdb property naming each one's table.
	 */
	const META_TABLES = array(
		'post_meta'    => 'postmeta',
		'user_meta'    => 'usermeta',
		'term_meta'    => 'termmeta',
		'comment_meta' => 'commentmeta',
	);

	/**
	 * Whether each item is in this site's database right now: options,
	 * transients, tables and scheduled events as yes or no, metadata and
	 * wildcard names as a row count. Other types are left out of the result.
	 *
	 * @param array<int, array<string, mixed>> $items    Summarized items.
	 * @param int                              $autoload Set to the bytes of these items that load on every request.
	 * @return array<string, bool|int> "group:key" to presence (or a row count).
	 */
	public static function presence( array $items, &$autoload = 0 ) {
		global $wpdb;

		$autoload = 0;
		$found    = array();
		$names    = array();
		$patterns = array();
		$tables   = array();
		$meta     = array();
		$cron     = null;

		foreach ( $items as $item ) {
			$key = str_replace( '{prefix}', $wpdb->prefix, $item['key'] );
			if ( false !== strpos( $key, '{' ) ) {
				continue; // Another placeholder: the real name is not knowable here.
			}
			$id      = $item['group'] . ':' . $item['key'];
			$exact   = false === strpos( $key, '*' );
			$pattern = '*' === substr( $key, -1 ) && 1 === substr_count( $key, '*' );

			if ( 'options' === $item['group'] || 'transients' === $item['group'] ) {
				$name = 'transients' === $item['group'] ? '_transient_' . $key : $key;
				if ( $exact ) {
					$names[ $id ] = $name;
				} elseif ( $pattern ) {
					$patterns[ $id ] = substr( $name, 0, -1 );
				}
			} elseif ( 'tables' === $item['group'] && $exact ) {
				$tables[ $id ] = $key;
			} elseif ( 'cron' === $item['group'] && $exact ) {
				$cron         = null === $cron ? Sediment_Site::scheduled() : $cron;
				$found[ $id ] = isset( $cron[ $key ] );
			} elseif ( isset( self::META_TABLES[ $item['group'] ] ) && $exact ) {
				$meta[ $item['group'] ][ $id ] = $key;
			}
		}

		$auto    = Sediment_Site::autoload_values();
		$auto_in = implode( ',', array_fill( 0, count( $auto ), '%s' ) );

		if ( $names ) {
			$in = implode( ',', array_fill( 0, count( $names ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a read-only existence check over a list of names, placeholders built above.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes, autoload IN ($auto_in) AS auto FROM {$wpdb->options} WHERE option_name IN ($in)", array_merge( $auto, array_values( $names ) ) ), OBJECT_K );
			foreach ( $names as $id => $name ) {
				$found[ $id ] = isset( $rows[ $name ] );
				if ( $found[ $id ] && $rows[ $name ]->auto ) {
					$autoload += (int) $rows[ $name ]->bytes;
				}
			}
		}

		foreach ( $patterns as $id => $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a read-only count, placeholders built above.
			$row          = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(CASE WHEN autoload IN ($auto_in) THEN LENGTH(option_value) END), 0) AS bytes FROM {$wpdb->options} WHERE option_name LIKE %s", array_merge( $auto, array( $wpdb->esc_like( $prefix ) . '%' ) ) ) );
			$found[ $id ] = $row ? (int) $row->n : 0;
			$autoload    += $row ? (int) $row->bytes : 0;
		}

		foreach ( $tables as $id => $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a read-only existence check.
			$found[ $id ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}

		foreach ( $meta as $group => $keys ) {
			$table = $wpdb->{ self::META_TABLES[ $group ] };
			$in    = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a read-only count on the indexed meta_key column; $table is one of $wpdb's own meta tables, picked from META_TABLES, and the placeholders are built above.
			$counts = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, COUNT(*) AS n FROM {$table} WHERE meta_key IN ($in) GROUP BY meta_key", array_values( $keys ) ), OBJECT_K );
			foreach ( $keys as $id => $key ) {
				$found[ $id ] = isset( $counts[ $key ] ) ? (int) $counts[ $key ]->n : 0;
			}
		}

		return $found;
	}
}
