/**
 * Accounts for publishing: Flaghoist Log's accounts and networks (added in Log), with what only publishing needs.
 * Accounts: how they are reached (automated by a publisher, or manual: a reminder, then posted by hand), a character
 * limit of their own, the connection details their network's protocol needs (write-only: the screen only learns which
 * are saved, never their values), and Test connection. Networks: their character limit, suggested picture size and
 * whether mentions become links there. Everything is read and saved through REST (Rest_Accounts).
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Modal,
	Notice,
	TabPanel,
	TextControl,
} from '@wordpress/components';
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
import { __, _x, sprintf } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

import { API, CONFIG, Confirm, useNotice } from '../variants/shared';
import './screen.scss';

const TAB_NAMES = [ 'accounts', 'networks' ];

/**
 * A protocol's name.
 *
 * @param {string} protocol Protocol key.
 * @return {string} Name.
 */
function protocolName( protocol ) {
	switch ( protocol ) {
		case 'fediverse':
			return __(
				'Fediverse (Mastodon-compatible API)',
				'flaghoist-outbound'
			);
		case 'bluesky':
			return __( 'AT Protocol (Bluesky)', 'flaghoist-outbound' );
		case 'linkedin':
			return __( 'LinkedIn', 'flaghoist-outbound' );
		case 'facebook':
			return __( 'Facebook Pages', 'flaghoist-outbound' );
		case 'wordpress':
			return __( 'WordPress site', 'flaghoist-outbound' );
		default:
			return __( 'None: posted by hand', 'flaghoist-outbound' );
	}
}

/**
 * How a connection field is asked for, by protocol.
 *
 * @param {string} protocol Protocol key.
 * @param {string} field    Field (server, access_token, identifier, app_password, author_urn, page_id).
 * @return {{label: string, help: string, type: string, placeholder: string}} Its label, help, input type and example.
 */
function fieldInfo( protocol, field ) {
	const secret = { type: 'password', placeholder: '' };
	const key = `${ protocol }/${ field }`;
	switch ( key ) {
		case 'fediverse/server':
			return {
				label: __( 'Server address', 'flaghoist-outbound' ),
				help: __(
					'The address of your server, the site you log in to. Any server with the Mastodon-compatible API works: Mastodon, Friendica, Akkoma, GoToSocial… Not your profile page.',
					'flaghoist-outbound'
				),
				type: 'url',
				placeholder: 'https://server.example',
			};
		case 'fediverse/access_token':
			return {
				...secret,
				label: __( 'Access token', 'flaghoist-outbound' ),
				help: __(
					'An access token from that server, never your password. On Mastodon: Preferences, Development, New application, with the scopes read:accounts, write:statuses and write:media.',
					'flaghoist-outbound'
				),
			};
		case 'bluesky/identifier':
			return {
				label: __( 'Handle', 'flaghoist-outbound' ),
				help: __(
					'What comes after the @ when someone mentions the account, for example name.bsky.social or your own domain. Never a profile address.',
					'flaghoist-outbound'
				),
				type: 'text',
				placeholder: 'name.bsky.social',
			};
		case 'bluesky/app_password':
			return {
				...secret,
				label: __( 'App password', 'flaghoist-outbound' ),
				help: __(
					'Made in the account’s Settings, Privacy and security, App passwords (or the same screen at another provider). Never the account’s real password.',
					'flaghoist-outbound'
				),
			};
		case 'bluesky/server':
			return {
				label: __( 'Provider address (PDS)', 'flaghoist-outbound' ),
				help: __(
					'Empty for an ordinary Bluesky account (https://bsky.social is used). For an account at another AT Protocol provider: its API address, from its documentation. Never https://bsky.app, which is Bluesky’s website, not an API server.',
					'flaghoist-outbound'
				),
				type: 'url',
				placeholder: 'https://bsky.social',
			};
		case 'linkedin/access_token':
			return {
				...secret,
				label: __( 'Access token', 'flaghoist-outbound' ),
				help: __(
					'An OAuth2 token from your own LinkedIn developer app, with the w_member_social scope. LinkedIn only registers apps for a public https address, so get it on the site itself, at its public address. It expires after about 60 days: fill in “Token expires” to see when.',
					'flaghoist-outbound'
				),
			};
		case 'linkedin/author_urn':
			return {
				label: __( 'Author', 'flaghoist-outbound' ),
				help: __(
					'Who posts: urn:li:person:… for a profile, urn:li:organization:… for a company page. LinkedIn needs it: it cannot be read from the token.',
					'flaghoist-outbound'
				),
				type: 'text',
				placeholder: 'urn:li:person:…',
			};
		case 'facebook/access_token':
			return {
				...secret,
				label: __( 'Page access token', 'flaghoist-outbound' ),
				help: __(
					'A long-lived token of the Page itself, not your personal token: the Page posts with its own token. It needs a Meta developer app.',
					'flaghoist-outbound'
				),
			};
		case 'facebook/page_id':
			return {
				label: __( 'Page id', 'flaghoist-outbound' ),
				help: __( 'The Page’s numeric id.', 'flaghoist-outbound' ),
				type: 'text',
				placeholder: '1234567890',
			};
		case 'wordpress/server':
			return {
				label: __( 'Site address', 'flaghoist-outbound' ),
				help: __(
					'The address of the WordPress site that receives the posts.',
					'flaghoist-outbound'
				),
				type: 'url',
				placeholder: 'https://example.com',
			};
		case 'wordpress/identifier':
			return {
				label: __( 'User name', 'flaghoist-outbound' ),
				help: __(
					'The user who publishes on that site.',
					'flaghoist-outbound'
				),
				type: 'text',
				placeholder: '',
			};
		case 'wordpress/app_password':
			return {
				...secret,
				label: __( 'Application password', 'flaghoist-outbound' ),
				help: __(
					'Made on that site, in Users, Profile, Application passwords. Never the user’s real password.',
					'flaghoist-outbound'
				),
			};
		default:
			return { label: field, help: '', type: 'text', placeholder: '' };
	}
}

/** Fields kept by Outbound and shown back (not secret). */
const META_FIELDS = [ 'author_urn', 'page_id' ];

/**
 * An account's state, in words.
 *
 * @param {Object} account Account.
 * @return {string} State.
 */
function accountState( account ) {
	if ( account.retired ) {
		return __( 'Retired', 'flaghoist-outbound' );
	}
	if ( 'automated' !== account.connection ) {
		return __( 'Posted by hand', 'flaghoist-outbound' );
	}
	if ( ! account.protocol ) {
		return __(
			'Automated, but its network has no protocol',
			'flaghoist-outbound'
		);
	}
	if ( account.missing.length ) {
		return sprintf(
			/* translators: %s: the missing fields (labels, comma separated). */
			__( 'Missing: %s', 'flaghoist-outbound' ),
			account.missing
				.map( ( field ) => fieldInfo( account.protocol, field ).label )
				.join( ', ' )
		);
	}
	switch ( account.status ) {
		case 'connected': {
			let text = account.connected_on
				? sprintf(
						/* translators: %s: a date. */
						__( 'Connected on %s', 'flaghoist-outbound' ),
						account.connected_on
					)
				: __( 'Connected', 'flaghoist-outbound' );
			if ( account.expires_on ) {
				text = sprintf(
					/* translators: 1: the state (Connected on …), 2: the date the token expires. */
					__( '%1$s; reconnect by %2$s', 'flaghoist-outbound' ),
					text,
					account.expires_on
				);
			}
			return text;
		}
		case 'auth_failed':
			return __(
				'Refused by the service: check the details',
				'flaghoist-outbound'
			);
		case 'unreachable':
			return __(
				'Service not reached at the last test',
				'flaghoist-outbound'
			);
		case 'incomplete':
			return __( 'Details missing', 'flaghoist-outbound' );
		default:
			return __( 'Not tested yet', 'flaghoist-outbound' );
	}
}

/**
 * The connection details of an account: typed values replace the saved ones; saved values are never shown.
 *
 * @param {Object}                                    props
 * @param {Object}                                    props.account  The account.
 * @param {Object}                                    props.typed    Typed values, by field.
 * @param {Object}                                    props.forget   Fields to forget, by field.
 * @param {(field: string, value: string) => void}    props.onType   A value typed.
 * @param {(field: string, checked: boolean) => void} props.onForget A field to forget, or not.
 */
function SecretFields( { account, typed, forget, onType, onForget } ) {
	const fields = account.fields.filter(
		( field ) => ! META_FIELDS.includes( field )
	);
	if ( ! fields.length ) {
		return null;
	}
	return (
		<fieldset className="flaghoist-outbound-secrets">
			<legend>
				{ __( 'Connection details', 'flaghoist-outbound' ) }
			</legend>
			<p>
				{ __(
					'Kept by Flaghoist Log, encrypted in this site’s database, and also used there to read posts. Saved values are never shown again, here or anywhere else. If the site’s security keys and salts change, enter them again.',
					'flaghoist-outbound'
				) }
			</p>
			{ fields.map( ( field ) => {
				const info = fieldInfo( account.protocol, field );
				const isSaved = !! account.saved[ field ];
				const optional = account.optional.includes( field );
				let status = __( 'Not saved.', 'flaghoist-outbound' );
				if ( isSaved ) {
					status = __(
						'Saved. Leave empty to keep it, or type a new value to replace it.',
						'flaghoist-outbound'
					);
				} else if ( optional ) {
					status = __(
						'Not saved (optional).',
						'flaghoist-outbound'
					);
				}
				return (
					<div key={ field } className="flaghoist-outbound-secret">
						<TextControl
							__next40pxDefaultSize
							type={ info.type }
							autoComplete={
								'password' === info.type
									? 'new-password'
									: 'off'
							}
							label={ info.label }
							placeholder={ info.placeholder }
							help={ `${ info.help } ${ status }` }
							value={ typed[ field ] ?? '' }
							disabled={ !! forget[ field ] }
							onChange={ ( value ) => onType( field, value ) }
						/>
						{ isSaved && (
							<CheckboxControl
								label={ sprintf(
									/* translators: %s: a connection field (Server address, Access token…). */
									__(
										'Forget the saved %s',
										'flaghoist-outbound'
									),
									info.label
								) }
								checked={ !! forget[ field ] }
								onChange={ ( checked ) =>
									onForget( field, checked )
								}
							/>
						) }
					</div>
				);
			} ) }
		</fieldset>
	);
}

/**
 * The publishing settings of an account, in a dialog.
 *
 * @param {Object}                    props
 * @param {Object}                    props.account The account.
 * @param {Object}                    props.network Its network.
 * @param {(account: Object) => void} props.onSaved Told once saved.
 * @param {() => void}                props.onClose Closes the dialog.
 */
function AccountForm( { account, network, onSaved, onClose } ) {
	const [ data, setData ] = useState( {
		connection: account.connection,
		char_limit: account.char_limit || 0,
		token_expires: account.token_expires || '',
		author_urn: account.author_urn || '',
		page_id: account.page_id || '',
	} );
	const [ typed, setTyped ] = useState( {} );
	const [ forget, setForget ] = useState( {} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const automated = 'automated' === data.connection;
	const networkLimit = network?.char_limit || 0;

	const fields = useMemo(
		() => [
			{
				id: 'connection',
				type: 'text',
				label: __( 'Connection type', 'flaghoist-outbound' ),
				Edit: 'radio',
				elements: [
					{
						value: 'automated',
						label: __(
							'Automated: Outbound sends it',
							'flaghoist-outbound'
						),
					},
					{
						value: 'manual',
						label: __(
							'Manual: a reminder e-mail, then you post it by hand',
							'flaghoist-outbound'
						),
					},
				],
				description: account.protocol
					? ''
					: __(
							'This account’s network has no protocol Outbound can publish with: it can only be posted to by hand. A protocol is set in Flaghoist Log’s Networks.',
							'flaghoist-outbound'
						),
			},
			{
				id: 'char_limit',
				type: 'integer',
				label: __( 'Character limit', 'flaghoist-outbound' ),
				description: networkLimit
					? sprintf(
							/* translators: %d: the network's character limit. */
							__(
								'Wins over the network’s limit (%d), for a server with its own. 0: the network’s.',
								'flaghoist-outbound'
							),
							networkLimit
						)
					: __(
							'Wins over the network’s limit (it has none). 0: no limit.',
							'flaghoist-outbound'
						),
				isValid: { min: 0, max: 1000000 },
			},
			{
				id: 'token_expires',
				type: 'date',
				label: __( 'Token expires', 'flaghoist-outbound' ),
				description: __(
					'Only for tokens that expire (LinkedIn, about 60 days): the list then says when to reconnect. Empty otherwise.',
					'flaghoist-outbound'
				),
				isVisible: ( item ) => 'automated' === item.connection,
			},
			...META_FIELDS.map( ( field ) => {
				const info = fieldInfo( account.protocol, field );
				return {
					id: field,
					type: 'text',
					label: info.label,
					description: info.help,
					placeholder: info.placeholder,
					isVisible: ( item ) =>
						'automated' === item.connection &&
						account.fields.includes( field ),
					isValid: {
						maxLength: 200,
						pattern:
							'author_urn' === field
								? '^(urn:li:[a-zA-Z]+:[A-Za-z0-9_-]+)?$'
								: '^[0-9]*$',
					},
				};
			} ),
		],
		[ account, networkLimit ]
	);
	const form = useMemo(
		() => ( {
			layout: { type: 'regular' },
			fields: account.protocol
				? [
						'connection',
						'char_limit',
						'token_expires',
						...META_FIELDS,
					]
				: [ 'char_limit' ],
		} ),
		[ account.protocol ]
	);
	const { isValid } = useFormValidity( data, fields, form );

	const submit = async ( event ) => {
		event.preventDefault();
		if ( ! isValid ) {
			return;
		}
		const body = {
			char_limit: Number( data.char_limit ) || 0,
		};
		if ( account.protocol ) {
			body.connection = data.connection;
			body.token_expires = data.token_expires || '';
			account.fields
				.filter( ( field ) => META_FIELDS.includes( field ) )
				.forEach( ( field ) => {
					body[ field ] = ( data[ field ] || '' ).trim();
				} );
		}
		if ( automated ) {
			account.fields
				.filter( ( field ) => ! META_FIELDS.includes( field ) )
				.forEach( ( field ) => {
					if ( forget[ field ] ) {
						body[ field ] = '';
					} else if ( typed[ field ]?.trim() ) {
						body[ field ] = typed[ field ].trim();
					}
				} );
		}
		setBusy( true );
		setError( '' );
		try {
			const saved = await apiFetch( {
				path: `${ API }/accounts/${ account.id }`,
				method: 'POST',
				data: body,
			} );
			onSaved( saved );
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
			speak( requestError.message, 'assertive' );
		}
	};

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: account name. */
				__( 'Publishing to %s', 'flaghoist-outbound' ),
				account.label
			) }
			onRequestClose={ onClose }
			size="medium"
			className="flaghoist-outbound-modal"
		>
			<form onSubmit={ submit } noValidate>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				<p>
					{ sprintf(
						/* translators: 1: network name, 2: protocol name. */
						__(
							'Network: %1$s. Protocol: %2$s.',
							'flaghoist-outbound'
						),
						account.network,
						protocolName( account.protocol )
					) }
				</p>
				<DataForm
					data={ data }
					fields={ fields }
					form={ form }
					onChange={ ( edits ) =>
						setData( ( current ) => ( { ...current, ...edits } ) )
					}
				/>
				{ automated && (
					<SecretFields
						account={ account }
						typed={ typed }
						forget={ forget }
						onType={ ( field, value ) =>
							setTyped( ( current ) => ( {
								...current,
								[ field ]: value,
							} ) )
						}
						onForget={ ( field, checked ) =>
							setForget( ( current ) => ( {
								...current,
								[ field ]: checked,
							} ) )
						}
					/>
				) }
				<div className="flaghoist-outbound-buttons">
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
						{ __( 'Save', 'flaghoist-outbound' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * The publishing settings of a network, in a dialog.
 *
 * @param {Object}                    props
 * @param {Object}                    props.network The network.
 * @param {(network: Object) => void} props.onSaved Told once saved.
 * @param {() => void}                props.onClose Closes the dialog.
 */
function NetworkForm( { network, onSaved, onClose } ) {
	const [ data, setData ] = useState( {
		char_limit: network.char_limit || 0,
		image_size: network.image_size || '',
		mentions: !! network.mentions,
	} );
	const fields = useMemo(
		() => [
			{
				id: 'char_limit',
				type: 'integer',
				label: __( 'Character limit', 'flaghoist-outbound' ),
				description: __(
					'How long a post may be on this network (an account can have its own). 0: no limit.',
					'flaghoist-outbound'
				),
				isValid: { min: 0, max: 1000000 },
			},
			{
				id: 'image_size',
				type: 'text',
				label: __( 'Suggested picture size', 'flaghoist-outbound' ),
				description: __(
					'Width x height in pixels, shown as a hint in the composer. Empty: none.',
					'flaghoist-outbound'
				),
				placeholder: '1080x1080',
				isValid: { pattern: '^([0-9]{1,5}x[0-9]{1,5})?$' },
			},
			{
				id: 'mentions',
				type: 'boolean',
				Edit: 'toggle',
				label: __( 'Takes @mentions', 'flaghoist-outbound' ),
				description: __(
					'On: an @handle typed in a post for this network is recognised, and filed in your contacts when it is new. Off: this network has no mentions.',
					'flaghoist-outbound'
				),
			},
		],
		[]
	);
	const form = useMemo(
		() => ( {
			layout: { type: 'regular' },
			fields: [ 'char_limit', 'image_size', 'mentions' ],
		} ),
		[]
	);
	const { isValid } = useFormValidity( data, fields, form );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );

	const submit = async ( event ) => {
		event.preventDefault();
		if ( ! isValid ) {
			return;
		}
		setBusy( true );
		setError( '' );
		try {
			const saved = await apiFetch( {
				path: `${ API }/networks/${ network.id }`,
				method: 'POST',
				data: {
					char_limit: Number( data.char_limit ) || 0,
					image_size: ( data.image_size || '' ).trim(),
					mentions: !! data.mentions,
				},
			} );
			onSaved( saved );
		} catch ( requestError ) {
			setBusy( false );
			setError( requestError.message );
			speak( requestError.message, 'assertive' );
		}
	};

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: network name. */
				__( 'Publishing on %s', 'flaghoist-outbound' ),
				network.label
			) }
			onRequestClose={ onClose }
			size="medium"
			className="flaghoist-outbound-modal"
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
					onChange={ ( edits ) =>
						setData( ( current ) => ( { ...current, ...edits } ) )
					}
				/>
				<div className="flaghoist-outbound-buttons">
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
						{ __( 'Save', 'flaghoist-outbound' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * A list in a card: client-side search, filters and paging (the lists are short).
 *
 * @param {Object} props
 * @param {string} props.title       Card heading.
 * @param {Object} props.intro       Introduction.
 * @param {Array}  props.items       Items (null while loading).
 * @param {Array}  props.fields      DataViews fields.
 * @param {Array}  props.actions     DataViews actions.
 * @param {Object} props.defaultView The view to start from.
 * @param {string} props.searchLabel Search box label.
 * @param {string} props.empty       Shown when there is nothing.
 */
function ListCard( {
	title,
	intro,
	items,
	fields,
	actions,
	defaultView,
	searchLabel,
	empty,
} ) {
	const [ view, setView ] = useState( defaultView );
	const { data, paginationInfo } = useMemo(
		() => filterSortAndPaginate( items ?? [], view, fields ),
		[ items, view, fields ]
	);
	return (
		<Card className="flaghoist-outbound-card">
			<CardHeader>
				<h2 className="flaghoist-outbound-card-title">{ title }</h2>
			</CardHeader>
			<CardBody>{ intro }</CardBody>
			<CardBody className="flaghoist-outbound-table">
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
	const [ state, setState ] = useState( {
		accounts: null,
		networks: null,
	} );
	const [ editing, setEditing ] = useState( null );
	const [ notice, notify ] = useNotice();

	const load = useCallback( async () => {
		try {
			setState( await apiFetch( { path: `${ API }/accounts` } ) );
		} catch ( error ) {
			setState( ( current ) => ( {
				...current,
				accounts: current.accounts ?? [],
				networks: current.networks ?? [],
			} ) );
			notify( 'error', error.message );
		}
	}, [ notify ] );

	useEffect( () => {
		load();
	}, [ load ] );

	const networks = useMemo( () => state.networks ?? [], [ state ] );
	const accounts = useMemo( () => state.accounts ?? [], [ state ] );

	const options = ( list, label ) => [
		...new Map(
			list.map( ( item ) => [ label( item ).value, label( item ) ] )
		).values(),
	];

	const accountFields = useMemo(
		() => [
			{
				id: 'label',
				type: 'text',
				label: __( 'Account', 'flaghoist-outbound' ),
				enableHiding: false,
				enableGlobalSearch: true,
				filterBy: false,
				render: ( { item } ) => (
					<span className="flaghoist-outbound-account">
						<strong>{ item.label }</strong>
						{ item.name !== item.label && (
							<span>{ item.name }</span>
						) }
					</span>
				),
			},
			{
				id: 'network_id',
				type: 'integer',
				label: __( 'Network', 'flaghoist-outbound' ),
				elements: options( accounts, ( item ) => ( {
					value: item.network_id,
					label: item.network,
				} ) ),
				filterBy: { operators: [ 'is', 'isNot' ] },
			},
			{
				id: 'project_id',
				type: 'integer',
				label: __( 'Project', 'flaghoist-outbound' ),
				elements: options( accounts, ( item ) => ( {
					value: item.project_id,
					label:
						item.project ||
						__( 'No project', 'flaghoist-outbound' ),
				} ) ),
				filterBy: { operators: [ 'is', 'isNot' ] },
			},
			{
				id: 'connection',
				type: 'text',
				label: __( 'Connection', 'flaghoist-outbound' ),
				elements: [
					{
						value: 'automated',
						label: __( 'Automated', 'flaghoist-outbound' ),
					},
					{
						value: 'manual',
						label: __( 'Manual', 'flaghoist-outbound' ),
					},
				],
				filterBy: { operators: [ 'is' ] },
			},
			{
				id: 'state',
				type: 'text',
				label: __( 'State', 'flaghoist-outbound' ),
				enableSorting: false,
				filterBy: false,
				getValue: ( { item } ) => accountState( item ),
			},
			{
				id: 'limit',
				type: 'integer',
				label: __( 'Character limit', 'flaghoist-outbound' ),
				filterBy: false,
				render: ( { item } ) =>
					item.limit
						? item.limit
						: __( 'None', 'flaghoist-outbound' ),
			},
			{
				id: 'retired',
				type: 'boolean',
				label: __( 'In use', 'flaghoist-outbound' ),
				elements: [
					{
						value: false,
						label: __( 'In use', 'flaghoist-outbound' ),
					},
					{
						value: true,
						label: __( 'Retired', 'flaghoist-outbound' ),
					},
				],
				filterBy: { operators: [ 'is' ] },
				render: ( { item } ) =>
					item.retired
						? __( 'Retired', 'flaghoist-outbound' )
						: __( 'In use', 'flaghoist-outbound' ),
			},
		],
		[ accounts ]
	);

	const accountActions = [
		{
			id: 'edit',
			label: __( 'Edit', 'flaghoist-outbound' ),
			isPrimary: true,
			callback: ( [ item ] ) => setEditing( { type: 'account', item } ),
		},
		{
			id: 'test',
			label: __( 'Test connection', 'flaghoist-outbound' ),
			isEligible: ( item ) =>
				! item.retired &&
				'automated' === item.connection &&
				!! item.protocol &&
				! item.missing.length,
			modalHeader: __( 'Test connection', 'flaghoist-outbound' ),
			RenderModal: ( { items, closeModal } ) => (
				<Confirm
					message={ sprintf(
						/* translators: %s: account name. */
						__(
							'Test the connection of “%s”? The test makes one harmless request (one login for Bluesky) and never posts anything.',
							'flaghoist-outbound'
						),
						items[ 0 ].label
					) }
					confirmLabel={ __(
						'Test connection',
						'flaghoist-outbound'
					) }
					onClose={ closeModal }
					onConfirm={ async () => {
						const answer = await apiFetch( {
							path: `${ API }/accounts/${ items[ 0 ].id }/test`,
							method: 'POST',
						} );
						closeModal();
						notify(
							'connected' === answer.state
								? 'success'
								: 'warning',
							sprintf(
								/* translators: 1: account name, 2: what the test found. */
								_x(
									'%1$s: %2$s',
									'account and test result',
									'flaghoist-outbound'
								),
								items[ 0 ].label,
								answer.message
							)
						);
						await load();
					} }
				/>
			),
		},
	];

	const networkFields = useMemo(
		() => [
			{
				id: 'label',
				type: 'text',
				label: __( 'Network', 'flaghoist-outbound' ),
				enableHiding: false,
				enableGlobalSearch: true,
				filterBy: false,
			},
			{
				id: 'protocol',
				type: 'text',
				label: __( 'Protocol', 'flaghoist-outbound' ),
				filterBy: false,
				getValue: ( { item } ) => protocolName( item.protocol ),
			},
			{
				id: 'char_limit',
				type: 'integer',
				label: __( 'Character limit', 'flaghoist-outbound' ),
				filterBy: false,
				render: ( { item } ) =>
					item.char_limit || __( 'None', 'flaghoist-outbound' ),
			},
			{
				id: 'image_size',
				type: 'text',
				label: __( 'Suggested picture size', 'flaghoist-outbound' ),
				enableSorting: false,
				filterBy: false,
				render: ( { item } ) => item.image_size || '—',
			},
			{
				id: 'mentions',
				type: 'boolean',
				label: __( 'Takes @mentions', 'flaghoist-outbound' ),
				filterBy: false,
				render: ( { item } ) =>
					item.mentions
						? __( 'Yes', 'flaghoist-outbound' )
						: __( 'No', 'flaghoist-outbound' ),
			},
			{
				id: 'account_count',
				type: 'integer',
				label: __( 'Accounts', 'flaghoist-outbound' ),
				filterBy: false,
			},
		],
		[]
	);

	const networkActions = [
		{
			id: 'edit',
			label: __( 'Edit', 'flaghoist-outbound' ),
			isPrimary: true,
			callback: ( [ item ] ) => setEditing( { type: 'network', item } ),
		},
	];

	const startTab = new URLSearchParams( window.location.search ).get( 'tab' );
	const tabs = [
		{ name: 'accounts', title: __( 'Accounts', 'flaghoist-outbound' ) },
		{ name: 'networks', title: __( 'Networks', 'flaghoist-outbound' ) },
	];

	const wallLink = CONFIG.wallAccounts ? (
		<Button
			__next40pxDefaultSize
			variant="secondary"
			href={ CONFIG.wallAccounts }
		>
			{ __(
				'Add networks and accounts in Flaghoist Log',
				'flaghoist-outbound'
			) }
		</Button>
	) : null;

	const renderTab = ( tab ) => {
		if ( 'networks' === tab.name ) {
			return (
				<ListCard
					// One list per tab: without a key React keeps the first tab's view when the tab changes.
					key={ tab.name }
					title={ __( 'Networks', 'flaghoist-outbound' ) }
					intro={
						<p>
							{ __(
								'What each network accepts. Networks are added and named in Flaghoist Log, which also sets their protocol.',
								'flaghoist-outbound'
							) }
						</p>
					}
					items={ state.networks }
					fields={ networkFields }
					actions={ networkActions }
					defaultView={ {
						type: 'table',
						search: '',
						filters: [],
						page: 1,
						perPage: 20,
						sort: { field: 'label', direction: 'asc' },
						titleField: 'label',
						fields: [
							'protocol',
							'char_limit',
							'image_size',
							'mentions',
							'account_count',
						],
						layout: {},
					} }
					searchLabel={ __(
						'Search networks',
						'flaghoist-outbound'
					) }
					empty={ __(
						'No network yet: add one in Flaghoist Log.',
						'flaghoist-outbound'
					) }
				/>
			);
		}
		return (
			<ListCard
				// One list per tab: without a key React keeps the first tab's view when the tab changes.
				key={ tab.name }
				title={ __( 'Accounts', 'flaghoist-outbound' ) }
				intro={
					<p>
						{ __(
							'How each of your accounts is reached. Automated: Outbound sends through the network’s API, with the connection details below. Manual: you get an e-mail with the text when it is due, post it yourself, then mark it as posted. A retired account is never offered in the composer.',
							'flaghoist-outbound'
						) }
					</p>
				}
				items={ state.accounts }
				fields={ accountFields }
				actions={ accountActions }
				defaultView={ {
					type: 'table',
					search: '',
					filters: [
						{ field: 'retired', operator: 'is', value: false },
					],
					page: 1,
					perPage: 20,
					sort: { field: 'label', direction: 'asc' },
					titleField: 'label',
					fields: [
						'network_id',
						'project_id',
						'connection',
						'state',
						'limit',
					],
					layout: {},
				} }
				searchLabel={ __( 'Search accounts', 'flaghoist-outbound' ) }
				empty={ __(
					'No account here: add one in Flaghoist Log, or change the filters.',
					'flaghoist-outbound'
				) }
			/>
		);
	};

	const editingNetwork =
		'account' === editing?.type
			? networks.find( ( item ) => item.id === editing.item.network_id )
			: null;

	return (
		<div className="flaghoist-outbound-accounts">
			{ notice }
			<div className="flaghoist-outbound-buttons is-start">
				{ wallLink }
			</div>
			<TabPanel
				className="flaghoist-outbound-tabs"
				tabs={ tabs }
				initialTabName={
					TAB_NAMES.includes( startTab ) ? startTab : 'accounts'
				}
				onSelect={ ( name ) => {
					const url = new URL( window.location.href );
					url.searchParams.set( 'tab', name );
					window.history.replaceState( null, '', url );
				} }
			>
				{ renderTab }
			</TabPanel>
			{ 'account' === editing?.type && (
				<AccountForm
					account={ editing.item }
					network={ editingNetwork }
					onClose={ () => setEditing( null ) }
					onSaved={ async ( saved ) => {
						setEditing( null );
						notify(
							'success',
							sprintf(
								/* translators: %s: account name. */
								__(
									'Account “%s” saved.',
									'flaghoist-outbound'
								),
								saved.label
							)
						);
						await load();
					} }
				/>
			) }
			{ 'network' === editing?.type && (
				<NetworkForm
					network={ editing.item }
					onClose={ () => setEditing( null ) }
					onSaved={ async ( saved ) => {
						setEditing( null );
						notify(
							'success',
							sprintf(
								/* translators: %s: network name. */
								__(
									'Network “%s” saved.',
									'flaghoist-outbound'
								),
								saved.label
							)
						);
						await load();
					} }
				/>
			) }
		</div>
	);
}

const root = document.getElementById( 'flaghoist-outbound-accounts' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
