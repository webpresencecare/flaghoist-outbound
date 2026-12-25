/**
 * What the composer's parts share: the boot data, the REST paths, a notice screen readers also hear, and small helpers.
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { Notice } from '@wordpress/components';
import {
	createInterpolateElement,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/** Boot data (Admin::boot_data()). */
export const BOOT = window.flaghoistOutbound || {};

/** The REST namespace. */
export const API = '/' + ( BOOT.rest || 'flaghoist-outbound/v1' );

/**
 * A REST path with query arguments (arrays as `key[]`).
 *
 * @param {string} route Path under the namespace.
 * @param {Object} query Arguments.
 * @return {string} Path.
 */
export function path( route, query = {} ) {
	const params = new URLSearchParams();
	Object.entries( query ).forEach( ( [ key, value ] ) => {
		if ( Array.isArray( value ) ) {
			value.forEach( ( item ) => params.append( `${ key }[]`, item ) );
		} else if ( undefined !== value && null !== value && '' !== value ) {
			params.append( key, value );
		}
	} );
	const search = params.toString();
	return API + route + ( search ? '?' + search : '' );
}

/**
 * Calls a route of the plugin.
 *
 * @param {string} route  Path under the namespace.
 * @param {Object} data   Body (POST) or null (GET).
 * @param {Object} query  Query arguments.
 * @param {Object} signal AbortSignal.
 * @return {Promise<Object>} Answer.
 */
export function call( route, data = null, query = {}, signal = undefined ) {
	return apiFetch( {
		path: path( route, query ),
		method: data ? 'POST' : 'GET',
		data: data || undefined,
		signal,
	} );
}

/**
 * A notice line that screen readers also hear.
 *
 * @return {Array} [ notice element, notify( status, message, children ) ].
 */
export function useNotice() {
	const [ notice, setNotice ] = useState( null );
	const notify = useCallback( ( status, message, extra = null ) => {
		setNotice( message ? { status, message, extra } : null );
		if ( message ) {
			speak( message, 'error' === status ? 'assertive' : 'polite' );
		}
	}, [] );
	const element = notice ? (
		<Notice
			status={ notice.status }
			onRemove={ () => setNotice( null ) }
			className="flaghoist-outbound-notice"
		>
			<p>{ notice.message }</p>
			{ notice.extra }
		</Notice>
	) : null;
	return [ element, notify ];
}

/**
 * A value that follows another one after a pause (typing).
 *
 * @param {string} value Value (a string, so comparing is cheap).
 * @param {number} delay Milliseconds.
 * @return {string} The value, late.
 */
export function useDebounced( value, delay = 400 ) {
	const [ late, setLate ] = useState( value );
	useEffect( () => {
		const timer = setTimeout( () => setLate( value ), delay );
		return () => clearTimeout( timer );
	}, [ value, delay ] );
	return late;
}

let counter = 0;

/**
 * A unique id for an element (labels, descriptions).
 *
 * @param {string} prefix Prefix.
 * @return {string} Id.
 */
export function useId( prefix ) {
	const ref = useRef( null );
	if ( null === ref.current ) {
		counter += 1;
		ref.current = `${ prefix }-${ counter }`;
	}
	return ref.current;
}

/**
 * The contacts filed from typed `@handles`, for a notice.
 *
 * @param {Object} props
 * @param {Array}  props.added [ { contact_id, handle, network, new, url } ].
 * @return {?Element} Sentence and list, or null.
 */
export function AddedContacts( { added } ) {
	if ( ! added?.length ) {
		return null;
	}
	return (
		<div className="flaghoist-outbound-added">
			<p>{ addedMessage( added ) }</p>
			<ul>
				{ added.map( ( row ) => {
					const sentence = row.new
						? // translators: <contact/>: the handle and its network, a link to the contact.
							__(
								'<contact/> new contact: give it the person’s name',
								'flaghoist-outbound'
							)
						: // translators: <contact/>: the handle and its network, a link to the contact.
							__(
								'<contact/> added to an existing contact',
								'flaghoist-outbound'
							);
					return (
						<li key={ `${ row.contact_id }-${ row.handle }` }>
							{ createInterpolateElement( sentence, {
								contact: (
									<a href={ row.url }>
										{ sprintf(
											/* translators: 1: @handle, 2: network name. */
											__(
												'@%1$s (%2$s)',
												'flaghoist-outbound'
											),
											row.handle,
											row.network
										) }
									</a>
								),
							} ) }
						</li>
					);
				} ) }
			</ul>
		</div>
	);
}

/**
 * The sentence above AddedContacts.
 *
 * @param {Array} added Rows.
 * @return {string} Sentence, or ''.
 */
export function addedMessage( added ) {
	if ( ! added?.length ) {
		return '';
	}
	return sprintf(
		/* translators: %d: number of @handles. */
		_n(
			'%d @handle you typed was added to your contacts:',
			'%d @handles you typed were added to your contacts:',
			added.length,
			'flaghoist-outbound'
		),
		added.length
	);
}

/**
 * Accounts grouped by project, in the projects' order (accounts of a project that no longer exists last).
 *
 * @param {Array} accounts Accounts (Rest_Composer::account_data()).
 * @param {Array} projects Projects.
 * @return {Array} [ { id, name, accounts } ].
 */
export function byProject( accounts, projects ) {
	const groups = projects.map( ( project ) => ( {
		id: project.id,
		name: project.name,
		accounts: accounts.filter(
			( account ) => account.project_id === project.id
		),
	} ) );
	const known = new Set( projects.map( ( project ) => project.id ) );
	const others = accounts.filter(
		( account ) => ! known.has( account.project_id )
	);
	if ( others.length ) {
		groups.push( {
			id: 0,
			name: __( 'No project', 'flaghoist-outbound' ),
			accounts: others,
		} );
	}
	return groups.filter( ( group ) => group.accounts.length );
}

/**
 * The composer's address for a broadcast and variant.
 *
 * @param {number} broadcast Broadcast id (0: a new one).
 * @param {number} variant   Variant id (0: none).
 * @return {string} Address.
 */
export function composerUrl( broadcast, variant = 0 ) {
	const url = new URL( window.location.href );
	url.searchParams.delete( 'broadcast' );
	url.searchParams.delete( 'variant' );
	if ( broadcast ) {
		url.searchParams.set( 'broadcast', broadcast );
	}
	if ( variant ) {
		url.searchParams.set( 'variant', variant );
	}
	return url.toString();
}
