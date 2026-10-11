<?php
/**
 * Plugin Name: Konformia Shop Check
 * Plugin URI: https://konformia.at/wordpress
 * Description: Checks for free on konformia.at what your shop does technically: accessibility, tracking before consent, the reject button, checkout and data flows. Fixes some of it in one click: images without alt text, Google Fonts, videos and maps only after a click, the order button.
 * Version: 1.4.1
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Konformia
 * Author URI: https://konformia.at
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: konformia-shop-prufung
 * Domain Path: /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'KONFORMIA_API_BASE', 'https://konformia.at' );
define( 'KONFORMIA_POLL_INTERVAL_MS', 2500 );
define( 'KONFORMIA_POLL_MAX', 120 );

function konformia_load_textdomain() {
	load_plugin_textdomain( 'konformia-shop-prufung', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
}
add_action( 'init', 'konformia_load_textdomain' );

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
		return new WP_Error( 'konformia_no_token', __( 'No secret available.', 'konformia-shop-prufung' ), array( 'status' => 500 ) );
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
		__( 'Konformia Shop Check', 'konformia-shop-prufung' ),
		__( 'Check shop', 'konformia-shop-prufung' ),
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
		'1.4.1',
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
				'dauert' => __( 'This is taking longer than expected. Please reload this page shortly.', 'konformia-shop-prufung' ),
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
		wp_die( esc_html__( 'Permission denied.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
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
		update_option( 'konformia_last_error', __( 'The shop address could not be determined.', 'konformia-shop-prufung' ) );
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
		update_option( 'konformia_last_error', __( 'The connection to konformia.at failed. Please try again later.', 'konformia-shop-prufung' ) );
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
		update_option( 'konformia_last_error', __( 'Unexpected response from konformia.at. Please try again later.', 'konformia-shop-prufung' ) );
		delete_option( 'konformia_job' );
	}

	konformia_redirect_to_page();
}
add_action( 'admin_post_konformia_scan', 'konformia_handle_scan_submit' );

function konformia_handle_poll() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'meldung' => __( 'Permission denied.', 'konformia-shop-prufung' ) ), 403 );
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
				'schritt' => __( 'Retrying the connection ...', 'konformia-shop-prufung' ),
			)
		);
	}

	$code = wp_remote_retrieve_response_code( $response );

	if ( 404 === $code ) {
		delete_option( 'konformia_job' );
		update_option( 'konformia_last_error', __( 'The job is no longer known. Please check again.', 'konformia-shop-prufung' ) );
		wp_send_json_success( array( 'status' => 'fehler' ) );
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( ! is_array( $body ) || empty( $body['status'] ) ) {
		delete_option( 'konformia_job' );
		update_option( 'konformia_last_error', __( 'Unexpected response from konformia.at.', 'konformia-shop-prufung' ) );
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

	$meldung = isset( $body['meldung'] ) ? sanitize_text_field( $body['meldung'] ) : __( 'The check failed.', 'konformia-shop-prufung' );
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
		wp_die( esc_html__( 'Permission denied.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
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
	echo '<h2>' . esc_html__( 'Load Google Fonts locally', 'konformia-shop-prufung' ) . '</h2>';
	echo '<p>' . esc_html__( 'If your theme loads fonts from Google, every visitor\'s IP address goes to Google, before consent. When switched on, the plugin copies the fonts to your server once and serves them from there.', 'konformia-shop-prufung' ) . '</p>';
	if ( $an ) {
		if ( $fertig ) {
			/* translators: %d: number of font stylesheets stored locally */
			echo '<p><strong>' . esc_html( sprintf( _n( 'On. %d font stylesheet now comes from your server.', 'On. %d font stylesheets now come from your server.', $fertig, 'konformia-shop-prufung' ), $fertig ) ) . '</strong></p>';
		} else {
			echo '<p><strong>' . esc_html__( 'On. The fonts are copied the next time your site is visited; then check the shop again.', 'konformia-shop-prufung' ) . '</strong></p>';
		}
	}
	echo '<p>' . esc_html__( 'Covers fonts loaded through WordPress. If the theme hard-codes them or a page builder loads them itself, they stay; the next check shows it.', 'konformia-shop-prufung' ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'konformia_schriften_action', 'konformia_schriften_nonce' );
	echo '<input type="hidden" name="action" value="konformia_schriften" />';
	echo '<input type="hidden" name="konformia_schriften" value="' . ( $an ? '0' : '1' ) . '" />';
	echo '<p><button type="submit" class="button' . ( $an ? '' : ' button-primary' ) . '">' . ( $an ? esc_html__( 'Switch off', 'konformia-shop-prufung' ) : esc_html__( 'Switch on', 'konformia-shop-prufung' ) ) . '</button></p>';
	echo '</form>';
	echo '</div>';
}

function konformia_render_schalter( $option, $titel, $text, $grenze, $fix ) {
	$an = (bool) get_option( $option );
	konformia_karte( $fix, '640px' );
	echo '<h2>' . esc_html( $titel ) . '</h2>';
	echo '<p>' . esc_html( $text ) . '</p>';
	if ( $an ) {
		echo '<p><strong>' . esc_html__( 'On. Check the shop again afterwards.', 'konformia-shop-prufung' ) . '</strong></p>';
	}
	echo '<p>' . esc_html( $grenze ) . '</p>';
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'konformia_schalter_action', 'konformia_schalter_nonce' );
	echo '<input type="hidden" name="action" value="konformia_schalter" />';
	echo '<input type="hidden" name="konformia_option" value="' . esc_attr( $option ) . '" />';
	echo '<input type="hidden" name="konformia_wert" value="' . ( $an ? '0' : '1' ) . '" />';
	echo '<p><button type="submit" class="button' . ( $an ? '' : ' button-primary' ) . '">' . ( $an ? esc_html__( 'Switch off', 'konformia-shop-prufung' ) : esc_html__( 'Switch on', 'konformia-shop-prufung' ) ) . '</button></p>';
	echo '</form>';
	echo '</div>';
}

function konformia_handle_schalter_submit() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Permission denied.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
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
	return get_option( 'konformia_bestellknopf' ) ? __( 'Place order with obligation to pay', 'konformia-shop-prufung' ) : $text;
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
			/* translators: %s: provider name, for example YouTube */
			$knopf = sprintf( __( 'Load content from %s', 'konformia-shop-prufung' ), $anbieter );
			/* translators: %s: provider name, for example YouTube */
			$hinweis = sprintf( __( 'Loading sends data to %s.', 'konformia-shop-prufung' ), $anbieter );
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
	wp_register_script( 'konformia-embeds', plugins_url( 'assets/konformia-embeds.js', __FILE__ ), array(), '1.4.1', true );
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
	echo '<h2>' . esc_html__( 'Images without alt text', 'konformia-shop-prufung' ) . '</h2>';
	echo '<p>' . esc_html__( 'An image without alt text is invisible to people using a screen reader. The suggestion comes from the product or file name; only what you tick is saved. Leave purely decorative images empty.', 'konformia-shop-prufung' ) . '</p>';
	if ( ! $bilder ) {
		echo '<p><strong>' . esc_html__( 'Every image in the media library has alt text.', 'konformia-shop-prufung' ) . '</strong></p>';
		echo '</div>';
		return;
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'konformia_alt_action', 'konformia_alt_nonce' );
	echo '<input type="hidden" name="action" value="konformia_alt" />';
	echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Apply', 'konformia-shop-prufung' ) . '</th><th>' . esc_html__( 'Image', 'konformia-shop-prufung' ) . '</th><th>' . esc_html__( 'Alt text', 'konformia-shop-prufung' ) . '</th></tr></thead><tbody>';
	foreach ( $bilder as $id ) {
		$id = absint( $id );
		echo '<tr>';
		echo '<td><input type="checkbox" name="konformia_alt_ok[' . esc_attr( (string) $id ) . ']" value="1" aria-label="' . esc_attr__( 'Save this text', 'konformia-shop-prufung' ) . '" /></td>';
		echo '<td>' . wp_get_attachment_image( $id, array( 60, 60 ) ) . '</td>';
		echo '<td><input type="text" class="regular-text" name="konformia_alt[' . esc_attr( (string) $id ) . ']" value="' . esc_attr( konformia_alt_vorschlag( $id ) ) . '" aria-label="' . esc_attr__( 'Alt text', 'konformia-shop-prufung' ) . '" /></td>';
		echo '</tr>';
	}
	echo '</tbody></table>';
	echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save ticked', 'konformia-shop-prufung' ) . '</button></p>';
	echo '</form>';
	echo '<p>' . esc_html__( 'Covers images from the media library, at most 30 at a time. Images the theme hard-codes are not listed here; the next check shows them.', 'konformia-shop-prufung' ) . '</p>';
	echo '</div>';
}

function konformia_handle_alt_submit() {
	if ( ! current_user_can( 'upload_files' ) ) {
		wp_die( esc_html__( 'Permission denied.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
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
		wp_die( esc_html__( 'Permission denied.', 'konformia-shop-prufung' ), '', array( 'response' => 403 ) );
	}

	$job = get_option( 'konformia_job', '' );

	$last_error = get_option( 'konformia_last_error', '' );
	if ( $last_error ) {
		delete_option( 'konformia_last_error' );
	}

	$last_result = get_option( 'konformia_last_result', array() );
	$markt       = konformia_markt();

	echo '<div class="wrap">';
	echo '<h1>' . esc_html__( 'Check your shop with Konformia', 'konformia-shop-prufung' ) . '</h1>';
	echo '<p>' . esc_html__( 'Check for free what this shop does technically: accessibility, trackers before consent, whether the reject button works, checkout and data flows. The report shows every finding with its location; the fix for each point is in your account on konformia.at. No legal advice, no check of legal texts.', 'konformia-shop-prufung' ) . '</p>';

	if ( $last_error ) {
		echo '<div class="notice notice-error"><p>' . esc_html( $last_error ) . '</p></div>';
	}

	if ( $job ) {
		echo '<div class="notice notice-info" id="konformia-status">';
		echo '<p id="konformia-schritt">' . esc_html__( 'The check is running ...', 'konformia-shop-prufung' ) . '</p>';
		echo '</div>';
	} else {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'konformia_scan_action', 'konformia_scan_nonce' );
		echo '<input type="hidden" name="action" value="konformia_scan" />';
		echo '<fieldset>';
		echo '<legend>' . esc_html__( 'Which markets does the shop sell to?', 'konformia-shop-prufung' ) . '</legend>';
		echo '<label style="margin-right:1.5em;"><input type="checkbox" name="konformia_markt_eu" value="1"' . checked( false !== strpos( $markt, 'EU' ), true, false ) . ' /> ' . esc_html__( 'EU', 'konformia-shop-prufung' ) . '</label>';
		echo '<label><input type="checkbox" name="konformia_markt_us" value="1"' . checked( false !== strpos( $markt, 'US' ), true, false ) . ' /> ' . esc_html__( 'USA', 'konformia-shop-prufung' ) . '</label>';
		echo '</fieldset>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Check shop now', 'konformia-shop-prufung' ) . '</button></p>';
		echo '</form>';
	}

	if ( ! empty( $last_result ) && is_array( $last_result ) ) {
		$zahlen = isset( $last_result['zahlen'] ) && is_array( $last_result['zahlen'] ) ? $last_result['zahlen'] : null;

		echo '<h2>' . esc_html__( 'Last result', 'konformia-shop-prufung' ) . '</h2>';

		if ( null !== $zahlen ) {
			echo '<ul>';
			echo '<li>' . esc_html__( 'To fix:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['rot'] ?? 0 ) ) . '</li>';
			echo '<li>' . esc_html__( 'Notes:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['gelb'] ?? 0 ) ) . '</li>';
			echo '<li>' . esc_html__( 'Confirmed:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['gruen'] ?? 0 ) ) . '</li>';
			echo '<li>' . esc_html__( 'Not checkable:', 'konformia-shop-prufung' ) . ' ' . esc_html( (string) ( $zahlen['unpruefbar'] ?? 0 ) ) . '</li>';
			echo '</ul>';
		} else {
			echo '<p>' . esc_html__( 'The check is complete. We could not show the numbers here; the full report is ready.', 'konformia-shop-prufung' ) . '</p>';
		}

		if ( ! empty( $last_result['hinweis'] ) ) {
			echo '<p>' . esc_html( $last_result['hinweis'] ) . '</p>';
		}

		if ( ! empty( $last_result['href'] ) ) {
			echo '<p><a href="' . esc_url( $last_result['href'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open report', 'konformia-shop-prufung' ) . '</a></p>';
		}

		echo '<div class="card" style="max-width:640px;">';
		echo '<h2>' . esc_html__( 'More with an account on konformia.at', 'konformia-shop-prufung' ) . '</h2>';
		echo '<ul style="list-style:disc;padding-left:1.2em;">';
		echo '<li>' . esc_html__( 'The fix for every finding, as a task list sorted by where you do the work, with a jump to the right place here in wp-admin', 'konformia-shop-prufung' ) . '</li>';
		echo '<li>' . esc_html__( 'A check every week and an email when something changes', 'konformia-shop-prufung' ) . '</li>';
		echo '<li>' . esc_html__( 'Dashboard for your shops, report as PDF', 'konformia-shop-prufung' ) . '</li>';
		echo '<li>' . esc_html__( 'With Watchdog: a trust badge for your site', 'konformia-shop-prufung' ) . '</li>';
		echo '</ul>';
		echo '<p>' . esc_html__( '14 days free, no card, ends on its own. Start the trial in the report with your email address.', 'konformia-shop-prufung' ) . '</p>';
		echo '<p><a href="https://konformia.at/anmelden" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Already a customer? Sign in', 'konformia-shop-prufung' ) . '</a></p>';
		echo '</div>';
	}

	echo '<h2>' . esc_html__( 'Fix now', 'konformia-shop-prufung' ) . '</h2>';
	konformia_render_alt();
	konformia_render_schriften();
	konformia_render_schalter(
		'konformia_embeds',
		__( 'Load videos and maps only after a click', 'konformia-shop-prufung' ),
		__( 'Embedded videos from YouTube and Vimeo and maps from Google Maps send data to the provider when the page loads, before consent. When switched on, the plugin shows a button in their place; they load only after the click.', 'konformia-shop-prufung' ),
		__( 'Covers embeds in the content of pages and posts. If your cookie banner already blocks these services with its own placeholder, leave this off.', 'konformia-shop-prufung' ),
		'embeds'
	);
	if ( class_exists( 'WooCommerce' ) ) {
		konformia_render_schalter(
			'konformia_bestellknopf',
			__( 'Order button “Place order with obligation to pay”', 'konformia-shop-prufung' ),
			__( 'The button that submits the order must say clearly that the order costs money (Art. 8(2) Directive 2011/83/EU). When switched on, it reads “Place order with obligation to pay”, in German “Zahlungspflichtig bestellen”.', 'konformia-shop-prufung' ),
			__( 'Applies to the classic WooCommerce checkout. In the block checkout, change the text in the block editor on the “Place order” block.', 'konformia-shop-prufung' ),
			'bestellknopf'
		);
	}

	echo '</div>';
}
