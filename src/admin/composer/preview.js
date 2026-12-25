/**
 * Previews: what a text becomes on an account, drawn from the server's parts (Mentions::preview_parts()): plain text,
 * a mention sent as a handle, a mention written as a name (no handle there, marked with *), and a typed `@handle` that
 * saving adds to the contacts (marked "new"). Never colour alone: each mark has a sign or a word.
 */
import { speak } from '@wordpress/a11y';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { call, useDebounced } from './common';

/**
 * Asks the server for previews while the text changes.
 *
 * @param {Object} args { text, account_ids } or { text, variant_id, choices }.
 * @return {Object} { first_url, previews, loading }.
 */
export function usePreviews( args ) {
	const key = useDebounced( JSON.stringify( args ), 400 );
	const [ state, setState ] = useState( {
		first_url: '',
		previews: [],
		loading: false,
	} );
	useEffect( () => {
		const data = JSON.parse( key );
		if ( ! data.variant_id && ! data.account_ids?.length ) {
			setState( { first_url: '', previews: [], loading: false } );
			return;
		}
		const controller = new window.AbortController();
		setState( ( current ) => ( { ...current, loading: true } ) );
		call( '/preview', data, {}, controller.signal )
			.then( ( answer ) =>
				setState( {
					first_url: answer.first_url || '',
					previews: answer.previews || [],
					loading: false,
				} )
			)
			.catch( () =>
				setState( ( current ) => ( { ...current, loading: false } ) )
			);
		return () => controller.abort();
	}, [ key ] );
	return state;
}

/**
 * The parts of a preview.
 *
 * @param {Object} props
 * @param {Array}  props.parts [ { type, text, name } ].
 */
function Parts( { parts } ) {
	return parts.map( ( part, index ) => {
		const key = `${ index }-${ part.type }`;
		if ( 'mention' === part.type ) {
			return (
				<span
					key={ key }
					className="flaghoist-outbound-part is-mention"
					title={ part.name }
				>
					{ part.text }
				</span>
			);
		}
		if ( 'missing' === part.type ) {
			return (
				<span
					key={ key }
					className="flaghoist-outbound-part is-missing"
				>
					{ part.text }
					<span aria-hidden="true">*</span>
					<span className="screen-reader-text">
						{ __( '(no handle here)', 'flaghoist-outbound' ) }
					</span>
				</span>
			);
		}
		if ( 'new' === part.type ) {
			return (
				<mark key={ key } className="flaghoist-outbound-part is-new">
					{ part.text }{ ' ' }
					<span className="flaghoist-outbound-part-tag">
						{ __( 'new', 'flaghoist-outbound' ) }
					</span>
				</mark>
			);
		}
		return <span key={ key }>{ part.text }</span>;
	} );
}

/**
 * The count against the limit, announced when the text goes over it or back under.
 *
 * @param {Object} props
 * @param {Object} props.preview Preview.
 */
export function Count( { preview } ) {
	const over = !! preview.over;
	const before = useRef( over );
	useEffect( () => {
		if ( before.current !== over ) {
			speak(
				over
					? sprintf(
							/* translators: 1: account, 2: characters over the limit. */
							__(
								'%1$s: %2$d characters over the limit.',
								'flaghoist-outbound'
							),
							preview.account,
							preview.count - preview.limit
						)
					: sprintf(
							/* translators: %s: account. */
							__(
								'%s: the text fits the limit again.',
								'flaghoist-outbound'
							),
							preview.account
						),
				over ? 'assertive' : 'polite'
			);
			before.current = over;
		}
	}, [ over, preview.account, preview.count, preview.limit ] );
	if ( ! preview.limit ) {
		return (
			<span className="flaghoist-outbound-count">
				{ sprintf(
					/* translators: %d: number of characters. */
					__( '%d characters', 'flaghoist-outbound' ),
					preview.count
				) }
			</span>
		);
	}
	return (
		<span
			className={ `flaghoist-outbound-count${ over ? ' is-over' : '' }` }
		>
			{ over
				? sprintf(
						/* translators: 1: characters, 2: limit, 3: characters over the limit. */
						__(
							'%1$d / %2$d: %3$d over the limit',
							'flaghoist-outbound'
						),
						preview.count,
						preview.limit,
						preview.count - preview.limit
					)
				: sprintf(
						/* translators: 1: characters, 2: limit. */
						__( '%1$d / %2$d', 'flaghoist-outbound' ),
						preview.count,
						preview.limit
					) }
		</span>
	);
}

/**
 * One account's preview.
 *
 * @param {Object}  props
 * @param {Object}  props.preview  Preview (Rest_Composer::preview_for()).
 * @param {boolean} props.showName Show the account's name (several previews).
 */
export function PreviewCard( { preview, showName = true } ) {
	return (
		<div className="flaghoist-outbound-preview">
			<div className="flaghoist-outbound-preview-head">
				{ showName ? <strong>{ preview.account }</strong> : <span /> }
				<Count preview={ preview } />
			</div>
			<div className="flaghoist-outbound-preview-text">
				<Parts parts={ preview.parts || [] } />
			</div>
			{ preview.missing?.length ? (
				<p className="flaghoist-outbound-preview-note is-missing">
					{ sprintf(
						/* translators: %s: names, comma separated. */
						__(
							'* No handle on this network for: %s. The name is published as plain text.',
							'flaghoist-outbound'
						),
						preview.missing.join( ', ' )
					) }
				</p>
			) : null }
			{ preview.new?.length ? (
				<p className="flaghoist-outbound-preview-note is-new">
					{ sprintf(
						/* translators: %s: @handles, comma separated. */
						__(
							'New: saving adds %s to your contacts.',
							'flaghoist-outbound'
						),
						preview.new
							.map( ( handle ) => '@' + handle )
							.join( ', ' )
					) }
				</p>
			) : null }
		</div>
	);
}

/**
 * Several previews, or a hint when there is none.
 *
 * @param {Object} props
 * @param {Array}  props.previews Previews.
 * @param {string} props.empty    Text when there is none.
 */
export function PreviewList( { previews, empty } ) {
	if ( ! previews.length ) {
		return empty ? (
			<p className="flaghoist-outbound-help">{ empty }</p>
		) : null;
	}
	return (
		<div className="flaghoist-outbound-previews">
			{ previews.map( ( preview ) => (
				<PreviewCard key={ preview.account_id } preview={ preview } />
			) ) }
		</div>
	);
}
