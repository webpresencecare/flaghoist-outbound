/**
 * Adding and editing a contact: a DataForm in a dialog (name, alternative names, handles). The handles are a list of
 * rows (network, handle, optional profile address); a row keeps its id so the texts that chose that handle keep it.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	ExternalLink,
	Modal,
	Notice,
	SelectControl,
	TextControl,
	VisuallyHidden,
} from '@wordpress/components';
import { DataForm, useFormValidity } from '@wordpress/dataviews/wp';
import { dateI18n, getSettings } from '@wordpress/date';
import { useMemo, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { closeSmall } from '@wordpress/icons';

import { API, DialogButtons, useDialogError } from './common';

/**
 * A GMT time (Y-m-d H:i:s) as the site's date.
 *
 * @param {string} gmt Time.
 * @return {string} Date.
 */
export function siteDate( gmt ) {
	return gmt
		? dateI18n(
				getSettings().formats.date,
				`${ gmt.replace( ' ', 'T' ) }Z`
			)
		: '';
}

/**
 * Whether a handle row lacks its network.
 *
 * @param {Object} row Row.
 * @return {boolean} Incomplete.
 */
const lacksNetwork = ( row ) => !! row.handle.trim() && ! row.network_id;

/**
 * The handles list of the form.
 *
 * @param {Object}                  props
 * @param {Object}                  props.data     The contact being edited.
 * @param {Object}                  props.field    The field (its label).
 * @param {(edits: Object) => void} props.onChange Told the changed rows.
 * @param {Array}                   props.networks Networks a handle can be on.
 * @param {Object}                  props.nextKey  Counter for new rows' keys.
 */
function HandlesEdit( { data, field, onChange, networks, nextKey } ) {
	const rows = data.handles;
	const change = ( index, edits ) =>
		onChange( {
			handles: rows.map( ( row, at ) =>
				at === index ? { ...row, ...edits } : row
			),
		} );
	const add = () => {
		nextKey.current += 1;
		onChange( {
			handles: [
				...rows,
				{
					key: `new-${ nextKey.current }`,
					id: 0,
					network_id: networks[ 0 ]?.id ?? 0,
					handle: '',
					profile_url: '',
					url: '',
				},
			],
		} );
	};
	const options = [
		{ value: '', label: __( 'Choose a network', 'flaghoist-outbound' ) },
		...networks.map( ( network ) => ( {
			value: String( network.id ),
			label: network.label,
		} ) ),
	];
	const incomplete = rows.some( lacksNetwork );

	return (
		<fieldset className="flaghoist-outbound-handles">
			<legend className="flaghoist-outbound-label">
				{ field.label }
			</legend>
			{ ! rows.length && (
				<p className="flaghoist-outbound-help">
					{ __( 'No handle yet.', 'flaghoist-outbound' ) }
				</p>
			) }
			{ rows.map( ( row, index ) => {
				const network = networks.find(
					( item ) => item.id === row.network_id
				);
				return (
					<fieldset
						key={ row.key }
						className="flaghoist-outbound-handle-row"
					>
						<VisuallyHidden as="legend">
							{ sprintf(
								/* translators: %d: position of the handle in the list. */
								__( 'Handle %d', 'flaghoist-outbound' ),
								index + 1
							) }
						</VisuallyHidden>
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Network', 'flaghoist-outbound' ) }
							value={
								row.network_id ? String( row.network_id ) : ''
							}
							options={ options }
							onChange={ ( value ) =>
								change( index, {
									network_id: Number( value ) || 0,
								} )
							}
						/>
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							className="flaghoist-outbound-grow"
							label={ __( 'Handle', 'flaghoist-outbound' ) }
							value={ row.handle }
							placeholder={
								network?.example ||
								( 'fediverse' === network?.handle_style
									? 'name@server.example'
									: 'name' )
							}
							autoComplete="off"
							spellCheck={ false }
							onChange={ ( value ) =>
								change( index, { handle: value } )
							}
						/>
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							className="flaghoist-outbound-grow"
							type="url"
							label={ __(
								'Profile address (optional)',
								'flaghoist-outbound'
							) }
							value={ row.profile_url }
							placeholder="https://"
							onChange={ ( value ) =>
								change( index, { profile_url: value } )
							}
						/>
						<Button
							__next40pxDefaultSize
							className="flaghoist-outbound-remove"
							icon={ closeSmall }
							label={ sprintf(
								/* translators: %d: position of the handle in the list. */
								__( 'Remove handle %d', 'flaghoist-outbound' ),
								index + 1
							) }
							onClick={ () =>
								onChange( {
									handles: rows.filter(
										( _row, at ) => at !== index
									),
								} )
							}
						/>
						{ row.url && (
							<ExternalLink
								className="flaghoist-outbound-profile"
								href={ row.url }
							>
								{ __( 'Profile', 'flaghoist-outbound' ) }
							</ExternalLink>
						) }
					</fieldset>
				);
			} ) }
			{ incomplete && (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Choose the network of each handle.',
						'flaghoist-outbound'
					) }
				</Notice>
			) }
			<Button
				__next40pxDefaultSize
				variant="secondary"
				onClick={ add }
				disabled={ ! networks.length }
				accessibleWhenDisabled
			>
				{ __( 'Add handle', 'flaghoist-outbound' ) }
			</Button>
			<p className="flaghoist-outbound-help">
				{ __(
					'Type each handle without the leading @: Outbound adds it when it writes a mention. Bluesky: name.bsky.social or a custom domain. Fediverse: name@server.example (the server part matters: it is how the mention reaches people on other servers). Most other networks: the name. The profile address is only needed when the network cannot build it from the handle.',
					'flaghoist-outbound'
				) }
			</p>
			{ ! networks.length && (
				<p className="flaghoist-outbound-help">
					{ __(
						'There is no network yet: add one in Flaghoist Log first.',
						'flaghoist-outbound'
					) }
				</p>
			) }
		</fieldset>
	);
}

/**
 * The dialog adding or editing a contact.
 *
 * @param {Object}                 props
 * @param {Object}                 props.contact  The contact (an empty one to add).
 * @param {Array}                  props.networks Networks a handle can be on.
 * @param {(item: Object) => void} props.onSaved  Told the saved contact.
 * @param {() => void}             props.onClose  Closes the dialog.
 */
export default function ContactForm( { contact, networks, onSaved, onClose } ) {
	const nextKey = useRef( 0 );
	const [ data, setData ] = useState( () => ( {
		name: contact.name || '',
		aliases_text: ( contact.aliases || [] ).join( ', ' ),
		handles: ( contact.handles || [] ).map( ( handle ) => ( {
			...handle,
			key: `handle-${ handle.id }`,
			profile_url: handle.profile_url || '',
		} ) ),
	} ) );
	const [ busy, setBusy ] = useState( false );
	const [ errorElement, setError ] = useDialogError();

	const fields = useMemo(
		() => [
			{
				id: 'name',
				type: 'text',
				label: __( 'Name', 'flaghoist-outbound' ),
				isValid: { required: true, maxLength: 200 },
			},
			{
				id: 'aliases_text',
				type: 'text',
				label: __( 'Alternative names', 'flaghoist-outbound' ),
				description: __(
					'Other spellings, nicknames, display names on other networks; separated by commas. The @ list finds the contact by any of them.',
					'flaghoist-outbound'
				),
			},
			{
				id: 'handles',
				label: __( 'Handles', 'flaghoist-outbound' ),
				Edit: ( props ) => (
					<HandlesEdit
						{ ...props }
						networks={ networks }
						nextKey={ nextKey }
					/>
				),
				isValid: {
					custom: ( item ) =>
						item.handles.some( lacksNetwork )
							? __(
									'Choose the network of each handle.',
									'flaghoist-outbound'
								)
							: null,
				},
			},
		],
		[ networks ]
	);
	const form = useMemo(
		() => ( {
			layout: { type: 'regular' },
			fields: [ 'name', 'aliases_text', 'handles' ],
		} ),
		[]
	);
	const { validity, isValid } = useFormValidity( data, fields, form );

	const submit = async ( event ) => {
		event.preventDefault();
		if ( ! isValid || ! data.name.trim() ) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			const saved = await apiFetch( {
				path: contact.id ? `${ API }/${ contact.id }` : API,
				method: 'POST',
				data: {
					name: data.name.trim(),
					aliases: data.aliases_text
						.split( ',' )
						.map( ( alias ) => alias.trim() )
						.filter( Boolean ),
					handles: data.handles
						.filter( ( row ) => row.handle.trim() )
						.map( ( row ) => ( {
							id: row.id || 0,
							network_id: row.network_id,
							handle: row.handle.trim(),
							profile_url: row.profile_url.trim(),
						} ) ),
				},
			} );
			onSaved( saved );
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
		}
	};

	return (
		<Modal
			title={
				contact.id
					? __( 'Edit contact', 'flaghoist-outbound' )
					: __( 'Add contact', 'flaghoist-outbound' )
			}
			onRequestClose={ onClose }
			size="large"
			className="flaghoist-outbound-modal"
		>
			<form onSubmit={ submit } noValidate>
				{ errorElement }
				{ contact.from_text && (
					<Notice status="info" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: date. */
							__(
								'Added from a handle typed in a text, on %s: check the name and the handles. Saving marks the contact as checked.',
								'flaghoist-outbound'
							),
							siteDate( contact.from_text )
						) }
					</Notice>
				) }
				<DataForm
					data={ data }
					fields={ fields }
					form={ form }
					validity={ validity }
					onChange={ ( edits ) =>
						setData( ( current ) => ( { ...current, ...edits } ) )
					}
				/>
				<DialogButtons
					onCancel={ onClose }
					busy={ busy }
					disabled={ ! isValid }
					label={
						contact.id
							? __( 'Save contact', 'flaghoist-outbound' )
							: __( 'Add contact', 'flaghoist-outbound' )
					}
				/>
			</form>
		</Modal>
	);
}
