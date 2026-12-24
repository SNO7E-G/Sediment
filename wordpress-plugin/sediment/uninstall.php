<?php
/**
 * Remove the options this plugin writes, on every site of a network: the
 * lookup and scan results, and what an unfinished scan was holding.
 *
 * @package Sediment
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( is_multisite() ) {
	$sediment_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $sediment_sites as $sediment_site ) {
		switch_to_blog( $sediment_site );
		delete_option( 'sediment_index_cache' );
		delete_option( 'sediment_scan_cache' );
		delete_option( 'sediment_scan_job' );
		delete_option( 'sediment_scan_state' );
		delete_option( 'sediment_scan.lock' );
		restore_current_blog();
	}
} else {
	delete_option( 'sediment_index_cache' );
	delete_option( 'sediment_scan_cache' );
	delete_option( 'sediment_scan_job' );
	delete_option( 'sediment_scan_state' );
	delete_option( 'sediment_scan.lock' );
}
