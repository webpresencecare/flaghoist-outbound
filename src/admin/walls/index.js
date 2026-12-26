/**
 * Other timelines: other sites with Flaghoist Log that get a copy of what is sent here. A DataViews list of timelines
 * (add and edit in a DataForm dialog, Test, Retry failed, Delete) and a list of recent failures with Retry. The
 * application password is write-only: the screen only learns whether one is saved.
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	Modal,
	Notice,
	Spinner,
} from '@wordpress/components';
import { dateI18n, getSettings } from '@wordpress/date';
import {
	DataForm,
	DataViews,
	filterSortAndPaginate,
	useFormValidity,
} from '@wordpress/dataviews/wp';
import {
	createRoot,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import './walls.scss';

const BOOT = window.flaghoistOutbound || {};
const API = `/${ BOOT.rest || 'flaghoist-outbound/v1' }`;

const EMPTY_WALL = {
	id: 0,
	label: '',
	url: '',
	username: '',
	password: '',
	project_ids: [],
	active: true,
	password_saved: false,
};

/**
 * A UTC date from the server (`Y-m-d H:i:s`) in the site's date and time format.
 *
 * @param {string} gmt Date.
 * @return {string} Formatted date, or ''.
 */
function when( gmt ) {
	if ( ! gmt ) {
		return '';
	}
	return dateI18n(
		getSettings().formats.datetime,
		`${ gmt.replace( ' ', 'T' ) }Z`
	);
}

/**
 * A notice line that screen readers also hear.
 *
 * @return {Array} [ notice element, notify( status, message ) ].
 */
function useNotice() {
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
			className="flaghoist-outbound-walls-notice"
		>
			{ notice.message }
		</Notice>
	) : null;
	return [ element, notify ];
}

/**
 * The timeline dialog: a DataForm and Save.
 *
 * @param {Object}                          props
 * @param {Object}                          props.wall     The timeline (id 0: a new one).
 * @param {Array}                           props.fields   DataForm fields.
 * @param {(data: Object) => Promise<void>} props.onSubmit Saves; throws on error.
 * @param {() => void}                      props.onClose  Closes the dialog.
 */
function WallModal( { wall, fields, onSubmit, onClose } ) {
	const [ data, setData ] = useState( { ...wall, password: '' } );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const form = useMemo(
		() => ( {
			layout: { type: 'regular' },
			fields: [
				'label',
				'url',
				'username',
				'password',
				'project_ids',
				'active',
			],
		} ),
		[]
	);
	const { validity, isValid } = useFormValidity( data, fields, form );

	const submit = async ( event ) => {
		event.preventDefault();
		if ( ! isValid ) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			await onSubmit( data );
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
			speak( requestError.message, 'assertive' );
		}
	};

	return (
		<Modal
			title={
				wall.id
					? /* translators: Title of the dialog that changes a saved timeline (another site that receives the posts). */
						__( 'Edit timeline', 'flaghoist-outbound' )
					: __( 'Add timeline', 'flaghoist-outbound' )
			}
			onRequestClose={ onClose }
			size="medium"
			className="flaghoist-outbound-walls-modal"
		>
			<form onSubmit={ submit } noValidate>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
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
				<div className="flaghoist-outbound-walls-buttons">
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ onClose }
					>
						{ __( 'Cancel', 'flaghoist-outbound' ) }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={ busy || ! isValid }
						accessibleWhenDisabled
					>
						{ wall.id
							? __( 'Save timeline', 'flaghoist-outbound' )
							: __( 'Add timeline', 'flaghoist-outbound' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * Test: asks the timeline which accounts it has, and shows the matches.
 *
 * @param {Object}     props
 * @param {Object}     props.wall    The timeline.
 * @param {() => void} props.onClose Closes the dialog.
 */
function TestResult( { wall, onClose } ) {
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		apiFetch( { path: `${ API }/walls/${ wall.id }/test`, method: 'POST' } )
			.then( ( answer ) => {
				setResult( answer );
				speak(
					sprintf(
						/* translators: 1: number of accounts with a match, 2: number without. */
						__(
							'The timeline answered: %1$d accounts match, %2$d missing.',
							'flaghoist-outbound'
						),
						answer.matched.length,
						answer.missing.length
					)
				);
			} )
			.catch( ( requestError ) => {
				setError( requestError.message );
				speak( requestError.message, 'assertive' );
			} );
	}, [ wall.id ] );

	const list = ( accounts ) => (
		<ul className="flaghoist-outbound-walls-accounts">
			{ accounts.map( ( account ) => (
				<li key={ account.id }>
					{ sprintf(
						/* translators: 1: account name (@handle), 2: network key. */
						__( '%1$s (network %2$s)', 'flaghoist-outbound' ),
						account.name,
						account.network_key
					) }
				</li>
			) ) }
		</ul>
	);

	return (
		<div className="flaghoist-outbound-walls-test" aria-live="polite">
			{ ! result && ! error && <Spinner /> }
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ result && (
				<>
					<Notice status="success" isDismissible={ false }>
						{ sprintf(
							/* translators: %s: Flaghoist Log version on the other site. */
							__(
								'The password works. The other site runs Flaghoist Log %s.',
								'flaghoist-outbound'
							),
							result.version
						) }
					</Notice>
					<h3>
						{ __( 'Accounts with a match', 'flaghoist-outbound' ) }
					</h3>
					{ result.matched.length ? (
						list( result.matched )
					) : (
						<p>{ __( 'None.', 'flaghoist-outbound' ) }</p>
					) }
					<h3>
						{ __( 'Accounts missing there', 'flaghoist-outbound' ) }
					</h3>
					{ result.missing.length ? (
						<>
							<p>
								{ __(
									'Posts from these accounts will fail on this timeline until the other site has an account with the same network key and handle.',
									'flaghoist-outbound'
								) }
							</p>
							{ list( result.missing ) }
						</>
					) : (
						<p>{ __( 'None.', 'flaghoist-outbound' ) }</p>
					) }
				</>
			) }
			<div className="flaghoist-outbound-walls-buttons">
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ onClose }
				>
					{ __( 'Close', 'flaghoist-outbound' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * Confirms deleting a timeline.
 *
 * @param {Object}              props
 * @param {Object}              props.wall     The timeline.
 * @param {() => Promise<void>} props.onDelete Deletes; throws on error.
 * @param {() => void}          props.onClose  Closes the dialog.
 */
function DeleteConfirm( { wall, onDelete, onClose } ) {
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const remove = async () => {
		setBusy( true );
		try {
			await onDelete();
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
			speak( requestError.message, 'assertive' );
		}
	};
	return (
		<div>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p>
				{ sprintf(
					/* translators: %s: timeline name. */
					__(
						'Delete the timeline “%s” and its application password? What was already sent there stays there.',
						'flaghoist-outbound'
					),
					wall.label
				) }
			</p>
			<div className="flaghoist-outbound-walls-buttons">
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
				>
					{ __( 'Cancel', 'flaghoist-outbound' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					isDestructive
					isBusy={ busy }
					disabled={ busy }
					accessibleWhenDisabled
					onClick={ remove }
				>
					{ __( 'Delete', 'flaghoist-outbound' ) }
				</Button>
			</div>
		</div>
	);
}

/**
 * A card with a heading, an introduction and a DataViews list.
 *
 * @param {Object}  props
 * @param {string}  props.title       Heading.
 * @param {Object}  props.button      Shown in the header.
 * @param {Object}  props.intro       Introduction.
 * @param {?Array}  props.items       Items (null while loading).
 * @param {Array}   props.fields      DataViews fields.
 * @param {Array}   props.actions     DataViews actions.
 * @param {Object}  props.defaultView The view to start from.
 * @param {string}  props.searchLabel Search box label.
 * @param {string}  props.empty       Shown when there is nothing.
 * @param {string=} props.className   Extra class.
 */
function ListCard( {
	title,
	button,
	intro,
	items,
	fields,
	actions,
	defaultView,
	searchLabel,
	empty,
	className = '',
} ) {
	const [ view, setView ] = useState( defaultView );
	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( items ?? [], view, fields ),
		[ items, view, fields ]
	);
	return (
		<Card className={ `flaghoist-outbound-walls-card ${ className }` }>
			<CardHeader>
				<h2 className="flaghoist-outbound-walls-card-title">
					{ title }
				</h2>
				{ button }
			</CardHeader>
			{ intro && <CardBody>{ intro }</CardBody> }
			<CardBody className="flaghoist-outbound-walls-table">
				<DataViews
					data={ data }
					fields={ fields }
					view={ view }
					onChangeView={ setView }
					actions={ actions }
					paginationInfo={ paginationInfo }
					defaultLayouts={ { table: {} } }
					getItemId={ ( item ) => String( item.id ) }
					isLoading={ null === items }
					searchLabel={ searchLabel }
					empty={ <p>{ empty }</p> }
				/>
			</CardBody>
		</Card>
	);
}

function App() {
	const [ walls, setWalls ] = useState( null );
	const [ failures, setFailures ] = useState( null );
	const [ setup, setSetup ] = useState( {
		projects: [],
	} );
	const [ editing, setEditing ] = useState( null );
	const [ notice, notify ] = useNotice();

	const load = useCallback( async () => {
		try {
			const [ wallList, failureList, setupData ] = await Promise.all( [
				apiFetch( { path: `${ API }/walls` } ),
				apiFetch( { path: `${ API }/walls/failures` } ),
				apiFetch( { path: `${ API }/walls/setup` } ),
			] );
			setWalls( wallList );
			setFailures( failureList );
			setSetup( setupData );
		} catch ( error ) {
			setWalls( ( current ) => current ?? [] );
			setFailures( ( current ) => current ?? [] );
			notify( 'error', error.message );
		}
	}, [ notify ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const projectOptions = useMemo(
		() =>
			setup.projects.map( ( project ) => ( {
				value: String( project.id ),
				label: project.name,
			} ) ),
		[ setup ]
	);
	const projectName = useCallback(
		( id ) =>
			setup.projects.find( ( project ) => project.id === id )?.name ??
			String( id ),
		[ setup ]
	);

	const wallFields = useMemo(
		() => [
			{
				id: 'label',
				type: 'text',
				label: __( 'Name', 'flaghoist-outbound' ),
				placeholder: __( 'e.g. My public site', 'flaghoist-outbound' ),
				enableHiding: false,
				enableGlobalSearch: true,
				isValid: { required: true, maxLength: 200 },
			},
			{
				id: 'url',
				type: 'url',
				label: __( 'Address', 'flaghoist-outbound' ),
				placeholder: 'https://example.com',
				description: __(
					'The other site’s https address, as in its Settings, General (with its folder for a site of a network, for example https://example.com/social).',
					'flaghoist-outbound'
				),
				enableGlobalSearch: true,
				isValid: { required: true, maxLength: 2000 },
			},
			{
				id: 'username',
				type: 'text',
				label: __( 'User name', 'flaghoist-outbound' ),
				description: __(
					'A user with the Author role on the other site: never an administrator, since an application password works everywhere its user may go.',
					'flaghoist-outbound'
				),
				isValid: { required: true, maxLength: 200 },
			},
			{
				id: 'password',
				type: 'password',
				label: __( 'Application password', 'flaghoist-outbound' ),
				description: __(
					'Made on the other site in that user’s profile, Application passwords. Stored encrypted in this site’s database and never shown again. When one is saved, leave this empty to keep it; a new address on another host removes it.',
					'flaghoist-outbound'
				),
				enableSorting: false,
				enableHiding: false,
				isValid: {
					maxLength: 200,
					custom: ( item ) =>
						item.id || item.password
							? null
							: __(
									'A new timeline needs its application password.',
									'flaghoist-outbound'
								),
				},
			},
			{
				id: 'project_ids',
				type: 'array',
				label: __( 'Projects', 'flaghoist-outbound' ),
				description: __(
					'The posts of these projects go to this timeline. None: nothing goes there.',
					'flaghoist-outbound'
				),
				elements: projectOptions,
				enableSorting: false,
				getValue: ( { item } ) =>
					( item.project_ids || [] ).map( String ),
				setValue: ( { value } ) => ( {
					project_ids: ( value || [] ).map( Number ),
				} ),
				render: ( { item } ) =>
					( item.project_ids || [] ).map( projectName ).join( ', ' ),
				isValid: { elements: true },
			},
			{
				id: 'active',
				type: 'boolean',
				Edit: 'toggle',
				label: __( 'Active', 'flaghoist-outbound' ),
				description: __(
					'Off: nothing new goes to this timeline until it is on again.',
					'flaghoist-outbound'
				),
				elements: [
					{
						value: true,
						label: __( 'Active', 'flaghoist-outbound' ),
					},
					{
						value: false,
						label: __( 'Paused', 'flaghoist-outbound' ),
					},
				],
				filterBy: { operators: [ 'is' ] },
				render: ( { item } ) =>
					item.active
						? __( 'Active', 'flaghoist-outbound' )
						: __( 'Paused', 'flaghoist-outbound' ),
			},
			{
				id: 'password_saved',
				type: 'boolean',
				label: __( 'Password', 'flaghoist-outbound' ),
				enableSorting: false,
				render: ( { item } ) =>
					item.password_saved
						? __( 'Saved', 'flaghoist-outbound' )
						: __( 'Missing', 'flaghoist-outbound' ),
			},
		],
		[ projectOptions, projectName ]
	);

	const retry = useCallback(
		async ( wallId, variantId = 0 ) => {
			try {
				const { scheduled } = await apiFetch( {
					path: `${ API }/walls/${ wallId }/retry`,
					method: 'POST',
					data: { variant_id: variantId },
				} );
				notify(
					'success',
					sprintf(
						/* translators: %d: number of posts. */
						_n(
							'%d post will be sent again in a moment.',
							'%d posts will be sent again in a moment.',
							scheduled,
							'flaghoist-outbound'
						),
						scheduled
					)
				);
				await load();
			} catch ( error ) {
				notify( 'error', error.message );
			}
		},
		[ load, notify ]
	);

	const wallActions = [
		{
			id: 'edit',
			label: __( 'Edit', 'flaghoist-outbound' ),
			isPrimary: true,
			callback: ( [ item ] ) => setEditing( item ),
		},
		{
			id: 'test',
			label: __( 'Test', 'flaghoist-outbound' ),
			modalHeader: __( 'Test the timeline', 'flaghoist-outbound' ),
			isEligible: ( item ) => item.password_saved,
			RenderModal: ( { items, closeModal } ) => (
				<TestResult wall={ items[ 0 ] } onClose={ closeModal } />
			),
		},
		{
			id: 'retry',
			label: __( 'Retry failed posts', 'flaghoist-outbound' ),
			isEligible: ( item ) =>
				( failures ?? [] ).some(
					( failure ) => failure.wall_id === item.id
				),
			callback: ( [ item ] ) => retry( item.id ),
		},
		{
			id: 'delete',
			label: __( 'Delete', 'flaghoist-outbound' ),
			isDestructive: true,
			modalHeader: __( 'Delete timeline', 'flaghoist-outbound' ),
			RenderModal: ( { items, closeModal } ) => (
				<DeleteConfirm
					wall={ items[ 0 ] }
					onClose={ closeModal }
					onDelete={ async () => {
						await apiFetch( {
							path: `${ API }/walls/${ items[ 0 ].id }`,
							method: 'DELETE',
						} );
						closeModal();
						notify(
							'success',
							sprintf(
								/* translators: %s: timeline name. */
								__(
									'Timeline “%s” deleted.',
									'flaghoist-outbound'
								),
								items[ 0 ].label
							)
						);
						await load();
					} }
				/>
			),
		},
	];

	const failureFields = useMemo(
		() => [
			{
				id: 'title',
				type: 'text',
				label: __( 'Post', 'flaghoist-outbound' ),
				enableHiding: false,
				enableGlobalSearch: true,
			},
			{
				id: 'account',
				type: 'text',
				label: __( 'Account', 'flaghoist-outbound' ),
				enableGlobalSearch: true,
			},
			{
				id: 'wall',
				type: 'text',
				label: __( 'Timeline', 'flaghoist-outbound' ),
				enableGlobalSearch: true,
			},
			{
				id: 'error',
				type: 'text',
				label: __( 'What went wrong', 'flaghoist-outbound' ),
				enableSorting: false,
			},
			{
				id: 'at',
				type: 'text',
				label: __( 'Last try', 'flaghoist-outbound' ),
				render: ( { item } ) =>
					sprintf(
						/* translators: 1: date and time, 2: number of tries. */
						_n(
							'%1$s (%2$d try)',
							'%1$s (%2$d tries)',
							item.tries,
							'flaghoist-outbound'
						),
						when( item.at ),
						item.tries
					),
			},
			{
				id: 'next_try',
				type: 'text',
				label: __( 'Next try', 'flaghoist-outbound' ),
				render: ( { item } ) =>
					item.next_try
						? when( item.next_try )
						: __( 'None: use Retry', 'flaghoist-outbound' ),
			},
		],
		[]
	);

	const failureActions = [
		{
			id: 'retry',
			label: __( 'Retry', 'flaghoist-outbound' ),
			isPrimary: true,
			callback: ( [ item ] ) => retry( item.wall_id, item.variant_id ),
		},
	];

	const save = async ( wall, data ) => {
		const body = {
			label: data.label,
			url: data.url,
			username: data.username,
			project_ids: data.project_ids || [],
			active: !! data.active,
		};
		if ( data.password ) {
			body.password = data.password;
		}
		await apiFetch( {
			path: wall.id ? `${ API }/walls/${ wall.id }` : `${ API }/walls`,
			method: 'POST',
			data: body,
		} );
		setEditing( null );
		notify(
			'success',
			sprintf(
				/* translators: %s: timeline name. */
				__( 'Timeline “%s” saved.', 'flaghoist-outbound' ),
				data.label
			)
		);
		await load();
	};

	return (
		<div className="flaghoist-outbound-walls">
			{ notice }
			<ListCard
				title={ __( 'Timelines', 'flaghoist-outbound' ) }
				button={
					<Button
						__next40pxDefaultSize
						variant="primary"
						onClick={ () => setEditing( EMPTY_WALL ) }
						disabled={ null === walls }
						accessibleWhenDisabled
					>
						{ __( 'Add timeline', 'flaghoist-outbound' ) }
					</Button>
				}
				intro={
					<p>
						{ __(
							'Other sites with Flaghoist Log 0.2.0 or later. After each send, the post goes to the active timelines of its project too, with its pictures. The other site needs an account with the same network key and handle.',
							'flaghoist-outbound'
						) }
					</p>
				}
				items={ walls }
				fields={ wallFields }
				actions={ wallActions }
				defaultView={ {
					type: 'table',
					search: '',
					filters: [],
					page: 1,
					perPage: 20,
					sort: { field: 'label', direction: 'asc' },
					titleField: 'label',
					fields: [
						'url',
						'username',
						'project_ids',
						'active',
						'password_saved',
					],
					layout: {},
				} }
				searchLabel={ __( 'Search timelines', 'flaghoist-outbound' ) }
				empty={ __( 'No other timeline yet.', 'flaghoist-outbound' ) }
			/>
			<ListCard
				title={ __( 'Recent failures', 'flaghoist-outbound' ) }
				className="flaghoist-outbound-walls-failures"
				items={ failures }
				fields={ failureFields }
				actions={ failureActions }
				defaultView={ {
					type: 'table',
					search: '',
					filters: [],
					page: 1,
					perPage: 20,
					sort: { field: 'at', direction: 'desc' },
					titleField: 'title',
					fields: [ 'account', 'wall', 'error', 'at', 'next_try' ],
					layout: {},
				} }
				searchLabel={ __( 'Search failures', 'flaghoist-outbound' ) }
				empty={ __(
					'Nothing failed: every post reached its timelines.',
					'flaghoist-outbound'
				) }
			/>
			{ editing && (
				<WallModal
					wall={ editing }
					fields={ wallFields }
					onClose={ () => setEditing( null ) }
					onSubmit={ ( data ) => save( editing, data ) }
				/>
			) }
		</div>
	);
}

const root = document.getElementById( 'flaghoist-outbound-walls' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
