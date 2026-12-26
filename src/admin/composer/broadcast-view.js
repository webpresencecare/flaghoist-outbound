/**
 * An existing broadcast: its text and details (editable), its variants (one per account, each opened in the editor),
 * more accounts to send it to, and a translation to start.
 */
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	CheckboxControl,
	Notice,
	RadioControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import { useCallback, useEffect, useMemo, useState } from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import AccountPicker from './accounts';
import { AddedContacts, call } from './common';
import MentionTextarea from './mention-textarea';
import { detailFields } from './new-broadcast';
import { VariantCard } from './variant-editor';

/**
 * The broadcast's own text and details, shown, or changed after "Edit the broadcast".
 *
 * @param {Object}                                      props
 * @param {Object}                                      props.broadcast Broadcast.
 * @param {Object}                                      props.setup     GET /composer.
 * @param {(broadcast: Object) => void}                 props.onSaved   Receives the saved broadcast.
 * @param {(s: string, m: string, e: ?Element) => void} props.notify    Says something.
 */
function Summary( { broadcast, setup, onSaved, notify } ) {
	const [ editing, setEditing ] = useState( false );
	const [ text, setText ] = useState( broadcast.text );
	const [ details, setDetails ] = useState( {
		tags: broadcast.tags,
		language: broadcast.language,
	} );
	const [ busy, setBusy ] = useState( false );
	const fields = useMemo(
		() => detailFields( setup.tags || [] ),
		[ setup.tags ]
	);

	const save = async () => {
		setBusy( true );
		try {
			const answer = await call( `/broadcasts/${ broadcast.id }`, {
				text,
				tags: details.tags,
				language: details.language,
			} );
			onSaved( answer.broadcast );
			setEditing( false );
			notify(
				'success',
				__(
					'Broadcast saved. Its variants keep their own texts.',
					'flaghoist-outbound'
				)
			);
		} catch ( failure ) {
			notify( 'error', failure.message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card className="flaghoist-outbound-card-panel">
			<CardHeader>
				<h2 className="flaghoist-outbound-card-title">
					{ __( 'Broadcast', 'flaghoist-outbound' ) }
				</h2>
				{ editing ? null : (
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ () => setEditing( true ) }
					>
						{ __( 'Edit the broadcast', 'flaghoist-outbound' ) }
					</Button>
				) }
			</CardHeader>
			<CardBody>
				{ editing ? (
					<>
						<MentionTextarea
							label={ __( 'Text', 'flaghoist-outbound' ) }
							value={ text }
							onChange={ setText }
							searchArgs={ {
								account_ids: broadcast.variants
									.map( ( variant ) => variant.account?.id )
									.filter( Boolean ),
							} }
							help={ __(
								'The text accounts added later start from. The variants already made keep their own.',
								'flaghoist-outbound'
							) }
						/>
						<DataForm
							data={ details }
							fields={ fields }
							form={ {
								layout: { type: 'regular' },
								fields: [ 'tags', 'language' ],
							} }
							onChange={ ( edits ) =>
								setDetails( ( current ) => ( {
									...current,
									...edits,
								} ) )
							}
						/>
						<div className="flaghoist-outbound-buttons">
							<Button
								__next40pxDefaultSize
								variant="tertiary"
								onClick={ () => {
									setText( broadcast.text );
									setDetails( {
										tags: broadcast.tags,
										language: broadcast.language,
									} );
									setEditing( false );
								} }
							>
								{ __( 'Cancel', 'flaghoist-outbound' ) }
							</Button>
							<Button
								__next40pxDefaultSize
								variant="primary"
								onClick={ save }
								disabled={ busy || ! text.trim() }
								accessibleWhenDisabled
								isBusy={ busy }
							>
								{ __(
									'Save the broadcast',
									'flaghoist-outbound'
								) }
							</Button>
						</div>
					</>
				) : (
					<>
						<div className="flaghoist-outbound-sent-text">
							{ broadcast.display }
						</div>
						<dl className="flaghoist-outbound-details">
							<dt>{ __( 'Project', 'flaghoist-outbound' ) }</dt>
							<dd>
								{ broadcast.project ||
									__( 'None', 'flaghoist-outbound' ) }
							</dd>
							<dt>{ __( 'Language', 'flaghoist-outbound' ) }</dt>
							<dd>
								{ broadcast.language ||
									__( 'Not set', 'flaghoist-outbound' ) }
							</dd>
							<dt>{ __( 'Tags', 'flaghoist-outbound' ) }</dt>
							<dd>
								{ broadcast.tags.length
									? broadcast.tags.join( ', ' )
									: __( 'None', 'flaghoist-outbound' ) }
							</dd>
							{ broadcast.translated_from ? (
								<>
									<dt>
										{ __(
											'Translation of',
											'flaghoist-outbound'
										) }
									</dt>
									<dd>
										<a
											href={
												broadcast.translated_from.url
											}
										>
											{ sprintf(
												/* translators: 1: broadcast number, 2: language code. */
												__(
													'Broadcast %1$d (%2$s)',
													'flaghoist-outbound'
												),
												broadcast.translated_from.id,
												broadcast.translated_from
													.language || '?'
											) }
										</a>
									</dd>
								</>
							) : null }
							{ broadcast.translations.length ? (
								<>
									<dt>
										{ __(
											'Translations',
											'flaghoist-outbound'
										) }
									</dt>
									<dd>
										<ul className="flaghoist-outbound-inline-list">
											{ broadcast.translations.map(
												( one ) => (
													<li key={ one.id }>
														<a href={ one.url }>
															{ sprintf(
																/* translators: 1: broadcast number, 2: language code. */
																__(
																	'Broadcast %1$d (%2$s)',
																	'flaghoist-outbound'
																),
																one.id,
																one.language ||
																	'?'
															) }
														</a>
													</li>
												)
											) }
										</ul>
									</dd>
								</>
							) : null }
						</dl>
					</>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * The list of variants, the open one marked.
 *
 * @param {Object}               props
 * @param {Array}                props.variants Variants.
 * @param {number}               props.current  Open variant.
 * @param {(id: number) => void} props.onOpen   Opens one.
 */
function VariantList( { variants, current, onOpen } ) {
	return (
		<nav
			className="flaghoist-outbound-variant-list"
			aria-label={ __(
				'Variants of this broadcast',
				'flaghoist-outbound'
			) }
		>
			<h2 className="flaghoist-outbound-label">
				{ sprintf(
					/* translators: %d: number of variants. */
					_n(
						'%d variant',
						'%d variants',
						variants.length,
						'flaghoist-outbound'
					),
					variants.length
				) }
			</h2>
			<ul>
				{ variants.map( ( variant ) => (
					<li key={ variant.id }>
						<Button
							variant={
								variant.id === current ? 'primary' : 'secondary'
							}
							aria-current={
								variant.id === current ? 'true' : undefined
							}
							onClick={ () => onOpen( variant.id ) }
						>
							{ sprintf(
								/* translators: 1: network and account, 2: status. */
								_x(
									'%1$s (%2$s)',
									'account and status',
									'flaghoist-outbound'
								),
								variant.account?.title ||
									__(
										'Account deleted',
										'flaghoist-outbound'
									),
								variant.status_label
							) }
						</Button>
					</li>
				) ) }
			</ul>
		</nav>
	);
}

/**
 * More accounts for this broadcast.
 *
 * @param {Object}                                      props
 * @param {Object}                                      props.broadcast Broadcast.
 * @param {Object}                                      props.setup     GET /composer.
 * @param {number}                                      props.from      The open variant.
 * @param {(answer: Object) => void}                    props.onAdded   Receives the answer.
 * @param {(s: string, m: string, e: ?Element) => void} props.notify    Says something.
 */
function AddAccounts( { broadcast, setup, from, onAdded, notify } ) {
	const [ selected, setSelected ] = useState( [] );
	const [ source, setSource ] = useState( 'broadcast' );
	const [ busy, setBusy ] = useState( false );
	const accounts = setup.accounts.filter( ( account ) =>
		broadcast.addable.includes( account.id )
	);

	const add = async () => {
		setBusy( true );
		try {
			const answer = await call(
				`/broadcasts/${ broadcast.id }/variants`,
				{
					account_ids: selected,
					source,
					from_variant: from,
				}
			);
			setSelected( [] );
			notify(
				'success',
				sprintf(
					/* translators: %d: number of variants. */
					_n(
						'%d draft variant added. It is open below.',
						'%d draft variants added. The first one is open below.',
						answer.created.length,
						'flaghoist-outbound'
					),
					answer.created.length
				),
				<AddedContacts added={ answer.added_contacts } />
			);
			onAdded( answer );
		} catch ( failure ) {
			notify( 'error', failure.message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card className="flaghoist-outbound-card-panel">
			<CardHeader>
				<h2 className="flaghoist-outbound-card-title">
					{ __( 'Also send it to', 'flaghoist-outbound' ) }
				</h2>
			</CardHeader>
			<CardBody>
				{ accounts.length ? (
					<>
						<AccountPicker
							legend={ __( 'Accounts', 'flaghoist-outbound' ) }
							accounts={ accounts }
							projects={ setup.projects }
							selected={ selected }
							onChange={ setSelected }
						/>
						<RadioControl
							label={ __( 'Start from', 'flaghoist-outbound' ) }
							selected={ source }
							options={ [
								{
									value: 'broadcast',
									label: __(
										'the broadcast’s text',
										'flaghoist-outbound'
									),
								},
								{
									value: 'variant',
									label: __(
										'the open variant’s text, as last saved',
										'flaghoist-outbound'
									),
								},
							] }
							onChange={ setSource }
						/>
						<p className="flaghoist-outbound-help">
							{ __(
								'Each new variant is a draft with the open variant’s pictures and link card.',
								'flaghoist-outbound'
							) }
						</p>
						<div className="flaghoist-outbound-buttons">
							<Button
								__next40pxDefaultSize
								variant="secondary"
								onClick={ add }
								disabled={ ! selected.length || busy }
								accessibleWhenDisabled
								isBusy={ busy }
							>
								{ __( 'Add variants', 'flaghoist-outbound' ) }
							</Button>
						</div>
					</>
				) : (
					<p className="flaghoist-outbound-help">
						{ __(
							'Every account already has a variant of this broadcast.',
							'flaghoist-outbound'
						) }
					</p>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * A translation to start.
 *
 * @param {Object}                                       props
 * @param {Object}                                       props.broadcast Broadcast.
 * @param {boolean}                                      props.ai        AI offered.
 * @param {(broadcast: number, variant: number) => void} props.onOpen    Opens the new broadcast.
 * @param {(s: string, m: string, e: ?Element) => void}  props.notify    Says something.
 */
function Translate( { broadcast, ai, onOpen, notify } ) {
	const [ language, setLanguage ] = useState( '' );
	const [ useAi, setUseAi ] = useState( ai );
	const [ busy, setBusy ] = useState( false );
	const valid = /^[A-Za-z][A-Za-z0-9_-]{1,19}$/.test( language );

	const create = async () => {
		setBusy( true );
		try {
			const answer = await call(
				`/broadcasts/${ broadcast.id }/translations`,
				{ language, use_ai: ai && useAi }
			);
			if ( answer.ai ) {
				notify(
					'success',
					__(
						'Translation started with the AI’s text. Check each variant before scheduling it.',
						'flaghoist-outbound'
					)
				);
			} else if ( answer.ai_error ) {
				notify(
					'warning',
					sprintf(
						/* translators: %s: error message. */
						__(
							'The AI could not translate (%s): the new broadcast has the original text. Translate it by hand before scheduling.',
							'flaghoist-outbound'
						),
						answer.ai_error
					)
				);
			} else {
				notify(
					'warning',
					__(
						'Translation started with the original text: translate it by hand before scheduling.',
						'flaghoist-outbound'
					)
				);
			}
			onOpen( answer.broadcast.id, answer.variant_id );
		} catch ( failure ) {
			notify( 'error', failure.message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card className="flaghoist-outbound-card-panel">
			<CardHeader>
				<h2 className="flaghoist-outbound-card-title">
					{ __( 'Translation', 'flaghoist-outbound' ) }
				</h2>
			</CardHeader>
			<CardBody>
				<p className="flaghoist-outbound-help">
					{ __(
						'Starts a new broadcast in another language, with a draft on each account this one goes to, keeping its mentions and pictures.',
						'flaghoist-outbound'
					) }
				</p>
				<div className="flaghoist-outbound-row is-bottom">
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Language code', 'flaghoist-outbound' ) }
						help={ __(
							'For example fr, de or pt-br.',
							'flaghoist-outbound'
						) }
						value={ language }
						onChange={ setLanguage }
					/>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ create }
						disabled={ ! valid || busy }
						accessibleWhenDisabled
						isBusy={ busy }
					>
						{ __( 'Start the translation', 'flaghoist-outbound' ) }
					</Button>
				</div>
				{ ai ? (
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ __(
							'Translate the text with AI (to check before scheduling)',
							'flaghoist-outbound'
						) }
						checked={ useAi }
						onChange={ setUseAi }
					/>
				) : (
					<p className="flaghoist-outbound-help">
						{ __(
							'No AI provider is set up on this site: the new broadcast starts with the original text, to translate by hand.',
							'flaghoist-outbound'
						) }
					</p>
				) }
			</CardBody>
		</Card>
	);
}

/**
 * The screen.
 *
 * @param {Object}                                       props
 * @param {number}                                       props.id        Broadcast id.
 * @param {number}                                       props.variantId Variant to open (0: the first).
 * @param {Object}                                       props.setup     GET /composer.
 * @param {boolean}                                      props.ai        AI offered.
 * @param {(broadcast: number, variant: number) => void} props.onOpen    Opens a broadcast or variant.
 * @param {(s: string, m: string, e: ?Element) => void}  props.notify    Says something.
 */
export default function BroadcastView( {
	id,
	variantId,
	setup,
	ai,
	onOpen,
	notify,
} ) {
	const [ broadcast, setBroadcast ] = useState( null );
	const [ error, setError ] = useState( '' );

	const load = useCallback(
		() =>
			call( `/broadcasts/${ id }` )
				.then( ( answer ) => {
					setBroadcast( answer.broadcast );
					setError( '' );
				} )
				.catch( ( failure ) => setError( failure.message ) ),
		[ id ]
	);

	useEffect( () => {
		setBroadcast( null );
		load();
	}, [ load ] );

	if ( error ) {
		return (
			<Notice status="error" isDismissible={ false }>
				<p>{ error }</p>
				<p>
					<Button variant="link" onClick={ () => onOpen( 0, 0 ) }>
						{ __( 'Write a new broadcast', 'flaghoist-outbound' ) }
					</Button>
				</p>
			</Notice>
		);
	}
	if ( ! broadcast ) {
		return <Spinner />;
	}

	const variants = broadcast.variants;
	const current =
		variants.find( ( variant ) => variant.id === variantId ) ||
		variants[ 0 ];

	return (
		<div className="flaghoist-outbound-broadcast">
			<Summary
				key={ `summary-${ broadcast.id }` }
				broadcast={ broadcast }
				setup={ setup }
				onSaved={ setBroadcast }
				notify={ notify }
			/>
			{ variants.length ? (
				<VariantList
					variants={ variants }
					current={ current.id }
					onOpen={ ( variant ) => onOpen( broadcast.id, variant ) }
				/>
			) : (
				<p className="flaghoist-outbound-help">
					{ __(
						'This broadcast has no variant left.',
						'flaghoist-outbound'
					) }
				</p>
			) }
			{ current ? (
				<VariantCard
					key={ `variant-${ current.id }` }
					variant={ current }
					ai={ ai }
					notify={ notify }
					onSaved={ ( saved ) => {
						setBroadcast( ( state ) => ( {
							...state,
							variants: state.variants.map( ( one ) =>
								one.id === saved.id ? saved : one
							),
						} ) );
					} }
				/>
			) : null }
			<AddAccounts
				broadcast={ broadcast }
				setup={ setup }
				from={ current ? current.id : 0 }
				notify={ notify }
				onAdded={ ( answer ) => {
					setBroadcast( answer.broadcast );
					onOpen( broadcast.id, answer.created[ 0 ] );
				} }
			/>
			<Translate
				broadcast={ broadcast }
				ai={ ai }
				onOpen={ onOpen }
				notify={ notify }
			/>
			<p>
				<Button variant="link" onClick={ () => onOpen( 0, 0 ) }>
					{ __( 'Write a new broadcast', 'flaghoist-outbound' ) }
				</Button>
			</p>
		</div>
	);
}
