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
 * for them on the Tools screen, and the results live in one option that the
 * plugin's uninstall.php removes.
 */
class Sediment_Index {

	/**
	 * Where the dataset is published. JSON data read on the server with
	 * wp_safe_remote_get(), never an asset served to visitors.
	 */
	const BASE_URL = 'https://raw.githubusercontent.com/SNO7E-G/Sediment/index-data/'; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- data fetched server-side on an admin's request, not offloaded content.

	/** The one option this plugin writes. */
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
	 * for every finding, which would make the stored copy many times larger.
	 *
	 * @param array<string, mixed> $manifest A manifest as published.
	 * @return array<string, mixed>|null Null when it is not a manifest.
	 */
	public static function summarize( array $manifest ) {
		if ( ! isset( $manifest['grade'], $manifest['creates'], $manifest['coverage'] ) || ! is_array( $manifest['creates'] ) ) {
			return null;
		}

		$items = array();
		foreach ( $manifest['creates'] as $group => $entries ) {
			foreach ( (array) $entries as $entry ) {
				if ( ! is_array( $entry ) || ! isset( $entry['key'] ) ) {
					continue;
				}
				$items[] = array(
					'group'      => (string) $group,
					'key'        => (string) $entry['key'],
					'cleaned'    => ! empty( $entry['cleaned'] ),
					'confidence' => isset( $entry['confidence'] ) ? (string) $entry['confidence'] : '',
				);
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
	 * For options and tables, whether each is in this site's database right
	 * now. Other types are not checked and are left out of the result.
	 *
	 * @param array<int, array<string, mixed>> $items Summarized items.
	 * @return array<string, bool|int> "group:key" to presence (or a row count for a pattern).
	 */
	public static function presence( array $items ) {
		global $wpdb;

		$found    = array();
		$options  = array();
		$patterns = array();
		$tables   = array();

		foreach ( $items as $item ) {
			$key = str_replace( '{prefix}', $wpdb->prefix, $item['key'] );
			if ( false !== strpos( $key, '{' ) ) {
				continue; // Another placeholder: the real name is not knowable here.
			}
			if ( 'options' === $item['group'] ) {
				if ( '*' === substr( $key, -1 ) && 1 === substr_count( $key, '*' ) ) {
					$patterns[ $item['key'] ] = substr( $key, 0, -1 );
				} elseif ( false === strpos( $key, '*' ) ) {
					$options[ $item['key'] ] = $key;
				}
			} elseif ( 'tables' === $item['group'] && false === strpos( $key, '*' ) ) {
				$tables[ $item['key'] ] = $key;
			}
		}

		if ( $options ) {
			$placeholders = implode( ',', array_fill( 0, count( $options ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a read-only existence check over a list of names.
			$present = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name IN ($placeholders)", array_values( $options ) ) );
			foreach ( $options as $original => $key ) {
				$found[ 'options:' . $original ] = in_array( $key, $present, true );
			}
		}

		foreach ( $patterns as $original => $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a read-only count.
			$found[ 'options:' . $original ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) );
		}

		foreach ( $tables as $original => $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a read-only existence check.
			$found[ 'tables:' . $original ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}

		return $found;
	}
}
