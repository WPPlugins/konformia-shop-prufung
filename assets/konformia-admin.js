/**
 * Fragt den laufenden Pruefauftrag bei konformia.at ab (ueber admin-ajax.php,
 * das serverseitig wp_remote_get() nutzt) und zeigt den jeweiligen
 * "schritt"-Text an. Sobald der Auftrag nicht mehr laeuft, laedt die Seite
 * neu, damit die Ergebnisanzeige vollstaendig serverseitig aus konformia.php
 * gerendert wird.
 */
( function () {
	'use strict';

	if ( typeof konformiaAdmin === 'undefined' || ! konformiaAdmin.job ) {
		return;
	}

	var tries = 0;
	var maxTries = parseInt( konformiaAdmin.maxPolls, 10 ) || 120;
	var interval = parseInt( konformiaAdmin.interval, 10 ) || 2500;
	var schrittEl = document.getElementById( 'konformia-schritt' );

	function zeigeWartetLaenger() {
		if ( schrittEl && konformiaAdmin.i18n && konformiaAdmin.i18n.dauert ) {
			schrittEl.textContent = konformiaAdmin.i18n.dauert;
		}
	}

	function poll() {
		tries++;

		var data = new URLSearchParams();
		data.append( 'action', 'konformia_poll' );
		data.append( 'job', konformiaAdmin.job );
		data.append( 'nonce', konformiaAdmin.nonce );

		fetch( konformiaAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: data.toString()
		} )
			.then( function ( res ) {
				return res.json();
			} )
			.then( function ( json ) {
				var payload = json && json.data ? json.data : {};

				if ( payload.status === 'laeuft' ) {
					if ( schrittEl && payload.schritt ) {
						schrittEl.textContent = payload.schritt;
					}
					if ( tries < maxTries ) {
						window.setTimeout( poll, interval );
					} else {
						zeigeWartetLaenger();
					}
					return;
				}

				// "fertig" oder "fehler": neu laden, damit die PHP-Seite das
				// gespeicherte Ergebnis bzw. die Fehlermeldung anzeigt.
				window.location.reload();
			} )
			.catch( function () {
				if ( tries < maxTries ) {
					window.setTimeout( poll, interval );
				} else {
					zeigeWartetLaenger();
				}
			} );
	}

	window.setTimeout( poll, interval );
} )();
