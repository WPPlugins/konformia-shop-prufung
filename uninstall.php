<?php
/**
 * Loescht beim Deinstallieren ausschliesslich die eigenen Optionen.
 * Aendert nichts sonst am Shop.
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'konformia_token' );
delete_option( 'konformia_land' );
delete_option( 'konformia_job' );
delete_option( 'konformia_last_result' );
delete_option( 'konformia_last_error' );
