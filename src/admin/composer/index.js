/**
 * The Write screen (the composer). Without `broadcast` in the address it writes a new broadcast; with
 * `broadcast=<id>` (and `variant=<id>`) it opens that broadcast and one of its variants. Everything goes through the
 * plugin's REST routes (Rest_Composer); the address follows what is open, so the browser's Back button works.
 */
import { Spinner } from '@wordpress/components';
import { createRoot, useEffect, useState } from '@wordpress/element';

import BroadcastView from './broadcast-view';
import { call, composerUrl, useNotice } from './common';
import NewBroadcast from './new-broadcast';
import './composer.scss';

/**
 * What the address opens.
 *
 * @return {Object} { broadcast, variant }.
 */
function placeFromAddress() {
	const params = new URLSearchParams( window.location.search );
	return {
		broadcast: Number( params.get( 'broadcast' ) ) || 0,
		variant: Number( params.get( 'variant' ) ) || 0,
	};
}

/**
 * The screen.
 */
function App() {
	const [ place, setPlace ] = useState( placeFromAddress );
	const [ setup, setSetup ] = useState( null );
	const [ ai, setAi ] = useState( false );
	const [ notice, notify ] = useNotice();

	useEffect( () => {
		call( '/composer' )
			.then( setSetup )
			.catch( ( failure ) => notify( 'error', failure.message ) );
		// Whether AI suggestions are offered: asked apart, so the screen never waits on it.
		call( '/ai' )
			.then( ( answer ) => setAi( !! answer.available ) )
			.catch( () => setAi( false ) );
	}, [ notify ] );

	useEffect( () => {
		const back = () => setPlace( placeFromAddress() );
		window.addEventListener( 'popstate', back );
		return () => window.removeEventListener( 'popstate', back );
	}, [] );

	const open = ( broadcast, variant = 0 ) => {
		window.history.pushState( null, '', composerUrl( broadcast, variant ) );
		setPlace( { broadcast, variant } );
	};

	let body = <Spinner />;
	if ( setup && place.broadcast ) {
		body = (
			<BroadcastView
				id={ place.broadcast }
				variantId={ place.variant }
				setup={ setup }
				ai={ ai }
				onOpen={ open }
				notify={ notify }
			/>
		);
	} else if ( setup ) {
		body = (
			<NewBroadcast setup={ setup } onOpen={ open } notify={ notify } />
		);
	}

	return (
		<div className="flaghoist-outbound-composer">
			{ notice }
			{ body }
		</div>
	);
}

const root = document.getElementById( 'flaghoist-outbound-composer' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
