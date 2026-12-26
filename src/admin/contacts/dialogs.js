/**
 * The list's dialogs: split a contact, merge contacts, delete contacts. Each reports what happened through onDone, which
 * the screen announces.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	RadioControl,
	SearchControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import {
	API,
	DialogButtons,
	HandleList,
	handleText,
	useDialogError,
} from './common';

/**
 * Split: moves the ticked handles of a contact to a new contact.
 *
 * @param {Object}                    props
 * @param {Object}                    props.item    The contact.
 * @param {(message: string) => void} props.onDone  Told what happened.
 * @param {() => void}                props.onClose Closes the dialog.
 */
export function SplitForm( { item, onDone, onClose } ) {
	const [ ticked, setTicked ] = useState( [] );
	const [ name, setName ] = useState( item.name );
	const [ busy, setBusy ] = useState( false );
	const [ errorElement, setError ] = useDialogError();
	const ready =
		ticked.length > 0 &&
		ticked.length < item.handles.length &&
		!! name.trim();

	const submit = async ( event ) => {
		event.preventDefault();
		if ( ! ready ) {
			return;
		}
		setBusy( true );
		try {
			const result = await apiFetch( {
				path: `${ API }/${ item.id }/split`,
				method: 'POST',
				data: { handles: ticked, name: name.trim() },
			} );
			onDone(
				sprintf(
					/* translators: 1: new contact's name, 2: number of handles moved, 3: the original contact's name. */
					_n(
						'New contact “%1$s” made with %2$d handle. The other handles stay with “%3$s”.',
						'New contact “%1$s” made with %2$d handles. The other handles stay with “%3$s”.',
						result.contact.handles.length,
						'flaghoist-outbound'
					),
					result.contact.name,
					result.contact.handles.length,
					result.original.name
				)
			);
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
		}
	};

	return (
		<form onSubmit={ submit } noValidate>
			{ errorElement }
			<p>
				{ sprintf(
					/* translators: %s: contact name. */
					__(
						'Tick the handles of “%s” that belong to someone else: they move to a new contact. Mentions already written keep pointing at this contact.',
						'flaghoist-outbound'
					),
					item.name
				) }
			</p>
			<fieldset className="flaghoist-outbound-choices">
				<legend className="flaghoist-outbound-label">
					{ __( 'Handles to move', 'flaghoist-outbound' ) }
				</legend>
				{ item.handles.map( ( handle ) => (
					<CheckboxControl
						key={ handle.id }
						__nextHasNoMarginBottom
						label={ handleText( handle ) }
						checked={ ticked.includes( handle.id ) }
						onChange={ ( on ) =>
							setTicked( ( current ) =>
								on
									? [ ...current, handle.id ]
									: current.filter(
											( id ) => id !== handle.id
										)
							)
						}
					/>
				) ) }
			</fieldset>
			{ ticked.length > 0 && ticked.length === item.handles.length && (
				<p className="flaghoist-outbound-help">
					{ __(
						'Leave at least one handle with this contact.',
						'flaghoist-outbound'
					) }
				</p>
			) }
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Name of the new contact', 'flaghoist-outbound' ) }
				value={ name }
				onChange={ setName }
				required
			/>
			<DialogButtons
				onCancel={ onClose }
				busy={ busy }
				disabled={ ! ready }
				label={ __( 'Move to a new contact', 'flaghoist-outbound' ) }
			/>
		</form>
	);
}

/**
 * A candidate of a merge, as a radio option's text: name, then handles.
 *
 * @param {Object} item Contact.
 * @return {string} Text.
 */
function candidateLabel( item ) {
	const handles = item.handles.map( handleText ).join( ', ' );
	return handles
		? sprintf(
				/* translators: 1: contact name, 2: its handles. */
				_x(
					'%1$s (%2$s)',
					'contact and handles',
					'flaghoist-outbound'
				),
				item.name,
				handles
			)
		: sprintf(
				/* translators: %s: contact name. */
				__( '%s (no handle)', 'flaghoist-outbound' ),
				item.name
			);
}

/**
 * Finds another contact to merge with (when the merge started from one contact).
 *
 * @param {Object}                 props
 * @param {Array}                  props.chosen Contacts already in the merge.
 * @param {(item: Object) => void} props.onAdd  Adds a contact to the merge.
 */
function FindContact( { chosen, onAdd } ) {
	const [ search, setSearch ] = useState( '' );
	const [ results, setResults ] = useState( null );

	useEffect( () => {
		const text = search.trim();
		if ( text.length < 2 ) {
			setResults( null );
			return undefined;
		}
		let current = true;
		const timer = setTimeout( () => {
			const query = new URLSearchParams( { search: text, per_page: 10 } );
			apiFetch( { path: `${ API }?${ query }` } )
				.then( ( answer ) => current && setResults( answer.items ) )
				.catch( () => current && setResults( [] ) );
		}, 300 );
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ search ] );

	const shown = ( results || [] ).filter(
		( item ) => ! chosen.some( ( other ) => other.id === item.id )
	);
	return (
		<div className="flaghoist-outbound-find">
			<SearchControl
				__nextHasNoMarginBottom
				// Its own id: DataViews bundles another copy of the components, whose search field also counts from 0,
				// and two equal ids would tie this label to the page's search field.
				id="flaghoist-outbound-merge-search"
				hideLabelFromVision={ false }
				label={ __(
					'Find the contact to merge with',
					'flaghoist-outbound'
				) }
				placeholder={ __(
					'Name, alternative name or handle',
					'flaghoist-outbound'
				) }
				value={ search }
				onChange={ setSearch }
			/>
			{ null !== results && ! shown.length && (
				<p className="flaghoist-outbound-help" role="status">
					{ __( 'No other contact matches.', 'flaghoist-outbound' ) }
				</p>
			) }
			{ shown.length > 0 && (
				<ul className="flaghoist-outbound-results">
					{ shown.map( ( item ) => (
						<li key={ item.id }>
							<span className="flaghoist-outbound-grow">
								<strong>{ item.name }</strong>
								<HandleList handles={ item.handles } />
							</span>
							<Button
								__next40pxDefaultSize
								variant="secondary"
								onClick={ () => onAdd( item ) }
								label={ sprintf(
									/* translators: %s: contact name. */
									__(
										'Add “%s” to the merge',
										'flaghoist-outbound'
									),
									item.name
								) }
								showTooltip={ false }
							>
								{ __( 'Add', 'flaghoist-outbound' ) }
							</Button>
						</li>
					) ) }
				</ul>
			) }
		</div>
	);
}

/**
 * Merge: the contacts chosen (two or more; from one contact, find the others), and which one stays.
 *
 * @param {Object}                    props
 * @param {Array}                     props.items   The contacts selected.
 * @param {(message: string) => void} props.onDone  Told what happened.
 * @param {() => void}                props.onClose Closes the dialog.
 */
export function MergeForm( { items, onDone, onClose } ) {
	const [ chosen, setChosen ] = useState( items );
	const [ keep, setKeep ] = useState( () => {
		// The one with the most handles stays, unless someone picks another.
		let best = items[ 0 ];
		items.forEach( ( item ) => {
			if ( item.handles.length > best.handles.length ) {
				best = item;
			}
		} );
		return best.id;
	} );
	const [ busy, setBusy ] = useState( false );
	const [ errorElement, setError ] = useDialogError();
	const ready = chosen.length > 1;

	const submit = async ( event ) => {
		event.preventDefault();
		if ( ! ready ) {
			return;
		}
		setBusy( true );
		try {
			const result = await apiFetch( {
				path: `${ API }/merge`,
				method: 'POST',
				data: { keep, ids: chosen.map( ( item ) => item.id ) },
			} );
			onDone(
				sprintf(
					/* translators: 1: name of the contact kept, 2: contacts merged into it, 3: handles moved, 4: identical handles kept once, 5: names added as alternative names, 6: texts whose mentions now point at the contact kept. */
					__(
						'Merged into “%1$s”. Contacts merged: %2$d. Handles moved: %3$d (identical ones kept once: %4$d). Names added as alternative names: %5$d. Texts with mentions updated: %6$d.',
						'flaghoist-outbound'
					),
					result.contact.name,
					result.merged,
					result.handles,
					result.duplicates,
					result.aliases,
					result.mentions
				)
			);
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
		}
	};

	return (
		<form onSubmit={ submit } noValidate>
			{ errorElement }
			<p>
				{ __(
					'Choose the contact to keep. Everything else comes to it: the handles, the names (as alternative names) and the mentions already written. The other contacts are then deleted.',
					'flaghoist-outbound'
				) }
			</p>
			<RadioControl
				label={ __( 'Contact to keep', 'flaghoist-outbound' ) }
				selected={ keep }
				options={ chosen.map( ( item ) => ( {
					value: item.id,
					label: candidateLabel( item ),
				} ) ) }
				onChange={ ( value ) => setKeep( Number( value ) ) }
			/>
			{ chosen.length > 1 && chosen.length > items.length && (
				<Button
					variant="link"
					onClick={ () => {
						setChosen( items );
						setKeep( items[ 0 ].id );
					} }
				>
					{ __( 'Start again', 'flaghoist-outbound' ) }
				</Button>
			) }
			{ chosen.length < 2 && (
				<FindContact
					chosen={ chosen }
					onAdd={ ( item ) =>
						setChosen( ( current ) => [ ...current, item ] )
					}
				/>
			) }
			<DialogButtons
				onCancel={ onClose }
				busy={ busy }
				disabled={ ! ready }
				label={ __( 'Merge', 'flaghoist-outbound' ) }
			/>
		</form>
	);
}

/**
 * Delete: asks first.
 *
 * @param {Object}                    props
 * @param {Array}                     props.items   The contacts.
 * @param {(message: string) => void} props.onDone  Told what happened.
 * @param {() => void}                props.onClose Closes the dialog.
 */
export function DeleteConfirm( { items, onDone, onClose } ) {
	const [ busy, setBusy ] = useState( false );
	const [ errorElement, setError ] = useDialogError();

	const remove = async () => {
		setBusy( true );
		try {
			const result = await apiFetch( {
				path: API,
				method: 'DELETE',
				data: { ids: items.map( ( item ) => item.id ) },
			} );
			onDone(
				sprintf(
					/* translators: %d: number of contacts. */
					_n(
						'%d contact deleted.',
						'%d contacts deleted.',
						result.deleted,
						'flaghoist-outbound'
					),
					result.deleted
				)
			);
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
		}
	};

	return (
		<div>
			{ errorElement }
			<p>
				{ 1 === items.length
					? sprintf(
							/* translators: %s: contact name. */
							__(
								'Delete “%s” and their handles?',
								'flaghoist-outbound'
							),
							items[ 0 ].name
						)
					: sprintf(
							/* translators: %d: number of contacts. */
							_n(
								'Delete %d contact and their handles?',
								'Delete %d contacts and their handles?',
								items.length,
								'flaghoist-outbound'
							),
							items.length
						) }
			</p>
			<p>
				{ __(
					'Texts not sent yet that mention them get the name as plain text instead. Sent posts are not changed.',
					'flaghoist-outbound'
				) }
			</p>
			{ busy && <Spinner /> }
			<DialogButtons
				onCancel={ onClose }
				busy={ busy }
				isDestructive
				onClick={ remove }
				label={ __( 'Delete', 'flaghoist-outbound' ) }
			/>
		</div>
	);
}
