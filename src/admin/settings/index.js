/**
 * The settings screens: a DataForm with a Save button, reading and saving through REST (Rest: /settings and
 * /network-settings); the result is announced to screen readers.
 *
 * - Site screen: where reminders (manual accounts) and review notices go; delete this site's data on uninstall.
 * - Network screen (plugin active for the whole network): delete the data on every site on uninstall.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Card, CardBody, Notice, Spinner } from '@wordpress/components';
import { DataForm, useFormValidity } from '@wordpress/dataviews/wp';
import { createRoot, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { API, CONFIG, useNotice } from '../variants/shared';
import './settings.scss';

const NETWORK = 'network' === CONFIG.scope;
const PATH = NETWORK ? `${ API }/network-settings` : `${ API }/settings`;

const FIELDS = [
	{
		id: 'notify',
		type: 'email',
		/* translators: Label of the settings field for the address that reminders are sent to. */
		label: __( 'E-mail for reminders', 'flaghoist-outbound' ),
		description: __(
			'Where the reminders for manual accounts (the text, ready to post by hand) and the “needs review” notices go. Empty: the site’s administration e-mail address (Settings, General).',
			'flaghoist-outbound'
		),
		placeholder: 'name@example.com',
		isValid: { maxLength: 254 },
	},
	{
		id: 'delete_data',
		type: 'boolean',
		Edit: 'toggle',
		label: NETWORK
			? __(
					'Delete data on every site on uninstall',
					'flaghoist-outbound'
				)
			: __( 'Delete data on uninstall', 'flaghoist-outbound' ),
		description: NETWORK
			? __(
					'When the plugin is deleted, also delete its data on every site of the network: contacts, posts not sent yet, publishing settings, other timelines, settings. What was sent stays on each timeline. Off: each site’s own setting decides. The other timelines’ saved application passwords are always deleted with the plugin, on every site.',
					'flaghoist-outbound'
				)
			: __(
					'When the plugin is deleted, also delete its data on this site: contacts, posts not sent yet, publishing settings, other timelines, settings. What was sent stays on the timeline, and the accounts’ connection details stay with Flaghoist Log. Off: everything else stays in the database. The other timelines’ saved application passwords are always deleted with the plugin.',
					'flaghoist-outbound'
				),
	},
];

const FIELD_IDS = NETWORK ? [ 'delete_data' ] : [ 'notify', 'delete_data' ];
const FORM = { layout: { type: 'regular' }, fields: FIELD_IDS };

function App() {
	const [ saved, setSaved ] = useState( null );
	const [ data, setData ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ failed, setFailed ] = useState( '' );
	const [ notice, notify ] = useNotice();
	const { isValid } = useFormValidity( data ?? {}, FIELDS, FORM );

	useEffect( () => {
		apiFetch( { path: PATH } )
			.then( ( values ) => {
				setSaved( values );
				setData( values );
			} )
			.catch( ( error ) => setFailed( error.message ) );
	}, [] );

	if ( ! data ) {
		return failed ? (
			<Notice status="error" isDismissible={ false }>
				{ failed }
			</Notice>
		) : (
			<Spinner />
		);
	}

	const changed = FIELD_IDS.some( ( key ) => data[ key ] !== saved[ key ] );

	const save = async ( event ) => {
		event.preventDefault();
		if ( ! changed || ! isValid ) {
			return;
		}
		setBusy( true );
		try {
			const values = await apiFetch( {
				path: PATH,
				method: 'POST',
				data: Object.fromEntries(
					FIELD_IDS.map( ( key ) => [
						key,
						'notify' === key
							? ( data[ key ] || '' ).trim()
							: data[ key ],
					] )
				),
			} );
			setSaved( values );
			setData( values );
			if ( ! NETWORK && data.notify?.trim() && ! values.notify ) {
				notify(
					'warning',
					__(
						'That is not an e-mail address: the site’s administration address is used.',
						'flaghoist-outbound'
					)
				);
			} else {
				notify(
					'success',
					__( 'Settings saved.', 'flaghoist-outbound' )
				);
			}
		} catch ( error ) {
			notify( 'error', error.message );
		}
		setBusy( false );
	};

	return (
		<div className="flaghoist-outbound-settings">
			{ notice }
			<Card>
				<CardBody>
					<form onSubmit={ save } noValidate>
						<DataForm
							data={ data }
							fields={ FIELDS }
							form={ FORM }
							onChange={ ( edits ) =>
								setData( ( current ) => ( {
									...current,
									...edits,
								} ) )
							}
						/>
						<div className="flaghoist-outbound-settings-actions">
							<Button
								__next40pxDefaultSize
								variant="primary"
								type="submit"
								isBusy={ busy }
								disabled={ ! changed || ! isValid || busy }
								accessibleWhenDisabled
							>
								{ __( 'Save changes', 'flaghoist-outbound' ) }
							</Button>
						</div>
					</form>
				</CardBody>
			</Card>
		</div>
	);
}

const root = document.getElementById( 'flaghoist-outbound-settings' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
