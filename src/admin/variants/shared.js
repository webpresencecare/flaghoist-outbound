/**
 * Parts the Posts, Calendar, Accounts and Settings screens share: the boot data, the REST namespace, a notice that
 * screen readers also hear, and a confirmation for actions that cannot be undone.
 */
import { speak } from '@wordpress/a11y';
import { Button, Notice } from '@wordpress/components';
import { useCallback, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import './shared.scss';

/** What every screen starts with (Admin::boot_data()). */
export const CONFIG = window.flaghoistOutbound || {};

/** The REST namespace. */
export const API = '/' + ( CONFIG.rest || 'flaghoist-outbound/v1' );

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
 * Asks before doing something; the server says why when it refuses.
 *
 * @param {Object}              props
 * @param {string}              props.message       The question.
 * @param {string}              props.confirmLabel  The button that does it.
 * @param {boolean}             props.isDestructive Whether it deletes something.
 * @param {() => Promise<void>} props.onConfirm     Does it; throws on error.
 * @param {() => void}          props.onClose       Closes the dialog.
 * @param {Object}              props.children      Shown under the question (a field).
 * @param {boolean}             props.disabled      Whether the button is unavailable (a field is not filled in).
 */
export function Confirm( {
	message,
	confirmLabel,
	isDestructive = false,
	onConfirm,
	onClose,
	children,
	disabled = false,
} ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const submit = async ( event ) => {
		event.preventDefault();
		if ( disabled ) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			await onConfirm();
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
			speak( requestError.message, 'assertive' );
		}
	};
	return (
		<form className="flaghoist-outbound-confirm" onSubmit={ submit }>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p>{ message }</p>
			{ children }
			<div className="flaghoist-outbound-buttons">
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{
						/* translators: Button that closes a dialog or a form without changing anything. */
						__( 'Cancel', 'flaghoist-outbound' )
					}
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					type="submit"
					isDestructive={ isDestructive }
					isBusy={ busy }
					disabled={ busy || disabled }
					accessibleWhenDisabled
				>
					{ confirmLabel }
				</Button>
			</div>
		</form>
	);
}

/**
 * Black or white text, whichever reads better on a colour.
 *
 * @param {string} color #rrggbb.
 * @return {string} #000000 or #ffffff.
 */
export function contrastColor( color ) {
	const match = /^#([0-9a-f]{6})$/i.exec( color || '' );
	if ( ! match ) {
		return '#ffffff';
	}
	const channel = ( start ) => {
		const value =
			parseInt( match[ 1 ].slice( start, start + 2 ), 16 ) / 255;
		return value <= 0.03928
			? value / 12.92
			: Math.pow( ( value + 0.055 ) / 1.055, 2.4 );
	};
	const luminance =
		0.2126 * channel( 0 ) + 0.7152 * channel( 2 ) + 0.0722 * channel( 4 );
	// Contrast with white (1.05 / (L + 0.05)) against contrast with black ((L + 0.05) / 0.05).
	return 1.05 / ( luminance + 0.05 ) >= ( luminance + 0.05 ) / 0.05
		? '#ffffff'
		: '#000000';
}

/** The colour of a project without one (WordPress's admin blue). */
export const DEFAULT_COLOR = '#2271b1';
