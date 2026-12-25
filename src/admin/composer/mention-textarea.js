/**
 * A text field with the @ search: typing @ and a few letters lists matching contacts (name, alternative name or
 * handle); choosing one puts its token `{{contact:ID}}` in place of what was typed, and "Only the first of the names"
 * puts `{{contact:ID|first}}`. Down arrow moves into the list, Escape closes it.
 */
import { speak } from '@wordpress/a11y';
import { Button, TextareaControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { call, useId } from './common';

/**
 * The @ query at the caret, if any: an @ at the start or after a space or punctuation (not in an e-mail address or a
 * typed handle such as name@server), followed by letters without a space.
 *
 * @param {string} text  Text.
 * @param {number} caret Caret position.
 * @return {?Object} { start, end, query } or null.
 */
export function mentionQuery( text, caret ) {
	const before = text.slice( 0, caret );
	const at = before.lastIndexOf( '@' );
	if ( at < 0 ) {
		return null;
	}
	const query = before.slice( at + 1 );
	if ( ! query.length || query.length > 50 || /\s/u.test( query ) ) {
		return null;
	}
	const previous = at > 0 ? before[ at - 1 ] : '';
	if ( previous && /[\p{L}\p{N}_@\/.:+-]/u.test( previous ) ) {
		return null;
	}
	return { start: at, end: caret, query };
}

/**
 * The field.
 *
 * @param {Object}                 props
 * @param {string}                 props.label      Label.
 * @param {string}                 props.value      Text.
 * @param {(text: string) => void} props.onChange   Receives the text.
 * @param {string}                 props.help       Help under the field.
 * @param {Object}                 props.searchArgs `account_ids` or `variant_id`: where the text goes.
 * @param {number}                 props.rows       Rows.
 * @param {boolean}                props.disabled   Read only.
 * @param {string}                 props.className  Class.
 */
export default function MentionTextarea( {
	label,
	value,
	onChange,
	help,
	searchArgs,
	rows = 6,
	disabled = false,
	className = '',
} ) {
	const field = useRef( null );
	const list = useRef( null );
	const listId = useId( 'flaghoist-outbound-mentions' );
	const [ match, setMatch ] = useState( null );
	const [ results, setResults ] = useState( [] );
	const caretAfter = useRef( null );
	const searchKey = JSON.stringify( searchArgs || {} );

	// The caret after an inserted token, once React has drawn the new text.
	useEffect( () => {
		if ( null !== caretAfter.current && field.current ) {
			field.current.focus();
			field.current.setSelectionRange(
				caretAfter.current,
				caretAfter.current
			);
			caretAfter.current = null;
		}
	}, [ value ] );

	useEffect( () => {
		if ( ! match ) {
			setResults( [] );
			return;
		}
		const controller = new window.AbortController();
		const timer = setTimeout( () => {
			call(
				'/mentions/search',
				null,
				{ search: match.query, ...JSON.parse( searchKey ) },
				controller.signal
			)
				.then( ( answer ) => {
					const contacts = answer.contacts || [];
					setResults( contacts );
					speak(
						contacts.length
							? sprintf(
									/* translators: %d: number of contacts. */
									_n(
										'%d contact found. Press the down arrow to choose.',
										'%d contacts found. Press the down arrow to choose.',
										contacts.length,
										'flaghoist-outbound'
									),
									contacts.length
								)
							: __( 'No contact found.', 'flaghoist-outbound' )
					);
				} )
				.catch( () => {} );
		}, 250 );
		return () => {
			clearTimeout( timer );
			controller.abort();
		};
	}, [ match, searchKey ] );

	const follow = () => {
		const element = field.current;
		if ( ! element ) {
			return;
		}
		const next = mentionQuery( element.value, element.selectionStart );
		setMatch( ( current ) =>
			current?.query === next?.query && current?.start === next?.start
				? current
				: next
		);
	};

	const close = () => {
		setMatch( null );
		setResults( [] );
	};

	const insert = ( contact, first ) => {
		if ( ! match ) {
			return;
		}
		const token = `{{contact:${ contact.id }${ first ? '|first' : '' }}}`;
		caretAfter.current = match.start + token.length;
		onChange(
			value.slice( 0, match.start ) + token + value.slice( match.end )
		);
		close();
		speak(
			sprintf(
				/* translators: %s: contact name. */
				__( '%s mentioned.', 'flaghoist-outbound' ),
				contact.name
			)
		);
	};

	const onKeyDown = ( event ) => {
		if ( ! results.length ) {
			return;
		}
		if ( 'ArrowDown' === event.key ) {
			event.preventDefault();
			list.current?.querySelector( 'button' )?.focus();
		} else if ( 'Escape' === event.key ) {
			event.preventDefault();
			close();
		}
	};

	const onListKeyDown = ( event ) => {
		const buttons = Array.from(
			list.current?.querySelectorAll( 'button' ) || []
		);
		const index = buttons.indexOf(
			event.target.ownerDocument.activeElement
		);
		if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
			event.preventDefault();
			const step = 'ArrowDown' === event.key ? 1 : -1;
			const next = index + step;
			if ( next < 0 ) {
				field.current?.focus();
			} else if ( buttons[ next ] ) {
				buttons[ next ].focus();
			}
		} else if ( 'Escape' === event.key ) {
			event.preventDefault();
			close();
			field.current?.focus();
		}
	};

	return (
		<div className={ `flaghoist-outbound-mention-field ${ className }` }>
			<TextareaControl
				__nextHasNoMarginBottom
				ref={ field }
				label={ label }
				help={ help }
				value={ value }
				rows={ rows }
				disabled={ disabled }
				aria-controls={ results.length ? listId : undefined }
				onChange={ ( text ) => {
					onChange( text );
					// The caret has moved with the text: read it after the change.
					window.requestAnimationFrame( follow );
				} }
				onKeyUp={ ( event ) => {
					if (
						! [
							'ArrowDown',
							'ArrowUp',
							'Escape',
							'Enter',
						].includes( event.key )
					) {
						follow();
					}
				} }
				onClick={ follow }
				onKeyDown={ onKeyDown }
			/>
			{ results.length ? (
				// Arrow keys move between the buttons of the list (one list, many rows).
				// eslint-disable-next-line jsx-a11y/no-static-element-interactions
				<div
					className="flaghoist-outbound-mention-results"
					id={ listId }
					ref={ list }
					onKeyDown={ onListKeyDown }
				>
					<p className="screen-reader-text">
						{ __(
							'Contacts to mention. Up and down arrows move, Escape closes.',
							'flaghoist-outbound'
						) }
					</p>
					<ul>
						{ results.map( ( contact ) => (
							<li key={ contact.id }>
								<Button
									variant="tertiary"
									className="flaghoist-outbound-mention-result"
									onClick={ () => insert( contact, false ) }
								>
									<span className="flaghoist-outbound-mention-name">
										{ contact.name }
									</span>
									{ contact.handles?.length ? (
										<span className="flaghoist-outbound-mention-handles">
											{ contact.handles
												.map( ( row ) =>
													sprintf(
														/* translators: 1: @handle, 2: network name. */
														__(
															'@%1$s (%2$s)',
															'flaghoist-outbound'
														),
														row.handle,
														row.network
													)
												)
												.join( ', ' ) }
										</span>
									) : null }
								</Button>
								{ contact.first ? (
									<Button
										variant="link"
										className="flaghoist-outbound-mention-first"
										label={ sprintf(
											/* translators: %s: contact name. */
											__(
												'Mention %s with only the first of the names where there is no handle',
												'flaghoist-outbound'
											),
											contact.name
										) }
										showTooltip={ false }
										onClick={ () =>
											insert( contact, true )
										}
									>
										{ __(
											'Only the first of the names',
											'flaghoist-outbound'
										) }
									</Button>
								) : null }
							</li>
						) ) }
					</ul>
				</div>
			) : null }
		</div>
	);
}
