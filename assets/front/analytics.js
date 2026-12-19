/**
 * Google Analytics after consent (C3 R11; 1.1.1).
 *
 * Google's gtag.js is loaded only once the visitor has agreed to statistics cookies, as the site's consent banner tells
 * WordPress's consent API (the WP Consent API plugin, which the common banners support). No consent tool, no answer yet or
 * a refusal: nothing is asked of Google and nothing is sent. The page is the same for every visitor, so cached pages
 * follow each visitor's own choice. Consent withdrawn later stops Analytics at once, with Google's own `ga-disable-<ID>`
 * switch.
 */
( function () {
	'use strict';

	var settings = window.affibloomAnalytics;
	if ( ! settings || ! settings.ids || ! settings.ids.length ) {
		return;
	}
	var loaded = false;

	/**
	 * Whether the visitor has agreed to statistics cookies. The API answers yes to everyone while no banner has set a
	 * consent type, which is not an answer from the visitor, so that counts as no.
	 *
	 * @return {boolean} True only with a consent type and the API's yes.
	 */
	function agreed() {
		var type = window.wp_consent_type || ( window.waitfor_consent_hook ? '' : window.wp_fallback_consent_type );

		return !! type && 'function' === typeof window.wp_has_consent && true === window.wp_has_consent( 'statistics' );
	}

	/** Loads gtag.js for the first ID and configures every ID. */
	function load() {
		loaded = true;
		window.dataLayer = window.dataLayer || [];
		window.gtag =
			window.gtag ||
			function () {
				window.dataLayer.push( arguments );
			};
		window.gtag( 'js', new Date() );
		settings.ids.forEach( function ( id ) {
			window.gtag( 'config', id, settings.config );
		} );
		var script = document.createElement( 'script' );
		script.id = 'affibloom-gtag-js';
		script.async = true;
		script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent( settings.ids[ 0 ] );
		document.head.appendChild( script );
	}

	/**
	 * Follows the visitor's choice.
	 *
	 * @param {boolean} yes Whether statistics cookies are agreed to.
	 */
	function follow( yes ) {
		if ( loaded ) {
			settings.ids.forEach( function ( id ) {
				window[ 'ga-disable-' + id ] = ! yes;
			} );
		} else if ( yes ) {
			load();
		}
	}

	// The banner's answer, when the visitor gives or changes it.
	document.addEventListener( 'wp_listen_for_consent_change', function ( event ) {
		var changed = event.detail || {};
		if ( undefined !== changed.statistics ) {
			follow( 'allow' === changed.statistics );
		}
	} );
	// A banner that sets its consent type after the page has loaded.
	document.addEventListener( 'wp_consent_type_defined', function () {
		follow( agreed() );
	} );
	// The answer given on an earlier page; the consent API's script may come after this one.
	if ( 'complete' === document.readyState ) {
		follow( agreed() );
	} else {
		window.addEventListener( 'load', function () {
			follow( agreed() );
		} );
	}
} )();
