/**
 * One variant: its own text (with the @ search and its live preview), title (long-form and video networks), video
 * address, pictures, link card, first comment (networks that take replies), the handle to use for a contact with
 * several on the network, the optional AI suggestion, and when it goes. A sent variant is read only and says where it
 * went; a manual account's variant ready to post shows the text to copy and takes the address it was posted at.
 */
import { speak } from '@wordpress/a11y';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	ExternalLink,
	Notice,
	SelectControl,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import { date } from '@wordpress/date';
import {
	createInterpolateElement,
	useMemo,
	useState,
} from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { AddedContacts, call } from './common';
import LinkCard, { cardUrl } from './link-card';
import MentionTextarea from './mention-textarea';
import Pictures from './pictures';
import { PreviewCard, usePreviews } from './preview';

const DAY = 24 * 60 * 60 * 1000;

/** The status of a manual account's variant ready to post by hand. */
const MANUAL = 'flaghoist_ob_manual';

/** The status of a variant the queue is sending right now. */
const SENDING = 'flaghoist_ob_sending';

/**
 * What a sent variant shows.
 *
 * @param {Object} props
 * @param {Object} props.variant Variant.
 */
function SentVariant( { variant } ) {
	return (
		<>
			<Notice status="success" isDismissible={ false }>
				<p>
					{ variant.sent_gmt
						? sprintf(
								/* translators: 1: status, 2: date and time (GMT). */
								__( '%1$s (%2$s GMT)', 'flaghoist-outbound' ),
								variant.status_label,
								variant.sent_gmt
							)
						: variant.status_label }
				</p>
				{ variant.remote_url ? (
					<p>
						<ExternalLink href={ variant.remote_url }>
							{ __(
								'See it on the network',
								'flaghoist-outbound'
							) }
						</ExternalLink>
					</p>
				) : null }
			</Notice>
			<p className="flaghoist-outbound-help">
				{ __(
					'A sent variant is a record on the timeline: it no longer changes here.',
					'flaghoist-outbound'
				) }
			</p>
			<div className="flaghoist-outbound-sent-text">{ variant.text }</div>
			{ variant.media?.length ? (
				<div className="flaghoist-outbound-row">
					{ variant.media.map( ( item ) => (
						<img
							key={ item.id }
							src={ item.url }
							alt={ item.alt }
							width={ 64 }
							height={ 64 }
						/>
					) ) }
				</div>
			) : null }
			{ variant.first_comment_url ? (
				<p>
					<ExternalLink href={ variant.first_comment_url }>
						{ __( 'See the first comment', 'flaghoist-outbound' ) }
					</ExternalLink>
				</p>
			) : null }
		</>
	);
}

/**
 * A manual account's variant ready to post: the text to copy, and the address it was posted at.
 *
 * @param {Object}                props
 * @param {Object}                props.variant  Variant.
 * @param {(url: string) => void} props.onPosted Receives the address.
 * @param {boolean}               props.busy     Saving.
 */
function ManualPost( { variant, onPosted, busy } ) {
	const [ url, setUrl ] = useState( variant.video_url || '' );
	const copy = () => {
		window.navigator.clipboard
			?.writeText( variant.final_text )
			.then( () => speak( __( 'Text copied.', 'flaghoist-outbound' ) ) )
			.catch( () => {} );
	};
	return (
		<Notice status="info" isDismissible={ false }>
			<p>
				{ createInterpolateElement(
					__(
						'<strong>Ready to post by hand.</strong> Copy the text, post it on the network, then paste the address of the post here.',
						'flaghoist-outbound'
					),
					{ strong: <strong /> }
				) }
			</p>
			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Text to post', 'flaghoist-outbound' ) }
				value={ variant.final_text }
				readOnly
				rows={ 4 }
				onChange={ () => {} }
			/>
			<div className="flaghoist-outbound-row">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ copy }
				>
					{ __( 'Copy the text', 'flaghoist-outbound' ) }
				</Button>
			</div>
			<div className="flaghoist-outbound-row is-bottom">
				<div className="flaghoist-outbound-grow">
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						type="url"
						label={ __(
							'Address of the post',
							'flaghoist-outbound'
						) }
						placeholder="https://"
						value={ url }
						onChange={ setUrl }
					/>
				</div>
				<Button
					__next40pxDefaultSize
					variant="primary"
					disabled={ ! /^https?:\/\/./.test( url ) || busy }
					accessibleWhenDisabled
					isBusy={ busy }
					onClick={ () => onPosted( url ) }
				>
					{ __( 'Mark as posted', 'flaghoist-outbound' ) }
				</Button>
			</div>
		</Notice>
	);
}

/**
 * The editor.
 *
 * @param {Object}                                      props
 * @param {Object}                                      props.variant Variant (Rest_Composer::variant_data()).
 * @param {boolean}                                     props.ai      AI suggestions offered.
 * @param {(variant: Object) => void}                   props.onSaved Receives the saved variant.
 * @param {(s: string, m: string, e: ?Element) => void} props.notify  Says something.
 */
export default function VariantEditor( { variant, ai, onSaved, notify } ) {
	const account = variant.account || {};
	const style = account.style || {};
	const [ text, setText ] = useState( variant.text );
	const [ fields, setFields ] = useState( {
		title: variant.title,
		video_url: variant.video_url,
	} );
	const [ firstComment, setFirstComment ] = useState( variant.first_comment );
	const [ media, setMedia ] = useState( variant.media || [] );
	const [ card, setCard ] = useState( variant.link );
	const [ noCard, setNoCard ] = useState( false );
	const [ choices, setChoices ] = useState( variant.choices || {} );
	const [ aiGenerated, setAiGenerated ] = useState( variant.ai_generated );
	const [ schedule, setSchedule ] = useState( variant.schedule );
	const [ language, setLanguage ] = useState( '' );
	const [ busy, setBusy ] = useState( '' );
	const { first_url: firstUrl, previews } = usePreviews( {
		text,
		variant_id: variant.sent || SENDING === variant.status ? 0 : variant.id,
		choices,
	} );
	const preview = previews[ 0 ];
	const formFields = useMemo(
		() => [
			{
				id: 'title',
				type: 'text',
				label: __( 'Title', 'flaghoist-outbound' ),
				description: style.video_url
					? __(
							'Leave it empty to take the video’s own title when saving.',
							'flaghoist-outbound'
						)
					: __(
							'The post’s title on the site it goes to. Empty: the start of the text.',
							'flaghoist-outbound'
						),
			},
			{
				id: 'video_url',
				type: 'url',
				label: __( 'Video address', 'flaghoist-outbound' ),
				description: __(
					'YouTube or PeerTube. Shown from its address on the timeline; the video is never copied into the Media Library.',
					'flaghoist-outbound'
				),
			},
		],
		[ style.video_url ]
	);
	const formIds = [
		'field' === style.title ? 'title' : null,
		style.video_url ? 'video_url' : null,
	].filter( Boolean );

	if ( variant.sent ) {
		return <SentVariant variant={ variant } />;
	}
	if ( SENDING === variant.status ) {
		// Nothing to edit: the server refuses a save until the send is over.
		return (
			<Notice status="info" isDismissible={ false }>
				{ __(
					'This variant is being sent right now. Reload the page in a moment to see where it went.',
					'flaghoist-outbound'
				) }
			</Notice>
		);
	}

	const save = async ( action, remoteUrl = '' ) => {
		setBusy( action );
		const data = {
			action,
			text,
			media_ids: media.map( ( item ) => item.id ),
			choices,
			ai_generated: aiGenerated,
			date: 'schedule' === action ? schedule : '',
		};
		if ( ! style.video_url ) {
			data.link_url = cardUrl( card, noCard, firstUrl );
		}
		if ( 'field' === style.title ) {
			data.title = fields.title;
		}
		if ( style.video_url ) {
			data.video_url = fields.video_url;
		}
		if ( account.first_comment ) {
			data.first_comment = firstComment;
		}
		if ( 'posted' === action ) {
			data.remote_url = remoteUrl;
		}
		try {
			const answer = await call(
				`/composer/variants/${ variant.id }`,
				data
			);
			let message = __( 'Draft saved.', 'flaghoist-outbound' );
			if ( answer.notice ) {
				message = answer.notice;
			} else if ( 'posted' === action ) {
				message = __( 'Marked as posted.', 'flaghoist-outbound' );
			} else if ( 'schedule' === action && schedule ) {
				message = sprintf(
					/* translators: %s: date and time, site time. */
					__( 'Scheduled for %s (site time).', 'flaghoist-outbound' ),
					schedule.replace( 'T', ' ' )
				);
			} else if ( 'schedule' === action || 'now' === action ) {
				message = __(
					'Saved: it goes out as soon as possible.',
					'flaghoist-outbound'
				);
			}
			notify(
				answer.notice ? 'warning' : 'success',
				message,
				<AddedContacts added={ answer.added_contacts } />
			);
			onSaved( answer.variant );
		} catch ( failure ) {
			notify( 'error', failure.message );
			if ( failure.data?.saved && failure.data.variant ) {
				onSaved( failure.data.variant );
			}
		} finally {
			setBusy( '' );
		}
	};

	const suggest = async ( mode ) => {
		setBusy( 'ai' );
		try {
			const answer = await call( '/ai', {
				mode,
				text,
				variant_id: variant.id,
				language: 'translate' === mode ? language : undefined,
			} );
			setText( answer.text );
			setAiGenerated( true );
			if ( answer.lost?.length ) {
				notify(
					'warning',
					sprintf(
						/* translators: %s: names, comma separated. */
						__(
							'The suggestion is in the text, but it left out the mention of: %s. Put it back if needed.',
							'flaghoist-outbound'
						),
						answer.lost.join( ', ' )
					)
				);
			} else {
				notify(
					'info',
					__(
						'The suggestion is in the text. Check it before saving: nothing is sent without you.',
						'flaghoist-outbound'
					)
				);
			}
		} catch ( failure ) {
			notify( 'error', failure.message );
		} finally {
			setBusy( '' );
		}
	};

	const retired = !! account.retired;
	const now = date( 'Y-m-d\\TH:i', new Date() );
	const textLabel =
		'optional' === style.text
			? __( 'Description (optional)', 'flaghoist-outbound' )
			: __( 'Text', 'flaghoist-outbound' );

	return (
		<div className="flaghoist-outbound-variant">
			<p className="flaghoist-outbound-status">
				{ sprintf(
					/* translators: %s: status. */
					__( 'Status: %s', 'flaghoist-outbound' ),
					variant.status_label
				) }
				{ variant.ai_generated ? (
					<span className="flaghoist-outbound-badge">
						{ __( 'AI suggestion', 'flaghoist-outbound' ) }
					</span>
				) : null }
			</p>
			{ variant.last_error ? (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: what went wrong. */
						__( 'Last problem: %s', 'flaghoist-outbound' ),
						variant.last_error
					) }
				</Notice>
			) : null }
			{ retired ? (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'This account is retired, so this variant can only be saved as a draft. Bring the account back in Flaghoist Log to schedule it.',
						'flaghoist-outbound'
					) }
				</Notice>
			) : null }
			{ MANUAL === variant.status ? (
				<ManualPost
					variant={ variant }
					busy={ 'posted' === busy }
					onPosted={ ( url ) => save( 'posted', url ) }
				/>
			) : null }
			{ formIds.length ? (
				<DataForm
					data={ fields }
					fields={ formFields }
					form={ { layout: { type: 'regular' }, fields: formIds } }
					onChange={ ( edits ) =>
						setFields( ( current ) => ( { ...current, ...edits } ) )
					}
				/>
			) : null }
			{ 'none' !== style.text ? (
				<MentionTextarea
					label={ textLabel }
					value={ text }
					onChange={ setText }
					searchArgs={ { variant_id: variant.id } }
				/>
			) : null }
			{ preview ? (
				<section
					className="flaghoist-outbound-section"
					aria-label={ __( 'Preview', 'flaghoist-outbound' ) }
				>
					<PreviewCard preview={ preview } showName={ false } />
				</section>
			) : null }
			{ preview?.several?.map( ( contact ) => (
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					key={ contact.contact_id }
					label={ sprintf(
						/* translators: %s: contact name. */
						__(
							'Handle of %s on this network',
							'flaghoist-outbound'
						),
						contact.name
					) }
					value={ String(
						choices[ contact.contact_id ] || contact.chosen
					) }
					options={ contact.handles.map( ( row ) => ( {
						value: String( row.id ),
						label: '@' + row.handle,
					} ) ) }
					onChange={ ( value ) =>
						setChoices( ( current ) => ( {
							...current,
							[ contact.contact_id ]: Number( value ),
						} ) )
					}
				/>
			) ) }
			{ ai && 'none' !== style.text ? (
				<fieldset className="flaghoist-outbound-ai">
					<legend className="flaghoist-outbound-label">
						{ __( 'AI suggestions', 'flaghoist-outbound' ) }
					</legend>
					<div className="flaghoist-outbound-row is-bottom">
						<Button
							__next40pxDefaultSize
							variant="secondary"
							onClick={ () => suggest( 'rewrite' ) }
							disabled={ ! text.trim() || !! busy }
							accessibleWhenDisabled
							isBusy={ 'ai' === busy }
						>
							{ __(
								'Suggest a rewrite for this network',
								'flaghoist-outbound'
							) }
						</Button>
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __(
								'Translate into (language code)',
								'flaghoist-outbound'
							) }
							value={ language }
							onChange={ setLanguage }
						/>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							onClick={ () => suggest( 'translate' ) }
							disabled={
								! text.trim() ||
								! /^[A-Za-z][A-Za-z0-9_-]{1,19}$/.test(
									language
								) ||
								!! busy
							}
							accessibleWhenDisabled
						>
							{ __( 'Translate', 'flaghoist-outbound' ) }
						</Button>
					</div>
				</fieldset>
			) : null }
			{ style.video_url ? null : (
				<LinkCard
					firstUrl={ firstUrl }
					card={ card }
					noCard={ noCard }
					onCard={ setCard }
					onNoCard={ setNoCard }
					notify={ notify }
				/>
			) }
			<Pictures
				media={ media }
				onChange={ setMedia }
				max={ account.max_images || 0 }
				notify={ notify }
			/>
			{ account.first_comment ? (
				<MentionTextarea
					label={ __( 'First comment', 'flaghoist-outbound' ) }
					value={ firstComment }
					onChange={ setFirstComment }
					rows={ 3 }
					searchArgs={ { variant_id: variant.id } }
					help={ __(
						'Optional. Sent as a reply right after the post: the place for a link that a network’s algorithm would hold against the post itself.',
						'flaghoist-outbound'
					) }
				/>
			) : null }
			{ retired ? null : (
				<div className="flaghoist-outbound-row is-bottom flaghoist-outbound-schedule">
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						type="datetime-local"
						label={ __( 'Schedule for', 'flaghoist-outbound' ) }
						help={ __(
							'Site time. Leave it empty to send as soon as you click Schedule.',
							'flaghoist-outbound'
						) }
						min={ now }
						step={ 60 }
						value={ schedule }
						onChange={ setSchedule }
					/>
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ () =>
							setSchedule(
								date(
									'Y-m-d\\TH:i',
									new Date( Date.now() + DAY )
								)
							)
						}
					>
						{ __( 'Tomorrow, same time', 'flaghoist-outbound' ) }
					</Button>
				</div>
			) }
			<div className="flaghoist-outbound-buttons">
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ () => save( 'draft' ) }
					disabled={ !! busy }
					accessibleWhenDisabled
					isBusy={ 'draft' === busy }
				>
					{ __( 'Save draft', 'flaghoist-outbound' ) }
				</Button>
				{ retired ? null : (
					<>
						<Button
							__next40pxDefaultSize
							variant="secondary"
							onClick={ () => save( 'schedule' ) }
							disabled={ !! busy || !! preview?.over }
							accessibleWhenDisabled
							isBusy={ 'schedule' === busy }
						>
							{ __( 'Schedule', 'flaghoist-outbound' ) }
						</Button>
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ () => save( 'now' ) }
							disabled={ !! busy || !! preview?.over }
							accessibleWhenDisabled
							isBusy={ 'now' === busy }
						>
							{ __( 'Send now', 'flaghoist-outbound' ) }
						</Button>
					</>
				) }
			</div>
			{ preview?.over ? (
				<p className="flaghoist-outbound-help">
					{ __(
						'The text is over this account’s limit: shorten it to schedule or send it.',
						'flaghoist-outbound'
					) }
				</p>
			) : null }
		</div>
	);
}

/**
 * A variant in a card with its account as heading.
 *
 * @param {Object} props Same as VariantEditor.
 */
export function VariantCard( props ) {
	const account = props.variant.account;
	return (
		<Card className="flaghoist-outbound-card-panel">
			<CardHeader>
				<h2 className="flaghoist-outbound-card-title">
					{ account
						? account.title
						: __( 'Account deleted', 'flaghoist-outbound' ) }
				</h2>
			</CardHeader>
			<CardBody>
				<VariantEditor { ...props } />
			</CardBody>
		</Card>
	);
}
