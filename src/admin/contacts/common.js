/**
 * What the Contacts screen's parts share: the REST base, a notice that screen readers also hear, a row of buttons, and
 * how a handle is written.
 */
import { speak } from '@wordpress/a11y';
import { Button, Notice } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __, _x, sprintf } from '@wordpress/i18n';

/** Boot data (Admin::boot_data()). */
export const CONFIG = window.flaghoistOutbound || {};

/** The contacts routes. */
export const API = `/${ CONFIG.rest || 'flaghoist-outbound/v1' }/contacts`;

/** Largest import file, in bytes (Contacts_Transfer::MAX_BYTES). */
export const MAX_BYTES = 20 * 1024 * 1024;

/**
 * A notice line that screen readers also hear.
 *
 * @return {Array} [ notice element, notify( status, message ) ].
 */
export function useNotice() {
	const [ notice, setNotice ] = useState( null );
	const notify = useCallback( ( status, message ) => {
		setNotice( message ? { status, message } : null );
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
			{ notice.message }
		</Notice>
	) : null;
	return [ element, notify ];
}

/**
 * An error line inside a dialog, also said to screen readers.
 *
 * @return {Array} [ error element, setError( message ) ].
 */
export function useDialogError() {
	const [ error, setErrorState ] = useState( '' );
	const setError = useCallback( ( message ) => {
		setErrorState( message || '' );
		if ( message ) {
			speak( message, 'assertive' );
		}
	}, [] );
	const element = error ? (
		<Notice status="error" isDismissible={ false }>
			{ error }
		</Notice>
	) : null;
	return [ element, setError ];
}

/**
 * Cancel and a main button, at the end of a dialog.
 *
 * @param {Object}     props
 * @param {() => void} props.onCancel      Closes the dialog.
 * @param {string}     props.label         Main button text.
 * @param {boolean}    props.busy          Working.
 * @param {boolean}    props.disabled      Main button unavailable.
 * @param {boolean}    props.isDestructive Main button deletes.
 * @param {() => void} props.onClick       Main button action (none: it submits the form).
 */
export function DialogButtons( {
	onCancel,
	label,
	busy = false,
	disabled = false,
	isDestructive = false,
	onClick,
} ) {
	return (
		<div className="flaghoist-outbound-buttons">
			<Button
				__next40pxDefaultSize
				variant="tertiary"
				onClick={ onCancel }
			>
				{
					/* translators: Button that closes a dialog or a form without changing anything. */
					__( 'Cancel', 'flaghoist-outbound' )
				}
			</Button>
			<Button
				__next40pxDefaultSize
				variant="primary"
				type={ onClick ? 'button' : 'submit' }
				onClick={ onClick }
				isBusy={ busy }
				isDestructive={ isDestructive }
				disabled={ busy || disabled }
				accessibleWhenDisabled
			>
				{ label }
			</Button>
		</div>
	);
}

/**
 * A handle as "Network: handle".
 *
 * @param {Object} handle Handle of an item (network, handle).
 * @return {string} Text.
 */
export function handleText( handle ) {
	return sprintf(
		/* translators: 1: network name, 2: handle. */
		_x( '%1$s: %2$s', 'network and handle', 'flaghoist-outbound' ),
		handle.network || __( 'Unknown network', 'flaghoist-outbound' ),
		handle.handle
	);
}

/**
 * A handle linked to the profile when an address is known.
 *
 * @param {Object} props
 * @param {Object} props.handle Handle of an item.
 */
export function HandleLink( { handle } ) {
	const text = handleText( handle );
	if ( ! handle.url ) {
		return <span>{ text }</span>;
	}
	return (
		<a href={ handle.url } target="_blank" rel="noopener noreferrer">
			{ text }
			<span className="screen-reader-text">
				{
					/* translators: accessibility text: the link opens a new tab. */
					__( '(opens in a new tab)', 'flaghoist-outbound' )
				}
			</span>
		</a>
	);
}

/**
 * A contact's handles, one per line.
 *
 * @param {Object} props
 * @param {Array}  props.handles Handles of an item.
 */
export function HandleList( { handles } ) {
	if ( ! handles?.length ) {
		return null;
	}
	return (
		<ul className="flaghoist-outbound-handle-list">
			{ handles.map( ( handle ) => (
				<li key={ handle.id }>
					<HandleLink handle={ handle } />
				</li>
			) ) }
		</ul>
	);
}
