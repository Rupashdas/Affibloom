/**
 * The broken links notice on WordPress's Dashboard: its dismiss button (added by WordPress's common.js) is remembered
 * for the person, through POST /affibloom/v1/notices/broken-links/dismiss. wp.apiFetch sends the REST nonce.
 */
( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		if (
			event.target.closest(
				'[data-affibloom-broken-links] .notice-dismiss'
			)
		) {
			window.wp.apiFetch( {
				path: '/affibloom/v1/notices/broken-links/dismiss',
				method: 'POST',
			} );
		}
	} );
} )();
