<?php
/**
 * Plugin Name: Konformia Shop-Prüfung
 * Plugin URI: https://konformia.at/wordpress
 * Description: Prüft kostenlos auf konformia.at: Impressum, Rechtstexte, Tracking vor Einwilligung, Preisangaben, Zahlungsanbieter, Barrierefreiheit und Dark Patterns, direkt im wp-admin ausgelöst.
 * Version: 1.3.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Konformia
 * Author URI: https://konformia.at
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: konformia-shop-prufung
 */

defined( 'ABSPATH' ) || exit;

define( 'KONFORMIA_API_BASE', 'https://konformia.at' );
define( 'KONFORMIA_POLL_INTERVAL_MS', 2500 );
define( 'KONFORMIA_POLL_MAX', 120 );

function konformia_generate_token() {
	if ( function_exists( 'random_bytes' ) ) {
		try {
			return bin2hex( random_bytes( 32 ) );
		} catch ( Exception $e ) {
			return wp_generate_password( 64, false, false );
		}
	}
	return wp_generate_password( 64, false, false );
}

function konformia_activate() {
	if ( false === get_option( 'konformia_token' ) ) {
		add_option( 'konformia_token', konformia_generate_token() );
	}
	if ( false === get_option( 'konformia_land' ) ) {
		add_option( 'konformia_land', 'AT' );
	}
}
register_activation_hook( __FILE__, 'konformia_activate' );

function konformia_rest_verify( WP_REST_Request $request ) {
	$token = get_option( 'konformia_token' );
	if ( empty( $token ) || ! is_string( $token ) ) {
		return new WP_Error( 'konformia_no_token', __( 'Kein Geheimnis vorhanden.', 'konformia-shop-prufung' ), array( 'status' => 500 ) );
	}
	return rest_ensure_response( array( 'token' => $token ) );
}

function konformia_register_rest_routes() {
	register_rest_route(
		'konformia/v1',
		'/verify',
		array(
			'methods'             => WP_REST_Server::READABLE,
			'callback'            => 'konformia_rest_verify',
			'permission_callback' => '__return_true',
		)
	);
}
add_action( 'rest_api_init', 'konformia_register_rest_routes' );

function konformia_register_admin_page() {
	$hook = add_management_page(
		__( 'Konformia Shop-Prüfung', 'konformia-shop-prufung' ),
		__( 'Shop prüfen', 'konformia-shop-prufung' ),
		'manage_options',
		'konformia',
		'konformia_render_admin_page'
	);

	add_action(
		'admin_enqueue_scripts',
		function ( $current_hook ) use ( $hook ) {
			if ( $current_hook !== $hook ) {
				return;
			}
			konformia_enqueue_admin_assets();
		}
	);
}
add_action( 'admin_menu', 'konformia_register_admin_page' );

function konformia_enqueue_admin_assets() {
	$job = get_option( 'konformia_job', '' );

	wp_enqueue_script(
		'konformia-admin',
		plugins_url( 'assets/konformia-admin.js', __FILE__ ),
		array(),
		'1.3.0',
		true
	);

	wp_localize_script(
		'konformia-admin',
		'konformiaAdmin',
		array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'konformia_poll_action' ),
			'job'       => is_string( $job ) ? $job : '',
			'interval'  => KONFORMIA_POLL_INTERVAL_MS,
			'maxPolls'  => KONFORMIA_POLL_MAX,
			'i18n'      => array(
				'dauert' => __( 'Das dauert länger als erwartet. Bitte laden Sie diese Seite in Kürze neu.', 'konformia-shop-prufung' ),
			),
		)
	);
}

function konformia_save_result( array $body, $land ) {
	$zahlen_raw = isset( $body['zahlen'] ) && is_array( $body['zahlen'] ) ? $body['zahlen'] : null;

	$seiten = array();
	if ( isset( $body['seiten'] ) && is_array( $body['seiten'] ) ) {
		foreach ( array_slice( $body['seiten'], 0, 10 ) as $s ) {
			if ( is_array( $s ) && ! empty( $s['url'] ) && ! empty( $s['dokument'] ) ) {
				$seiten[] = array(
					'dokument' => sanitize_text_field( $s['dokument'] ),
					'url'      => esc_url_raw( $s['url'] ),
					'offen'    => isset( $s['offen'] ) ? absint( $s['offen'] ) : 0,
				);
			}
		}
	}

	update_option(
		'konformia_last_result',
		array(
			'href'    => isset( $body['href'] ) ? esc_url_raw( $body['href'] ) : '',
			'zahlen'  => null === $zahlen_raw ? null : array(
				'rot'        => isset( $zahlen_raw['rot'] ) ? absint( $zahlen_raw['rot'] ) : 0,
				'gelb'       => isset( $zahlen_raw['gelb'] ) ? absint( $zahlen_raw['gelb'] ) : 0,
				'gruen'      => isset( $zahlen_raw['gruen'] ) ? absint( $zahlen_raw['gruen'] ) : 0,
				'unpruefbar' => isset( $zahlen_raw['unpruefbar'] ) ? absint( $zahlen_raw['unpruefbar'] ) : 0,
			),
			'seiten'  => $seiten,
			'hinweis' => isset( $body['hinweis'] ) ? sanitize_text_field( $body['hinweis'] ) : '',
			'land'    => sanitize_text_field( $land ),
			'zeit'    => time(),
		)
	);
}

function konformia_redirect_to_page() {
	wp_safe_redirect( admin_url( 'tools.php?page=konformia' ) );
	exit;
}

function konformia_handle_scan_submit() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'konformia_scan_action', 'konformia_scan_nonce' );

	$land = isset( $_POST['konformia_land'] ) ? sanitize_text_field( wp_unslash( $_POST['konformia_land'] ) ) : 'AT';
	if ( ! in_array( $land, array( 'AT', 'DE' ), true ) ) {
		$land = 'AT';
	}
	update_option( 'konformia_land', $land );

	$token = get_option( 'konformia_token' );
	if ( empty( $token ) ) {
		$token = konformia_generate_token();
		update_option( 'konformia_token', $token );
	}

	$site = wp_parse_url( home_url(), PHP_URL_HOST );
	$site = $site ? sanitize_text_field( $site ) : '';

	if ( empty( $site ) ) {
		update_option( 'konformia_last_error', __( 'Die Shop-Adresse konnte nicht ermittelt werden.', 'konformia-shop-prufung' ) );
		konformia_redirect_to_page();
	}

	$response = wp_remote_post(
		KONFORMIA_API_BASE . '/api/scan',
		array(
			'timeout' => 15,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode(
				array(
					'site'  => $site,
					'land'  => $land,
					'token' => $token,
				)
			),
		)
	);

	if ( is_wp_error( $response ) ) {
		update_option( 'konformia_last_error', __( 'Die Verbindung zu konformia.at ist fehlgeschlagen. Bitte später erneut versuchen.', 'konformia-shop-prufung' ) );
		delete_option( 'konformia_job' );
		konformia_redirect_to_page();
	}

	$code = wp_remote_retrieve_response_code( $response );
	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( 202 === $code && is_array( $body ) && ! empty( $body['job'] ) ) {
		update_option( 'konformia_job', sanitize_text_field( $body['job'] ) );
		delete_option( 'konformia_last_error' );
	} elseif ( 200 === $code && is_array( $body ) && isset( $body['status'] ) && 'fertig' === $body['status'] ) {
		konformia_save_result( $body, $land );
		delete_option( 'konformia_job' );
		delete_option( 'konformia_last_error' );
	} elseif ( is_array( $body ) && ! empty( $body['fehler'] ) ) {
		update_option( 'konformia_last_error', sanitize_text_field( $body['fehler'] ) );
		delete_option( 'konformia_job' );
	} else {
		update_option( 'konformia_last_error', __( 'Unerwartete Antwort von konformia.at. Bitte später erneut versuchen.', 'konformia-shop-prufung' ) );
		delete_option( 'konformia_job' );
	}

	konformia_redirect_to_page();
}
add_action( 'admin_post_konformia_scan', 'konformia_handle_scan_submit' );

function konformia_handle_poll() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'meldung' => __( 'Keine Berechtigung.', 'konformia-shop-prufung' ) ), 403 );
	}
	check_ajax_referer( 'konformia_poll_action', 'nonce' );

	$job        = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '';
	$stored_job = get_option( 'konformia_job', '' );

	if ( empty( $job ) || empty( $stored_job ) || $job !== $stored_job ) {
		wp_send_json_success( array( 'status' => 'fehler' ) );
	}

	$response = wp_remote_get( KONFORMIA_API_BASE . '/api/scan/' . rawurlencode( $job ), array( 'timeout' => 15 ) );

	if ( is_wp_error( $response ) ) {
		wp_send_json_success(
			array(
				'status'  => 'laeuft',
				'schritt' => __( 'Verbindung wird erneut versucht ...', 'konformia-shop-prufung' ),
			)
		);
	}

	$code = wp_remote_retrieve_response_code( $response );

	if ( 404 === $code ) {
		delete_option( 'konformia_job' );
		update_option( 'konformia_last_error', __( 'Der Auftrag ist nicht mehr bekannt. Bitte erneut prüfen.', 'konformia-shop-prufung' ) );
		wp_send_json_success( array( 'status' => 'fehler' ) );
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( ! is_array( $body ) || empty( $body['status'] ) ) {
		delete_option( 'konformia_job' );
		update_option( 'konformia_last_error', __( 'Unerwartete Antwort von konformia.at.', 'konformia-shop-prufung' ) );
		wp_send_json_success( array( 'status' => 'fehler' ) );
	}

	if ( 'laeuft' === $body['status'] ) {
		$schritt = isset( $body['schritt'] ) ? sanitize_text_field( $body['schritt'] ) : '';
		wp_send_json_success(
			array(
				'status'  => 'laeuft',
				'schritt' => $schritt,
			)
		);
	}

	if ( 'fertig' === $body['status'] ) {
		konformia_save_result( $body, get_option( 'konformia_land', 'AT' ) );
		delete_option( 'konformia_job' );
		wp_send_json_success( array( 'status' => 'fertig' ) );
	}

	$meldung = isset( $body['meldung'] ) ? sanitize_text_field( $body['meldung'] ) : __( 'Die Prüfung ist fehlgeschlagen.', 'konformia-shop-prufung' );
	update_option( 'konformia_last_error', $meldung );
	delete_option( 'konformia_job' );
	wp_send_json_success( array( 'status' => 'fehler' ) );
}
add_action( 'wp_ajax_konformia_poll', 'konformia_handle_poll' );

function konformia_schriften_dir() {
	$upload = wp_upload_dir();
	return array(
		'pfad' => trailingslashit( $upload['basedir'] ) . 'konformia-schriften/',
		'url'  => trailingslashit( $upload['baseurl'] ) . 'konformia-schriften/',
	);
}

function konformia_ist_google_css( $src ) {
	$host = wp_parse_url( $src, PHP_URL_HOST );
	$pfad = wp_parse_url( $src, PHP_URL_PATH );
	return 'fonts.googleapis.com' === $host && in_array( $pfad, array( '/css', '/css2' ), true );
}

function konformia_schriften_src( $src ) {
	if ( ! get_option( 'konformia_lokale_schriften' ) || ! is_string( $src ) ) {
		return $src;
	}
	$voll = 0 === strpos( $src, '//' ) ? 'https:' . $src : $src;
	if ( ! konformia_ist_google_css( $voll ) ) {
		return $src;
	}
	$key = md5( $voll );
	$dir = konformia_schriften_dir();
	if ( file_exists( $dir['pfad'] . $key . '.css' ) ) {
		return $dir['url'] . $key . '.css';
	}
	if ( ! get_transient( 'konformia_schriften_' . $key ) ) {
		set_transient( 'konformia_schriften_' . $key, 1, HOUR_IN_SECONDS );
		wp_schedule_single_event( time(), 'konformia_schriften_bauen', array( $voll ) );
	}
	return $src;
}
add_filter( 'style_loader_src', 'konformia_schriften_src', 20 );

function konformia_schriften_bauen( $src ) {
	if ( ! konformia_ist_google_css( $src ) ) {
		return;
	}
	$ua       = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';
	$response = wp_remote_get(
		$src,
		array(
			'timeout'    => 15,
			'user-agent' => $ua,
		)
	);
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return;
	}
	$css = wp_remote_retrieve_body( $response );
	if ( ! preg_match_all( '#url\((https://fonts\.gstatic\.com/[^)\s]+)\)#', $css, $treffer ) ) {
		return;
	}

	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( ! WP_Filesystem() ) {
		return;
	}
	global $wp_filesystem;
	$dir = konformia_schriften_dir();
	if ( ! wp_mkdir_p( $dir['pfad'] ) ) {
		return;
	}

	foreach ( array_slice( array_unique( $treffer[1] ), 0, 120 ) as $font_url ) {
		$endung = strtolower( pathinfo( wp_parse_url( $font_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $endung, array( 'woff2', 'woff', 'ttf' ), true ) ) {
			return;
		}
		$name = md5( $font_url ) . '.' . $endung;
		if ( ! file_exists( $dir['pfad'] . $name ) ) {
			$datei = wp_remote_get( $font_url, array( 'timeout' => 15 ) );
			if ( is_wp_error( $datei ) || 200 !== wp_remote_retrieve_response_code( $datei ) ) {
				return;
			}
			$wp_filesystem->put_contents( $dir['pfad'] . $name, wp_remote_retrieve_body( $datei ), FS_CHMOD_FILE );
		}
		$css = str_replace( $font_url, $dir['url'] . $name, $css );
	}
	$wp_filesystem->put_contents( $dir['pfad'] . md5( $src ) . '.css', $css, FS_CHMOD_FILE );
}
add_action( 'konformia_schriften_bauen', 'konformia_schriften_bauen' );

function konformia_schriften_hints( $urls, $relation ) {
	if ( ! get_option( 'konformia_lokale_schriften' ) || ! in_array( $relation, array( 'preconnect', 'dns-prefetch' ), true ) ) {
		return $urls;
	}
	return array_values(
		array_filter(
			$urls,
			function ( $u ) {
				$href = is_array( $u ) ? ( $u['href'] ?? '' ) : $u;
				return false === strpos( (string) $href, 'fonts.gstatic.com' ) && false === strpos( (string) $href, 'fonts.googleapis.com' );
			}
		)
	);
}
add_filter( 'wp_resource_hints', 'konformia_schriften_hints', 20, 2 );

function konformia_schriften_leeren() {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( WP_Filesystem() ) {
		global $wp_filesystem;
		$dir = konformia_schriften_dir();
		$wp_filesystem->delete( $dir['pfad'], true );
	}
}

function konformia_handle_schriften_submit() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'konformia_schriften_action', 'konformia_schriften_nonce' );
	$an = isset( $_POST['konformia_schriften'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['konformia_schriften'] ) );
	update_option( 'konformia_lokale_schriften', $an ? 1 : 0 );
	if ( ! $an ) {
		konformia_schriften_leeren();
	}
	konformia_redirect_to_page();
}
add_action( 'admin_post_konformia_schriften', 'konformia_handle_schriften_submit' );

function konformia_render_schriften() {
	$an     = (bool) get_option( 'konformia_lokale_schriften' );
	$dir    = konformia_schriften_dir();
	$fertig = is_dir( $dir['pfad'] ) ? count( (array) glob( $dir['pfad'] . '*.css' ) ) : 0;

	echo '<div class="card" style="max-width:640px;">';
	echo '<h2>' . esc_html__( 'Google Fonts lokal laden', 'konformia-shop-prufung' ) . '</h2>';
	echo '<p>' . esc_html__( 'Lädt Ihr Theme Schriften von Google, geht dabei die IP-Adresse jeder Besucherin an Google, schon vor der Einwilligung. Eingeschaltet kopiert das Plugin die Schriften einmal auf Ihren Server und bindet sie von dort ein.', 'konformia-shop-prufung' ) . '</p>';
	if ( $an ) {
		if ( $fertig ) {
			/* translators: %d: Anzahl der lokal gespeicherten Schrift-Stylesheets */
			echo '<p><strong>' . esc_html( sprintf( _n( 'Eingeschaltet. %d Schrift-Stylesheet kommt jetzt von Ihrem Server.', 'Eingeschaltet. %d Schrift-Stylesheets kommen jetzt von Ihrem Server.', $fertig, 'konformia-shop-prufung' ), $fertig ) ) . '</strong></p>';
		} else {
			echo '<p><strong>' . esc_html__( 'Eingeschaltet. Die Schriften werden beim nächsten Aufruf Ihrer Seite kopiert; danach den Shop erneut prüfen.', 'konformia-shop-prufung' ) . '</strong></p>';
		}
	}
	echo '<p>' . esc_html__( 'Erfasst Schriften, die über WordPress eingebunden sind. Steht eine Einbindung fest im Theme oder lädt ein Seitenbaukasten sie selbst, bleibt sie; die nächste Prüfung zeigt das.', 'konformia-shop-prufung' ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'konformia_schriften_action', 'konformia_schriften_nonce' );
	echo '<input type="hidden" name="action" value="konformia_schriften" />';
	echo '<input type="hidden" name="konformia_schriften" value="' . ( $an ? '0' : '1' ) . '" />';
	echo '<p><button type="submit" class="button' . ( $an ? '' : ' button-primary' ) . '">' . ( $an ? esc_html__( 'Ausschalten', 'konformia-shop-prufung' ) : esc_html__( 'Einschalten', 'konformia-shop-prufung' ) ) . '</button></p>';
	echo '</form>';
	echo '</div>';
}

function konformia_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
	}

	$job = get_option( 'konformia_job', '' );

	$last_error = get_option( 'konformia_last_error', '' );
	if ( $last_error ) {
		delete_option( 'konformia_last_error' );
	}

	$last_result = get_option( 'konformia_last_result', array() );
	$land        = get_option( 'konformia_land', 'AT' );
	if ( ! in_array( $land, array( 'AT', 'DE' ), true ) ) {
		$land = 'AT';
	}

	echo '<div class="wrap">';
	echo '<h1>' . esc_html__( 'Shop prüfen mit Konformia', 'konformia-shop-prufung' ) . '</h1>';
	echo '<p>' . esc_html__( 'Prüfen Sie kostenlos, ob auf diesem Shop häufige Rechtstexte fehlen oder unvollständig sind. Der Bericht zeigt mögliche Lücken, die geprüft werden sollten, keine Rechtsberatung.', 'konformia-shop-prufung' ) . '</p>';

	if ( $last_error ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $last_error ) . '</p></div>';
	}

	if ( $job ) {
		echo '<div class="notice notice-info" id="konformia-status">';
		echo '<p id="konformia-schritt">' . esc_html__( 'Die Prüfung läuft ...', 'konformia-shop-prufung' ) . '</p>';
		echo '</div>';
	} else {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'konformia_scan_action', 'konformia_scan_nonce' );
		echo '<input type="hidden" name="action" value="konformia_scan" />';
		echo '<fieldset>';
		echo '<legend>' . esc_html__( 'Land', 'konformia-shop-prufung' ) . '</legend>';
		echo '<label style="margin-right:1.5em;"><input type="radio" name="konformia_land" value="AT"' . checked( $land, 'AT', false ) . ' /> ' . esc_html__( 'Österreich', 'konformia-shop-prufung' ) . '</label>';
		echo '<label><input type="radio" name="konformia_land" value="DE"' . checked( $land, 'DE', false ) . ' /> ' . esc_html__( 'Deutschland', 'konformia-shop-prufung' ) . '</label>';
		echo '</fieldset>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Shop jetzt prüfen', 'konformia-shop-prufung' ) . '</button></p>';
		echo '</form>';
	}

	if ( ! empty( $last_result ) && is_array( $last_result ) ) {
		$zahlen = isset( $last_result['zahlen'] ) && is_array( $last_result['zahlen'] ) ? $last_result['zahlen'] : null;

		echo '<h2>' . esc_html__( 'Letztes Ergebnis', 'konformia-shop-prufung' ) . '</h2>';

		if ( null !== $zahlen ) {
			echo '<ul>';
			echo '<li>' . esc_html__( 'Mögliche Lücken:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['rot'] ?? 0 ) ) . '</li>';
			echo '<li>' . esc_html__( 'Hinweise:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['gelb'] ?? 0 ) ) . '</li>';
			echo '<li>' . esc_html__( 'Passend:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['gruen'] ?? 0 ) ) . '</li>';
			echo '<li>' . esc_html__( 'Nicht prüfbar:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['unpruefbar'] ?? 0 ) ) . '</li>';
			echo '</ul>';
		} else {
			echo '<p>' . esc_html__( 'Die Prüfung ist abgeschlossen. Die Zahlen konnten wir hier nicht anzeigen, der vollständige Bericht steht bereit.', 'konformia-shop-prufung' ) . '</p>';
		}

		$seiten = isset( $last_result['seiten'] ) && is_array( $last_result['seiten'] ) ? $last_result['seiten'] : array();
		$offen  = array_filter(
			$seiten,
			function ( $s ) {
				return ! empty( $s['offen'] );
			}
		);
		if ( $offen ) {
			echo '<h3>' . esc_html__( 'Betroffene Rechtstexte', 'konformia-shop-prufung' ) . '</h3>';
			echo '<ul>';
			foreach ( $offen as $s ) {
				$post_id = url_to_postid( $s['url'] );
				$pfad    = wp_parse_url( $s['url'], PHP_URL_PATH );
				echo '<li><strong>' . esc_html( $s['dokument'] ) . '</strong> (<a href="' . esc_url( $s['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $pfad ? $pfad : '/' ) . '</a>): ';
				/* translators: %d: Anzahl moeglicher Luecken und Hinweise an dieser Seite */
				echo esc_html( sprintf( _n( '%d Punkt zu prüfen', '%d Punkte zu prüfen', $s['offen'], 'konformia-shop-prufung' ), $s['offen'] ) );
				if ( $post_id && current_user_can( 'edit_post', $post_id ) ) {
					echo ' · <a href="' . esc_url( get_edit_post_link( $post_id ) ) . '">' . esc_html__( 'Seite bearbeiten', 'konformia-shop-prufung' ) . '</a>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}

		if ( ! empty( $last_result['hinweis'] ) ) {
			echo '<p>' . esc_html( $last_result['hinweis'] ) . '</p>';
		}

		if ( ! empty( $last_result['href'] ) ) {
			echo '<p><a href="' . esc_url( $last_result['href'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Bericht öffnen', 'konformia-shop-prufung' ) . '</a></p>';
		}

		echo '<div class="card" style="max-width:640px;">';
		echo '<h2>' . esc_html__( 'Mehr mit einem Konto auf konformia.at', 'konformia-shop-prufung' ) . '</h2>';
		echo '<ul style="list-style:disc;padding-left:1.2em;">';
		echo '<li>' . esc_html__( 'Alle Befunde mit Fundort und Begründung', 'konformia-shop-prufung' ) . '</li>';
		echo '<li>' . esc_html__( 'Prüfung jede Woche und eine Mail, wenn sich etwas ändert', 'konformia-shop-prufung' ) . '</li>';
		echo '<li>' . esc_html__( 'Dashboard für Ihre Shops, Bericht als PDF', 'konformia-shop-prufung' ) . '</li>';
		echo '<li>' . esc_html__( 'Mit Watchdog: Prüfsiegel für Ihre Seite', 'konformia-shop-prufung' ) . '</li>';
		echo '</ul>';
		echo '<p>' . esc_html__( '14 Tage kostenlos, ohne Karte, endet von selbst. Den Test starten Sie im Bericht mit Ihrer E-Mail-Adresse.', 'konformia-shop-prufung' ) . '</p>';
		echo '<p><a href="https://konformia.at/anmelden" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Schon Kunde? Anmelden', 'konformia-shop-prufung' ) . '</a></p>';
		echo '</div>';
	}

	konformia_render_schriften();

	echo '</div>';
}
