<?php

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'konformia_token' );
delete_option( 'konformia_land' );
delete_option( 'konformia_job' );
delete_option( 'konformia_last_result' );
delete_option( 'konformia_last_error' );
delete_option( 'konformia_lokale_schriften' );
delete_option( 'konformia_embeds' );
delete_option( 'konformia_bestellknopf' );

require_once ABSPATH . 'wp-admin/includes/file.php';
if ( WP_Filesystem() ) {
	global $wp_filesystem;
	$konformia_upload = wp_upload_dir();
	$wp_filesystem->delete( trailingslashit( $konformia_upload['basedir'] ) . 'konformia-schriften/', true );
}
