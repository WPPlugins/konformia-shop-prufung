<?php
/**
 * Plugin Name: Konformia Shop-Prüfung
 * Plugin URI: https://konformia.at/wordpress
 * Description: Prüft kostenlos auf konformia.at: Impressum, Rechtstexte, Tracking vor Einwilligung, Preisangaben, Zahlungsanbieter, Barrierefreiheit und Dark Patterns, direkt im wp-admin ausgelöst.
 * Version: 1.0.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Konformia
 * Author URI: https://konformia.at
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: konformia-shop-prufung
 */

defined( 'ABSPATH' ) || exit;

// Der Vertrag mit dem Server steht in docs/PLUGIN-API.md im Hauptrepo.
// Nur diese Adresse wird je aufgerufen, ausschliesslich ueber wp_remote_post/wp_remote_get.
define( 'KONFORMIA_API_BASE', 'https://konformia.at' );
define( 'KONFORMIA_POLL_INTERVAL_MS', 2500 );
define( 'KONFORMIA_POLL_MAX', 120 ); // 120 * 2,5s = 300s Obergrenze, danach bricht die Anzeige ab, nicht der Auftrag.

/**
 * Zufaelliges Geheimnis fuer den Besitznachweis: 32 zufaellige Bytes als Hex,
 * also 64 Zeichen. Fallback auf wp_generate_password ohne Sonderzeichen,
 * falls random_bytes() in der Umgebung fehlschlaegt.
 */
function konformia_generate_token() {
	if ( function_exists( 'random_bytes' ) ) {
		try {
			return bin2hex( random_bytes( 32 ) );
		} catch ( Exception $e ) {
			// Faellt unten auf wp_generate_password() zurueck.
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

/**
 * Oeffentliche Besitznachweis-Route. Absichtlich ohne Anmeldung erreichbar:
 * sie beweist nur, dass dieses Geheimnis auf diesem Shop ausgeliefert wird.
 * konformia.at ruft sie selbst ab (siehe docs/PLUGIN-API.md), sonst niemand.
 */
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
			'permission_callback' => '__return_true', // Absicht: siehe docs/PLUGIN-API.md, Abschnitt Besitznachweis.
		)
	);
}
add_action( 'rest_api_init', 'konformia_register_rest_routes' );

/**
 * Werkzeuge-Seite im wp-admin registrieren und ihre Assets nur dort laden.
 */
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
		'1.0.0',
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

/**
 * Zuletzt gespeichertes Ergebnis normalisiert ablegen: nur Zahlen, Link und
 * Hinweistext, nie Befunde im Klartext (die bleiben Sache des Berichts).
 *
 * Der Server laesst "zahlen" ganz weg, wenn der Bericht gerade nicht lesbar
 * war (docs/PLUGIN-API.md). Das ist etwas anderes als eine echte Null und
 * wird deshalb als null gespeichert, nicht als Null-Werte -- sonst behauptet
 * das Plugin "keine Befunde", obwohl gar nicht nachgesehen wurde.
 */
function konformia_save_result( array $body, $land ) {
	$zahlen_raw = isset( $body['zahlen'] ) && is_array( $body['zahlen'] ) ? $body['zahlen'] : null;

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

/**
 * Formular-Handler: startet den Scan bei konformia.at. Ausschliesslich
 * wp_remote_post(), wie in CLAUDE.md verlangt.
 */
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

/**
 * Abfrage-Handler fuer den laufenden Auftrag. Ausschliesslich
 * wp_remote_get(), wie in CLAUDE.md verlangt. Antwortet als WP-AJAX-Erfolg
 * mit dem eigentlichen Status in "data", damit das Skript einfach bleibt.
 */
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
		// Kurzer Ausfall: weiter wie "laeuft" behandeln, das Skript fragt erneut.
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

	// "fehler" oder unbekannter Status: Auftrag beenden, Meldung merken.
	$meldung = isset( $body['meldung'] ) ? sanitize_text_field( $body['meldung'] ) : __( 'Die Prüfung ist fehlgeschlagen.', 'konformia-shop-prufung' );
	update_option( 'konformia_last_error', $meldung );
	delete_option( 'konformia_job' );
	wp_send_json_success( array( 'status' => 'fehler' ) );
}
add_action( 'wp_ajax_konformia_poll', 'konformia_handle_poll' );

/**
 * Werkzeuge-Seite: Laenderwahl, Pruefknopf, danach Zahlen und Berichtslink.
 * Waehrend ein Auftrag laeuft, ersetzt die Statusanzeige das Formular.
 */
function konformia_render_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Keine Berechtigung.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
	}

	$job = get_option( 'konformia_job', '' );

	$last_error = get_option( 'konformia_last_error', '' );
	if ( $last_error ) {
		delete_option( 'konformia_last_error' ); // Nur einmal anzeigen.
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
		// isset() statt !empty(), denn ein leeres Array (alter Stand) ist eine
		// gueltige Null-Aussage, waehrend null bedeutet: keine Zahl vorhanden.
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

		if ( ! empty( $last_result['hinweis'] ) ) {
			echo '<p>' . esc_html( $last_result['hinweis'] ) . '</p>';
		}

		if ( ! empty( $last_result['href'] ) ) {
			echo '<p><a href="' . esc_url( $last_result['href'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Vollständigen Bericht öffnen', 'konformia-shop-prufung' ) . '</a></p>';
		}
	}

	echo '</div>';
}
