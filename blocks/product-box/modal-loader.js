/**
 * Whether the display modal's script (assets/editor/display-modal.js) has run. EditorAssets enqueues it in the footer,
 * so it has by the time the editor draws a block; when it did not (blocked or failed), the block says so.
 */
import { useEffect, useState } from '@wordpress/element';

/**
 * The modal's state for a block.
 *
 * @return {string} 'ready', 'loading' or 'error'.
 */
export function useModalState() {
	const [ current, setCurrent ] = useState(
		window.affibloomDisplayModal ? 'ready' : 'loading'
	);
	useEffect( () => {
		if ( 'ready' === current ) {
			return undefined;
		}
		const check = () =>
			setCurrent( window.affibloomDisplayModal ? 'ready' : 'error' );
		if ( 'complete' === document.readyState ) {
			check();
			return undefined;
		}
		window.addEventListener( 'load', check );
		return () => window.removeEventListener( 'load', check );
	}, [ current ] );
	return current;
}
