( function () {
	'use strict';

	var fix = new URLSearchParams( window.location.search ).get( 'konformia_fix' );
	var karte = fix && /^[a-z]+$/.test( fix ) ? document.getElementById( 'konformia-fix-' + fix ) : null;
	if ( karte ) {
		karte.style.outline = '2px solid #2271b1';
		karte.style.outlineOffset = '2px';
		karte.scrollIntoView();
	}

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
