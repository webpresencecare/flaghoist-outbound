/**
 * Posts: every variant (one per account a post goes to) in a DataViews table, read page by page from the server
 * (Rest_Variants). Without a status filter it shows everything not sent yet and what was sent in the last 30 days.
 * Row actions: edit in the composer, send now, back to draft, retry, mark as posted (manual accounts), delete (never a
 * sent one), and view on the timeline.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, ExternalLink, TextControl } from '@wordpress/components';
import { DataViews } from '@wordpress/dataviews/wp';
import { createRoot, useEffect, useMemo, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { pencil, trash } from '@wordpress/icons';

import { API, CONFIG, Confirm, DEFAULT_COLOR, useNotice } from './shared';
import './screen.scss';

const URLS = CONFIG.urls || {};

/** Field id => query parameter of the list route. */
const FILTER_PARAMS = {
	status: 'status',
	account_id: 'account',
	network_id: 'network',
	project_id: 'project',
};

const DEFAULT_VIEW = {
	type: 'table',
	search: '',
	filters: [],
	page: 1,
	perPage: 20,
	sort: { field: 'date', direction: 'desc' },
	titleField: 'text',
	// The network is in the account (and stays a filter and a column to add): the table then fits the screen.
	fields: [ 'status', 'account_id', 'project_id', 'date', 'links' ],
	layout: {},
};

/**
 * The list route's address for a view.
 *
 * @param {Object} view DataViews view.
 * @return {string} Path.
 */
function listPath( view ) {
	const params = new URLSearchParams();
	params.set( 'page', String( view.page || 1 ) );
	params.set( 'per_page', String( view.perPage || 20 ) );
	params.set( 'order', 'asc' === view.sort?.direction ? 'asc' : 'desc' );
	if ( view.search ) {
		params.set( 'search', view.search );
	}
	( view.filters || [] ).forEach( ( filter ) => {
		const key = FILTER_PARAMS[ filter.field ];
		let values = [];
		if ( Array.isArray( filter.value ) ) {
			values = filter.value;
		} else if ( undefined !== filter.value && '' !== filter.value ) {
			values = [ filter.value ];
		}
		if ( key ) {
			values.forEach( ( value ) =>
				params.append( `${ key }[]`, String( value ) )
			);
		}
	} );
	return `${ API }/variants?${ params.toString() }`;
}

/**
 * A project's name with its colour (the name is always there: the colour is never the only sign).
 *
 * @param {Object} props
 * @param {string} props.name  Project name.
 * @param {string} props.color #rrggbb.
 */
function Project( { name, color } ) {
	if ( ! name ) {
		return <span>{ __( 'No project', 'flaghoist-outbound' ) }</span>;
	}
	return (
		<span className="flaghoist-outbound-project">
			<span
				className="flaghoist-outbound-swatch"
				style={ { backgroundColor: color || DEFAULT_COLOR } }
				aria-hidden="true"
			/>
			{ name }
		</span>
	);
}

/**
 * Asks for the address of a post made by hand.
 *
 * @param {Object}                         props
 * @param {Object}                         props.item    The variant.
 * @param {(url: string) => Promise<void>} props.onMark  Marks it; throws on error.
 * @param {() => void}                     props.onClose Closes the dialog.
 */
function MarkPosted( { item, onMark, onClose } ) {
	const [ url, setUrl ] = useState( '' );
	return (
		<Confirm
			message={ sprintf(
				/* translators: 1: account name, 2: network name. */
				__(
					'Once you have posted it by hand as %1$s on %2$s, paste the address of your post: the variant then goes on the timeline like any other sent post.',
					'flaghoist-outbound'
				),
				item.account,
				item.network
			) }
			confirmLabel={ __( 'Mark as posted', 'flaghoist-outbound' ) }
			disabled={ ! /^https?:\/\/\S+$/i.test( url.trim() ) }
			onClose={ onClose }
			onConfirm={ () => onMark( url.trim() ) }
		>
			<TextControl
				__next40pxDefaultSize
				type="url"
				label={ __( 'Address of your post', 'flaghoist-outbound' ) }
				placeholder="https://"
				value={ url }
				onChange={ setUrl }
			/>
		</Confirm>
	);
}

function App() {
	const [ view, setView ] = useState( DEFAULT_VIEW );
	const [ result, setResult ] = useState( { items: [], total: 0, pages: 0 } );
	const [ loading, setLoading ] = useState( true );
	const [ options, setOptions ] = useState( {
		accounts: [],
		networks: [],
		projects: [],
		statuses: CONFIG.statuses || {},
	} );
	const [ reload, setReload ] = useState( 0 );
	const [ notice, notify ] = useNotice();

	useEffect( () => {
		apiFetch( { path: `${ API }/variants/filters` } )
			.then( setOptions )
			.catch( ( error ) => notify( 'error', error.message ) );
	}, [ notify ] );

	useEffect( () => {
		let current = true;
		setLoading( true );
		apiFetch( { path: listPath( view ) } )
			.then( ( answer ) => {
				if ( current ) {
					setResult( answer );
				}
			} )
			.catch( ( error ) => {
				if ( current ) {
					notify( 'error', error.message );
				}
			} )
			.finally( () => {
				if ( current ) {
					setLoading( false );
				}
			} );
		return () => {
			current = false;
		};
	}, [ view, reload, notify ] );

	const fields = useMemo(
		() => [
			{
				id: 'text',
				type: 'text',
				label: __( 'Text', 'flaghoist-outbound' ),
				enableHiding: false,
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => (
					<div className="flaghoist-outbound-text">
						<span>
							{ item.text ||
								__( '(empty)', 'flaghoist-outbound' ) }
						</span>
						{ item.error && (
							<span className="flaghoist-outbound-error">
								{ item.error }
							</span>
						) }
					</div>
				),
			},
			{
				id: 'status',
				type: 'text',
				label: __( 'Status', 'flaghoist-outbound' ),
				enableSorting: false,
				elements: Object.entries( options.statuses ).map(
					( [ value, label ] ) => ( { value, label } )
				),
				filterBy: { operators: [ 'isAny' ], isPrimary: true },
				render: ( { item } ) => item.status_label,
			},
			{
				id: 'account_id',
				type: 'integer',
				label: __( 'Account', 'flaghoist-outbound' ),
				enableSorting: false,
				elements: options.accounts,
				filterBy: { operators: [ 'isAny' ] },
				render: ( { item } ) =>
					item.account_retired
						? sprintf(
								/* translators: %s: an account (its name, or its network and name). */
								__( '%s (retired)', 'flaghoist-outbound' ),
								item.account
							)
						: item.account,
			},
			{
				id: 'network_id',
				type: 'integer',
				label: __( 'Network', 'flaghoist-outbound' ),
				enableSorting: false,
				elements: options.networks,
				filterBy: { operators: [ 'isAny' ] },
				render: ( { item } ) => item.network,
			},
			{
				id: 'project_id',
				type: 'integer',
				label: __( 'Project', 'flaghoist-outbound' ),
				enableSorting: false,
				elements: options.projects.map( ( { value, label } ) => ( {
					value,
					label,
				} ) ),
				filterBy: { operators: [ 'isAny' ] },
				render: ( { item } ) => (
					<Project
						name={ item.project }
						color={ item.project_color }
					/>
				),
			},
			{
				id: 'date',
				type: 'text',
				label: __( 'Scheduled or sent', 'flaghoist-outbound' ),
				filterBy: false,
				render: ( { item } ) =>
					item.date_display ||
					__( 'Not scheduled', 'flaghoist-outbound' ),
			},
			{
				id: 'links',
				type: 'text',
				label: __( 'Where it went', 'flaghoist-outbound' ),
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => {
					if ( ! item.sent ) {
						return '—';
					}
					return (
						<span className="flaghoist-outbound-links">
							{ item.remote_url && (
								<ExternalLink href={ item.remote_url }>
									{ sprintf(
										/* translators: %s: network name. */
										__( 'On %s', 'flaghoist-outbound' ),
										item.network
									) }
								</ExternalLink>
							) }
							{ item.wall_url && (
								<a href={ item.wall_url }>
									{ __(
										'On the timeline',
										'flaghoist-outbound'
									) }
								</a>
							) }
						</span>
					);
				},
			},
		],
		[ options ]
	);

	/**
	 * Runs a row action through REST, says so, then reloads the list.
	 *
	 * @param {Object} item    The variant.
	 * @param {string} action  send-now, to-draft, retry, posted.
	 * @param {string} message Said once done.
	 * @param {Object} data    Body.
	 */
	const act = async ( item, action, message, data = {} ) => {
		await apiFetch( {
			path: `${ API }/variants/${ item.id }/${ action }`,
			method: 'POST',
			data,
		} );
		notify( 'success', message );
		setReload( ( count ) => count + 1 );
	};

	/**
	 * The same, for actions without a dialog: errors go to the notice.
	 *
	 * @param {Object} item    The variant.
	 * @param {string} action  Action.
	 * @param {string} message Said once done.
	 */
	const actNow = ( item, action, message ) =>
		act( item, action, message ).catch( ( error ) =>
			notify( 'error', error.message )
		);

	const actions = [
		{
			id: 'edit',
			label: __( 'Edit', 'flaghoist-outbound' ),
			icon: pencil,
			isPrimary: true,
			isEligible: ( item ) => item.can?.edit,
			callback: ( [ item ] ) => window.location.assign( item.edit_url ),
		},
		{
			id: 'view-wall',
			label: __( 'View on the timeline', 'flaghoist-outbound' ),
			isEligible: ( item ) => item.sent && !! item.wall_url,
			callback: ( [ item ] ) => window.location.assign( item.wall_url ),
		},
		{
			id: 'send-now',
			label: __( 'Send now', 'flaghoist-outbound' ),
			isEligible: ( item ) => item.can?.send_now,
			modalHeader: __( 'Send now', 'flaghoist-outbound' ),
			RenderModal: ( { items, closeModal } ) => (
				<Confirm
					message={ sprintf(
						/* translators: 1: account name, 2: network name. */
						__(
							'Send this variant as %1$s on %2$s as soon as possible, instead of at its scheduled time?',
							'flaghoist-outbound'
						),
						items[ 0 ].account,
						items[ 0 ].network
					) }
					confirmLabel={ __( 'Send now', 'flaghoist-outbound' ) }
					onClose={ closeModal }
					onConfirm={ async () => {
						await act(
							items[ 0 ],
							'send-now',
							__(
								'Scheduled for now: the queue takes it on its next run.',
								'flaghoist-outbound'
							)
						);
						closeModal();
					} }
				/>
			),
		},
		{
			id: 'to-draft',
			label: __( 'Back to draft', 'flaghoist-outbound' ),
			isEligible: ( item ) => item.can?.to_draft,
			callback: ( [ item ] ) =>
				actNow(
					item,
					'to-draft',
					__(
						'The variant is a draft again: it is not scheduled.',
						'flaghoist-outbound'
					)
				),
		},
		{
			id: 'retry',
			label: __( 'Retry', 'flaghoist-outbound' ),
			isEligible: ( item ) => item.can?.retry,
			callback: ( [ item ] ) =>
				actNow(
					item,
					'retry',
					__(
						'The variant is scheduled again: the queue tries once more.',
						'flaghoist-outbound'
					)
				),
		},
		{
			id: 'mark-posted',
			label: __( 'Mark as posted', 'flaghoist-outbound' ),
			isEligible: ( item ) => item.can?.mark_posted,
			modalHeader: __( 'Mark as posted', 'flaghoist-outbound' ),
			RenderModal: ( { items, closeModal } ) => (
				<MarkPosted
					item={ items[ 0 ] }
					onClose={ closeModal }
					onMark={ async ( url ) => {
						await act(
							items[ 0 ],
							'posted',
							__(
								'Marked as posted: the variant is on the timeline.',
								'flaghoist-outbound'
							),
							{ url }
						);
						closeModal();
					} }
				/>
			),
		},
		{
			id: 'delete',
			label: __( 'Delete', 'flaghoist-outbound' ),
			icon: trash,
			isDestructive: true,
			isEligible: ( item ) => item.can?.delete,
			modalHeader: __( 'Delete variant', 'flaghoist-outbound' ),
			RenderModal: ( { items, closeModal } ) => (
				<Confirm
					message={ sprintf(
						/* translators: 1: account name, 2: network name. */
						__(
							'Delete the variant for %1$s on %2$s? It was never sent; the post’s other variants stay.',
							'flaghoist-outbound'
						),
						items[ 0 ].account,
						items[ 0 ].network
					) }
					confirmLabel={ __( 'Delete', 'flaghoist-outbound' ) }
					isDestructive
					onClose={ closeModal }
					onConfirm={ async () => {
						await apiFetch( {
							path: `${ API }/variants/${ items[ 0 ].id }`,
							method: 'DELETE',
						} );
						closeModal();
						notify(
							'success',
							__( 'Variant deleted.', 'flaghoist-outbound' )
						);
						setReload( ( count ) => count + 1 );
					} }
				/>
			),
		},
	];

	return (
		<div className="flaghoist-outbound-variants">
			{ notice }
			<p className="flaghoist-outbound-intro">
				{ __(
					'Each post goes to one or more accounts: every row is one of them. Without a status filter the list shows everything not sent yet and what was sent in the last 30 days.',
					'flaghoist-outbound'
				) }
			</p>
			<div className="flaghoist-outbound-buttons is-start">
				{ URLS.composer && (
					<Button
						__next40pxDefaultSize
						variant="primary"
						href={ URLS.composer }
					>
						{ __( 'Write a post', 'flaghoist-outbound' ) }
					</Button>
				) }
			</div>
			<DataViews
				data={ result.items }
				fields={ fields }
				view={ view }
				onChangeView={ setView }
				actions={ actions }
				paginationInfo={ {
					totalItems: result.total,
					totalPages: result.pages,
				} }
				defaultLayouts={ { table: {} } }
				getItemId={ ( item ) => String( item.id ) }
				isLoading={ loading }
				searchLabel={ __( 'Search posts', 'flaghoist-outbound' ) }
				empty={
					<p>
						{ __(
							'Nothing here. Write a post, or change the filters.',
							'flaghoist-outbound'
						) }
					</p>
				}
			/>
		</div>
	);
}

const root = document.getElementById( 'flaghoist-outbound-variants' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
