<?php
/**
 * Plugin Name: Konformia Shop-Prüfung
 * Plugin URI: https://konformia.at/wordpress
 * Description: Prüft kostenlos auf konformia.at, was Ihr Shop technisch tut: Barrierefreiheit, Tracking vor der Einwilligung, Ablehnen-Knopf, Kasse und Datenflüsse. Behebt einiges mit einem Klick: Bilder ohne Alternativtext, Google Fonts, Videos und Karten erst nach Klick, Bestellknopf.
 * Version: 1.4.0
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
		add_option( 'konformia_land', 'EU' );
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
		'1.4.0',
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

function konformia_markt() {
	$markt = get_option( 'konformia_land', 'EU' );
	if ( in_array( $markt, array( 'AT', 'DE' ), true ) ) {
		return 'EU';
	}
	return in_array( $markt, array( 'EU', 'US', 'EU+US', '' ), true ) ? $markt : 'EU';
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

	$eu   = ! empty( $_POST['konformia_markt_eu'] );
	$us   = ! empty( $_POST['konformia_markt_us'] );
	$land = $eu && $us ? 'EU+US' : ( $eu ? 'EU' : ( $us ? 'US' : '' ) );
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
					'land'  => '' === $land ? null : $land,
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
		konformia_save_result( $body, konformia_markt() );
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

function konformia_karte( $fix, $breite ) {
	echo '<div class="card" id="' . esc_attr( 'konformia-fix-' . $fix ) . '" style="max-width:' . esc_attr( $breite ) . ';scroll-margin-top:48px;">';
}

function konformia_render_schriften() {
	$an     = (bool) get_option( 'konformia_lokale_schriften' );
	$dir    = konformia_schriften_dir();
	$fertig = is_dir( $dir['pfad'] ) ? count( (array) glob( $dir['pfad'] . '*.css' ) ) : 0;

	konformia_karte( 'schriften', '640px' );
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

function konformia_render_schalter( $option, $titel, $text, $grenze, $fix ) {
	$an = (bool) get_option( $option );
	konformia_karte( $fix, '640px' );
	echo '<h2>' . esc_html( $titel ) . '</h2>';
	echo '<p>' . esc_html( $text ) . '</p>';
	if ( $an ) {
		echo '<p><strong>' . esc_html__( 'Eingeschaltet. Den Shop danach erneut prüfen.', 'konformia-shop-prufung' ) . '</strong></p>';
	}
	echo '<p>' . esc_html( $grenze ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'konformia_schalter_action', 'konformia_schalter_nonce' );
	echo '<input type="hidden" name="action" value="konformia_schalter" />';
	echo '<input type="hidden" name="konformia_option" value="' . esc_attr( $option ) . '" />';
	echo '<input type="hidden" name="konformia_wert" value="' . ( $an ? '0' : '1' ) . '" />';
	echo '<p><button type="submit" class="button' . ( $an ? '' : ' button-primary' ) . '">' . ( $an ? esc_html__( 'Ausschalten', 'konformia-shop-prufung' ) : esc_html__( 'Einschalten', 'konformia-shop-prufung' ) ) . '</button></p>';
	echo '</form>';
	echo '</div>';
}

function konformia_handle_schalter_submit() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'konformia_schalter_action', 'konformia_schalter_nonce' );
	$option = isset( $_POST['konformia_option'] ) ? sanitize_key( wp_unslash( $_POST['konformia_option'] ) ) : '';
	if ( in_array( $option, array( 'konformia_embeds', 'konformia_bestellknopf' ), true ) ) {
		$an = isset( $_POST['konformia_wert'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['konformia_wert'] ) );
		update_option( $option, $an ? 1 : 0 );
	}
	konformia_redirect_to_page();
}
add_action( 'admin_post_konformia_schalter', 'konformia_handle_schalter_submit' );

function konformia_bestellknopf_text( $text ) {
	return get_option( 'konformia_bestellknopf' ) ? __( 'Zahlungspflichtig bestellen', 'konformia-shop-prufung' ) : $text;
}
add_filter( 'woocommerce_order_button_text', 'konformia_bestellknopf_text', 20 );

function konformia_embed_anbieter( $src ) {
	$host = strtolower( (string) wp_parse_url( $src, PHP_URL_HOST ) );
	$pfad = (string) wp_parse_url( $src, PHP_URL_PATH );
	if ( preg_match( '/(^|\.)(youtube\.com|youtube-nocookie\.com)$/', $host ) ) {
		return 'YouTube';
	}
	if ( 'player.vimeo.com' === $host ) {
		return 'Vimeo';
	}
	if ( preg_match( '/(^|\.)google\.[a-z.]+$/', $host ) && 0 === strpos( $pfad, '/maps' ) ) {
		return 'Google Maps';
	}
	if ( 'maps.google.com' === $host ) {
		return 'Google Maps';
	}
	return '';
}

function konformia_embeds_ersetzen( $html ) {
	if ( ! get_option( 'konformia_embeds' ) || is_admin() || is_feed() || ! is_string( $html ) || false === stripos( $html, '<iframe' ) ) {
		return $html;
	}
	return preg_replace_callback(
		'#<iframe\b[^>]*\bsrc=(["\'])([^"\']+)\1[^>]*>.*?</iframe>#is',
		function ( $m ) {
			$anbieter = konformia_embed_anbieter( html_entity_decode( $m[2] ) );
			if ( '' === $anbieter ) {
				return $m[0];
			}
			wp_enqueue_script( 'konformia-embeds' );
			/* translators: %s: Name des Anbieters, etwa YouTube */
			$knopf = sprintf( __( 'Inhalt von %s laden', 'konformia-shop-prufung' ), $anbieter );
			/* translators: %s: Name des Anbieters, etwa YouTube */
			$hinweis = sprintf( __( 'Beim Laden gehen Daten an %s.', 'konformia-shop-prufung' ), $anbieter );
			return '<div class="konformia-embed" style="border:1px solid #ccc;padding:1.5em;text-align:center;aspect-ratio:16/9;display:flex;flex-direction:column;justify-content:center;align-items:center;gap:.5em;">'
				. '<button type="button" class="konformia-embed-laden">' . esc_html( $knopf ) . '</button>'
				. '<small>' . esc_html( $hinweis ) . '</small>'
				. '<template>' . $m[0] . '</template></div>';
		},
		$html
	);
}
add_filter( 'the_content', 'konformia_embeds_ersetzen', 99 );
add_filter( 'embed_oembed_html', 'konformia_embeds_ersetzen', 99 );

function konformia_embeds_skript() {
	wp_register_script( 'konformia-embeds', plugins_url( 'assets/konformia-embeds.js', __FILE__ ), array(), '1.4.0', true );
}
add_action( 'wp_enqueue_scripts', 'konformia_embeds_skript' );

function konformia_bilder_ohne_alt() {
	$abfrage = new WP_Query(
		array(
			'post_type'      => 'attachment',
			'post_status'    => 'inherit',
			'post_mime_type' => 'image',
			'posts_per_page' => 30,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array(
				'relation' => 'OR',
				array(
					'key'     => '_wp_attachment_image_alt',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'   => '_wp_attachment_image_alt',
					'value' => '',
				),
			),
		)
	);
	return $abfrage->posts;
}

function konformia_alt_vorschlag( $id ) {
	$eltern = wp_get_post_parent_id( $id );
	if ( $eltern ) {
		return get_the_title( $eltern );
	}
	return trim( preg_replace( '/[-_]+/', ' ', get_the_title( $id ) ) );
}

function konformia_render_alt() {
	$bilder = konformia_bilder_ohne_alt();
	konformia_karte( 'alt', '860px' );
	echo '<h2>' . esc_html__( 'Bilder ohne Alternativtext', 'konformia-shop-prufung' ) . '</h2>';
	echo '<p>' . esc_html__( 'Ein Bild ohne Alternativtext ist für Menschen mit Screenreader unsichtbar. Der Vorschlag kommt aus dem Produkt- oder Dateinamen; gespeichert wird nur, was Sie ankreuzen. Rein dekorative Bilder lassen Sie leer.', 'konformia-shop-prufung' ) . '</p>';
	if ( ! $bilder ) {
		echo '<p><strong>' . esc_html__( 'In der Mediathek hat jedes Bild einen Alternativtext.', 'konformia-shop-prufung' ) . '</strong></p>';
		echo '</div>';
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'konformia_alt_action', 'konformia_alt_nonce' );
	echo '<input type="hidden" name="action" value="konformia_alt" />';
	echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Übernehmen', 'konformia-shop-prufung' ) . '</th><th>' . esc_html__( 'Bild', 'konformia-shop-prufung' ) . '</th><th>' . esc_html__( 'Alternativtext', 'konformia-shop-prufung' ) . '</th></tr></thead><tbody>';
	foreach ( $bilder as $id ) {
		$id = absint( $id );
		echo '<tr>';
		echo '<td><input type="checkbox" name="konformia_alt_ok[' . esc_attr( (string) $id ) . ']" value="1" aria-label="' . esc_attr__( 'Diesen Text speichern', 'konformia-shop-prufung' ) . '" /></td>';
		echo '<td>' . wp_get_attachment_image( $id, array( 60, 60 ) ) . '</td>';
		echo '<td><input type="text" class="regular-text" name="konformia_alt[' . esc_attr( (string) $id ) . ']" value="' . esc_attr( konformia_alt_vorschlag( $id ) ) . '" aria-label="' . esc_attr__( 'Alternativtext', 'konformia-shop-prufung' ) . '" /></td>';
		echo '</tr>';
	}
	echo '</tbody></table>';
	echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Angekreuzte speichern', 'konformia-shop-prufung' ) . '</button></p>';
	echo '</form>';
	echo '<p>' . esc_html__( 'Erfasst Bilder aus der Mediathek, höchstens 30 auf einmal. Bilder, die das Theme fest im Code einbindet, stehen hier nicht; die nächste Prüfung zeigt sie.', 'konformia-shop-prufung' ) . '</p>';
	echo '</div>';
}

function konformia_handle_alt_submit() {
	if ( ! current_user_can( 'upload_files' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'konformia_alt_action', 'konformia_alt_nonce' );
	$ok    = isset( $_POST['konformia_alt_ok'] ) && is_array( $_POST['konformia_alt_ok'] ) ? array_map( 'absint', array_keys( wp_unslash( $_POST['konformia_alt_ok'] ) ) ) : array();
	$texte = isset( $_POST['konformia_alt'] ) && is_array( $_POST['konformia_alt'] ) ? wp_unslash( $_POST['konformia_alt'] ) : array();
	foreach ( $ok as $id ) {
		if ( ! $id || ! isset( $texte[ $id ] ) || 'attachment' !== get_post_type( $id ) || ! current_user_can( 'edit_post', $id ) ) {
			continue;
		}
		$text = sanitize_text_field( $texte[ $id ] );
		if ( '' !== $text ) {
			update_post_meta( $id, '_wp_attachment_image_alt', $text );
		}
	}
	konformia_redirect_to_page();
}
add_action( 'admin_post_konformia_alt', 'konformia_handle_alt_submit' );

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
	$markt       = konformia_markt();

	echo '<div class="wrap">';
	echo '<h1>' . esc_html__( 'Shop prüfen mit Konformia', 'konformia-shop-prufung' ) . '</h1>';
	echo '<p>' . esc_html__( 'Prüfen Sie kostenlos, was dieser Shop technisch tut: Barrierefreiheit, Tracker vor der Einwilligung, ob der Ablehnen-Knopf wirkt, Kasse und Datenflüsse. Der Bericht zeigt jeden Befund mit Fundort; die Lösung zu jedem Punkt steht in Ihrem Konto auf konformia.at. Keine Rechtsberatung, keine Prüfung von Rechtstexten.', 'konformia-shop-prufung' ) . '</p>';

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
		echo '<legend>' . esc_html__( 'In welche Märkte verkauft der Shop?', 'konformia-shop-prufung' ) . '</legend>';
		echo '<label style="margin-right:1.5em;"><input type="checkbox" name="konformia_markt_eu" value="1"' . checked( false !== strpos( $markt, 'EU' ), true, false ) . ' /> ' . esc_html__( 'EU', 'konformia-shop-prufung' ) . '</label>';
		echo '<label><input type="checkbox" name="konformia_markt_us" value="1"' . checked( false !== strpos( $markt, 'US' ), true, false ) . ' /> ' . esc_html__( 'USA', 'konformia-shop-prufung' ) . '</label>';
		echo '</fieldset>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Shop jetzt prüfen', 'konformia-shop-prufung' ) . '</button></p>';
		echo '</form>';
	}

	if ( ! empty( $last_result ) && is_array( $last_result ) ) {
		$zahlen = isset( $last_result['zahlen'] ) && is_array( $last_result['zahlen'] ) ? $last_result['zahlen'] : null;

		echo '<h2>' . esc_html__( 'Letztes Ergebnis', 'konformia-shop-prufung' ) . '</h2>';

		if ( null !== $zahlen ) {
			echo '<ul>';
			echo '<li>' . esc_html__( 'Zu beheben:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['rot'] ?? 0 ) ) . '</li>';
			echo '<li>' . esc_html__( 'Hinweise:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['gelb'] ?? 0 ) ) . '</li>';
			echo '<li>' . esc_html__( 'Passend:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['gruen'] ?? 0 ) ) . '</li>';
			echo '<li>' . esc_html__( 'Nicht prüfbar:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['unpruefbar'] ?? 0 ) ) . '</li>';
			echo '</ul>';
		} else {
			echo '<p>' . esc_html__( 'Die Prüfung ist abgeschlossen. Die Zahlen konnten wir hier nicht anzeigen, der vollständige Bericht steht bereit.', 'konformia-shop-prufung' ) . '</p>';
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
		echo '<li>' . esc_html__( 'Zu jedem Befund die Lösung, als Aufgabenliste nach dem Ort der Arbeit, mit Sprung an die richtige Stelle hier im wp-admin', 'konformia-shop-prufung' ) . '</li>';
		echo '<li>' . esc_html__( 'Prüfung jede Woche und eine Mail, wenn sich etwas ändert', 'konformia-shop-prufung' ) . '</li>';
		echo '<li>' . esc_html__( 'Dashboard für Ihre Shops, Bericht als PDF', 'konformia-shop-prufung' ) . '</li>';
		echo '<li>' . esc_html__( 'Mit Watchdog: Prüfsiegel für Ihre Seite', 'konformia-shop-prufung' ) . '</li>';
		echo '</ul>';
		echo '<p>' . esc_html__( '14 Tage kostenlos, ohne Karte, endet von selbst. Den Test starten Sie im Bericht mit Ihrer E-Mail-Adresse.', 'konformia-shop-prufung' ) . '</p>';
		echo '<p><a href="https://konformia.at/anmelden" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Schon Kunde? Anmelden', 'konformia-shop-prufung' ) . '</a></p>';
		echo '</div>';
	}

	echo '<h2>' . esc_html__( 'Sofort beheben', 'konformia-shop-prufung' ) . '</h2>';
	konformia_render_alt();
	konformia_render_schriften();
	konformia_render_schalter(
		'konformia_embeds',
		__( 'Videos und Karten erst nach Klick laden', 'konformia-shop-prufung' ),
		__( 'Eingebettete Videos von YouTube und Vimeo und Karten von Google Maps senden beim Seitenaufruf Daten an den Anbieter, schon vor der Einwilligung. Eingeschaltet zeigt das Plugin an ihrer Stelle einen Knopf; geladen wird erst nach dem Klick.', 'konformia-shop-prufung' ),
		__( 'Erfasst Einbettungen im Inhalt von Seiten und Beiträgen. Blockiert Ihr Cookie-Banner diese Dienste schon mit einem eigenen Platzhalter, lassen Sie das aus.', 'konformia-shop-prufung' ),
		'embeds'
	);
	if ( class_exists( 'WooCommerce' ) ) {
		konformia_render_schalter(
			'konformia_bestellknopf',
			__( 'Bestellknopf „Zahlungspflichtig bestellen“', 'konformia-shop-prufung' ),
			__( 'Die Schaltfläche, mit der die Bestellung abgeschickt wird, muss eindeutig sagen, dass die Bestellung etwas kostet (Art. 8 Abs. 2 Richtlinie 2011/83/EU). Eingeschaltet heißt sie „Zahlungspflichtig bestellen“.', 'konformia-shop-prufung' ),
			__( 'Gilt für die klassische WooCommerce-Kasse. In der Block-Kasse ändern Sie den Text im Block-Editor beim Block „Bestellung aufgeben“.', 'konformia-shop-prufung' ),
			'bestellknopf'
		);
	}

	echo '</div>';
}
