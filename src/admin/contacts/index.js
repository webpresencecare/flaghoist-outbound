/**
 * Contacts: the private directory behind mentions. A DataViews list paged on the server (a real directory holds
 * thousands of contacts): search across names, alternative names and handles, filters by network and by "added from a
 * text"; actions edit, split, merge and delete; adding and editing in a DataForm dialog; export and import under the
 * list. Everything goes through the plugin's REST routes (Rest_Contacts).
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Card, CardBody, CardHeader } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import { createRoot, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { API, HandleList, useNotice } from './common';
import ContactForm, { siteDate } from './contact-form';
import { DeleteConfirm, MergeForm, SplitForm } from './dialogs';
import Transfer from './transfer';
import './contacts.scss';

/** Where the view (columns, sort, contacts per page) is remembered, in this browser only. */
const VIEW_KEY = 'flaghoist-outbound-contacts-view';

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	filters: [],
	page: 1,
	perPage: 20,
	sort: { field: 'name', direction: 'asc' },
	titleField: 'name',
	fields: [ 'aliases', 'handles', 'from_text' ],
	layout: {},
};

/**
 * The view to start from: the default, with what this browser remembered.
 *
 * @return {Object} View.
 */
function startView() {
	try {
		const saved = JSON.parse(
			window.localStorage.getItem( VIEW_KEY ) || '{}'
		);
		return {
			...DEFAULT_VIEW,
			...( Array.isArray( saved.fields )
				? { fields: saved.fields }
				: {} ),
			...( saved.sort?.field ? { sort: saved.sort } : {} ),
			...( saved.perPage > 0 && saved.perPage <= 100
				? { perPage: saved.perPage }
				: {} ),
		};
	} catch {
		return DEFAULT_VIEW;
	}
}

/**
 * Remembers the view's columns, sort and page size in this browser.
 *
 * @param {Object} view View.
 */
function rememberView( view ) {
	try {
		window.localStorage.setItem(
			VIEW_KEY,
			JSON.stringify( {
				fields: view.fields,
				sort: view.sort,
				perPage: view.perPage,
			} )
		);
	} catch {
		// Storage blocked: the view is simply not remembered.
	}
}

/**
 * The list request for a view.
 *
 * @param {Object} view View.
 * @return {string} Query string.
 */
function listQuery( view ) {
	const query = {
		search: view.search || '',
		page: view.page || 1,
		per_page: view.perPage || 20,
		orderby: 'date' === view.sort?.field ? 'date' : 'name',
		order: 'desc' === view.sort?.direction ? 'desc' : 'asc',
	};
	( view.filters || [] ).forEach( ( filter ) => {
		if ( 'network' === filter.field && filter.value ) {
			query.network = filter.value;
		}
		if ( 'from_text' === filter.field && true === filter.value ) {
			query.from_text = 'true';
		}
	} );
	return new URLSearchParams( query ).toString();
}

function App() {
	const [ notice, notify ] = useNotice();
	const [ view, setView ] = useState( startView );
	const [ networks, setNetworks ] = useState( [] );
	const [ result, setResult ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ reload, setReload ] = useState( 0 );
	const [ editing, setEditing ] = useState( null );

	const refresh = () => setReload( ( count ) => count + 1 );

	useEffect( () => {
		apiFetch( { path: `${ API }/networks` } )
			.then( setNetworks )
			.catch( ( error ) => notify( 'error', error.message ) );
	}, [ notify ] );

	const query = listQuery( view );
	useEffect( () => {
		let current = true;
		setLoading( true );
		apiFetch( { path: `${ API }?${ query }` } )
			.then( ( answer ) => {
				if ( current ) {
					setResult( answer );
					setLoading( false );
				}
			} )
			.catch( ( error ) => {
				if ( current ) {
					setLoading( false );
					notify( 'error', error.message );
				}
			} );
		return () => {
			current = false;
		};
	}, [ query, reload, notify ] );

	// A page past the end (after deleting, or more per page): show the last one.
	useEffect( () => {
		if (
			result &&
			! result.items.length &&
			view.page > 1 &&
			result.pages
		) {
			setView( ( current ) => ( { ...current, page: result.pages } ) );
		}
	}, [ result, view.page ] );

	const changeView = ( next ) => {
		setView( next );
		rememberView( next );
	};

	/**
	 * After a dialog: says what happened and reloads the page of the list.
	 *
	 * @param {string}     message    What happened.
	 * @param {() => void} closeModal Closes the dialog.
	 */
	const done = ( message, closeModal ) => {
		closeModal?.();
		notify( 'success', message );
		refresh();
	};

	const fields = useMemo(
		() => [
			{
				id: 'name',
				type: 'text',
				label: __( 'Name', 'flaghoist-outbound' ),
				enableHiding: false,
			},
			{
				id: 'aliases',
				label: __( 'Alternative names', 'flaghoist-outbound' ),
				enableSorting: false,
				render: ( { item } ) => item.aliases.join( ', ' ),
			},
			{
				id: 'handles',
				label: __( 'Handles', 'flaghoist-outbound' ),
				enableSorting: false,
				render: ( { item } ) => <HandleList handles={ item.handles } />,
			},
			{
				id: 'network',
				type: 'integer',
				label: __( 'Networks', 'flaghoist-outbound' ),
				enableSorting: false,
				elements: networks.map( ( network ) => ( {
					value: network.id,
					label: network.label,
				} ) ),
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item } ) => item.handles[ 0 ]?.network_id ?? 0,
				render: ( { item } ) =>
					[
						...new Set(
							item.handles.map( ( handle ) => handle.network )
						),
					].join( ', ' ),
			},
			{
				id: 'from_text',
				type: 'boolean',
				label: __( 'Added from a text', 'flaghoist-outbound' ),
				enableSorting: false,
				elements: [
					{
						value: true,
						label: __( 'Not checked yet', 'flaghoist-outbound' ),
					},
				],
				filterBy: { operators: [ 'is' ] },
				getValue: ( { item } ) => !! item.from_text,
				render: ( { item } ) =>
					item.from_text
						? sprintf(
								/* translators: %s: date. */
								__(
									'Added from a text on %s, not checked yet',
									'flaghoist-outbound'
								),
								siteDate( item.from_text )
							)
						: '',
			},
			{
				id: 'date',
				type: 'text',
				label: __( 'Added', 'flaghoist-outbound' ),
				render: ( { item } ) => siteDate( item.date ),
			},
		],
		[ networks ]
	);

	const actions = [
		{
			id: 'edit',
			label: __( 'Edit', 'flaghoist-outbound' ),
			isPrimary: true,
			callback: ( [ item ] ) => setEditing( item ),
		},
		{
			id: 'split',
			label: __( 'Split', 'flaghoist-outbound' ),
			modalHeader: __( 'Split a contact', 'flaghoist-outbound' ),
			isEligible: ( item ) => item.handles.length > 1,
			RenderModal: ( { items, closeModal } ) => (
				<SplitForm
					item={ items[ 0 ] }
					onClose={ closeModal }
					onDone={ ( message ) => done( message, closeModal ) }
				/>
			),
		},
		{
			id: 'merge',
			label: __( 'Merge', 'flaghoist-outbound' ),
			modalHeader: __( 'Merge contacts', 'flaghoist-outbound' ),
			supportsBulk: true,
			RenderModal: ( { items, closeModal } ) => (
				<MergeForm
					items={ items }
					onClose={ closeModal }
					onDone={ ( message ) => done( message, closeModal ) }
				/>
			),
		},
		{
			id: 'delete',
			label: __( 'Delete', 'flaghoist-outbound' ),
			modalHeader: ( items ) =>
				1 === items.length
					? __( 'Delete contact', 'flaghoist-outbound' )
					: __( 'Delete contacts', 'flaghoist-outbound' ),
			isDestructive: true,
			supportsBulk: true,
			RenderModal: ( { items, closeModal } ) => (
				<DeleteConfirm
					items={ items }
					onClose={ closeModal }
					onDone={ ( message ) => done( message, closeModal ) }
				/>
			),
		},
	];

	const total = result?.total ?? 0;
	const filtered = !! view.search || !! view.filters?.length;

	return (
		<div className="flaghoist-outbound-contacts">
			{ notice }
			<Card className="flaghoist-outbound-card">
				<CardHeader>
					<h2 className="flaghoist-outbound-card-title">
						{ null === result
							? __( 'Contacts', 'flaghoist-outbound' )
							: sprintf(
									/* translators: %s: number of contacts. */
									_n(
										'%s contact',
										'%s contacts',
										total,
										'flaghoist-outbound'
									),
									total.toLocaleString()
								) }
					</h2>
					<Button
						__next40pxDefaultSize
						variant="primary"
						onClick={ () =>
							setEditing( { name: '', aliases: [], handles: [] } )
						}
					>
						{ __( 'Add contact', 'flaghoist-outbound' ) }
					</Button>
				</CardHeader>
				<CardBody>
					<p>
						{ __(
							'A private list of the people and organizations you mention: their names and their handles on each network. Never public: only people who may use Outbound see it. Each handle links to the profile.',
							'flaghoist-outbound'
						) }
					</p>
				</CardBody>
				<CardBody className="flaghoist-outbound-table">
					<DataViews
						data={ result?.items ?? [] }
						fields={ fields }
						view={ view }
						onChangeView={ changeView }
						actions={ actions }
						paginationInfo={ {
							totalItems: total,
							totalPages: result?.pages ?? 0,
						} }
						defaultLayouts={ { table: {} } }
						getItemId={ ( item ) => String( item.id ) }
						isLoading={ loading }
						searchLabel={ __(
							'Search names and handles',
							'flaghoist-outbound'
						) }
						empty={
							<p>
								{ filtered
									? __(
											'No contact matches.',
											'flaghoist-outbound'
										)
									: __(
											'No contacts yet.',
											'flaghoist-outbound'
										) }
							</p>
						}
					/>
				</CardBody>
			</Card>
			<Transfer notify={ notify } onImported={ refresh } />
			{ editing && (
				<ContactForm
					contact={ editing }
					networks={ networks }
					onClose={ () => setEditing( null ) }
					onSaved={ ( saved ) => {
						setEditing( null );
						done(
							editing.id
								? sprintf(
										/* translators: %s: contact name. */
										__(
											'Contact “%s” saved.',
											'flaghoist-outbound'
										),
										saved.name
									)
								: sprintf(
										/* translators: %s: contact name. */
										__(
											'Contact “%s” added.',
											'flaghoist-outbound'
										),
										saved.name
									)
						);
					} }
				/>
			) }
		</div>
	);
}

const root = document.getElementById( 'flaghoist-outbound-contacts' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
