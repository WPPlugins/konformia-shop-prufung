( function () {
	'use strict';

	document.addEventListener( 'click', function ( e ) {
		var knopf = e.target.closest ? e.target.closest( '.konformia-embed-laden' ) : null;
		if ( ! knopf ) {
			return;
		}
		var box = knopf.closest( '.konformia-embed' );
		var vorlage = box ? box.querySelector( 'template' ) : null;
		if ( ! vorlage ) {
			return;
		}
		box.replaceWith( vorlage.content.cloneNode( true ) );
	} );
}() );
