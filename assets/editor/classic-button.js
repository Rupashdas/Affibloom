/* global tinymce */
/**
 * The Classic editor's **Add A Display** (F4 R60-R63, Task ED1): a TinyMCE button that opens the block's display modal
 * (EditorAssets enqueues its script) and inserts the chosen display's shortcode at the cursor. The shortcode is the one
 * the block would show (POST /editor/preview answers it); the Classic editor shows no preview (R63).
 */
( function () {
	'use strict';

	const config = window.affibloomEditor || {};
	const words = config.classic || {};
	const buttons = [];

	const show = function () {
		const ready = !! window.affibloomDisplayModal;
		buttons.forEach( function ( button ) {
			button.text( ready ? words.add : words.failed );
			button.disabled( ! ready );
		} );
	};

	// A button drawn before the modal's script ran is brought up to date.
	window.addEventListener( 'load', show );

	tinymce.PluginManager.add( 'affibloom_display', function ( editor ) {
		editor.addButton( 'affibloom_display', {
			text: words.add,
			icon: false,
			tooltip: words.add,
			onPostRender() {
				buttons.push( this );
				show();
			},
			onclick() {
				if ( ! window.affibloomDisplayModal ) {
					return;
				}
				window.affibloomDisplayModal.open( {
					opener: null,
					// The chosen display as its shortcode, at the cursor (R63).
					insert( attributes ) {
						window.wp
							.apiFetch( {
								path: '/affibloom/v1/editor/preview',
								method: 'POST',
								data: { attributes },
							} )
							.then( function ( answer ) {
								if ( answer.data.shortcode ) {
									editor.insertContent(
										answer.data.shortcode
									);
								}
							} );
					},
				} );
			},
		} );
	} );
} )();
