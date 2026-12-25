/**
 * A new broadcast: the text written once, the accounts it goes to, a preview per account, the link card, the
 * pictures, tags and language. "Create variants" makes a draft variant per account and opens the first one.
 */
import { Button, Card, CardBody, Notice } from '@wordpress/components';
import { DataForm } from '@wordpress/dataviews/wp';
import {
	createInterpolateElement,
	useMemo,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import AccountPicker from './accounts';
import { AddedContacts, BOOT, call } from './common';
import LinkCard, { cardUrl } from './link-card';
import MentionTextarea from './mention-textarea';
import Pictures from './pictures';
import { PreviewList, usePreviews } from './preview';

/**
 * Fields of the broadcast's details.
 *
 * @param {string[]} tags Existing tags.
 * @return {Array} DataForm fields.
 */
export function detailFields( tags ) {
	return [
		{
			id: 'tags',
			type: 'array',
			label: __( 'Tags', 'flaghoist-outbound' ),
			description: __(
				'Your own words to find broadcasts again. Press Enter after each.',
				'flaghoist-outbound'
			),
			elements: tags.map( ( tag ) => ( { value: tag, label: tag } ) ),
		},
		{
			id: 'language',
			type: 'text',
			label: __( 'Language', 'flaghoist-outbound' ),
			description: __(
				'Its code, for example en, fr or pt-br.',
				'flaghoist-outbound'
			),
			isValid: {
				custom: ( item ) =>
					/^[A-Za-z0-9_-]{0,20}$/.test( item.language || '' )
						? null
						: __(
								'Letters, digits and hyphens only.',
								'flaghoist-outbound'
							),
			},
		},
	];
}

/**
 * The screen.
 *
 * @param {Object}                                       props
 * @param {Object}                                       props.setup  GET /composer.
 * @param {(broadcast: number, variant: number) => void} props.onOpen Opens a broadcast.
 * @param {(s: string, m: string, e: ?Element) => void}  props.notify Says something.
 */
export default function NewBroadcast( { setup, onOpen, notify } ) {
	const [ text, setText ] = useState( '' );
	const [ selected, setSelected ] = useState( [] );
	const [ media, setMedia ] = useState( [] );
	const [ card, setCard ] = useState( null );
	const [ noCard, setNoCard ] = useState( false );
	const [ details, setDetails ] = useState( {
		tags: [],
		language: setup.language || '',
	} );
	const [ busy, setBusy ] = useState( false );
	const fields = useMemo(
		() => detailFields( setup.tags || [] ),
		[ setup.tags ]
	);
	const { first_url: firstUrl, previews } = usePreviews( {
		text,
		account_ids: selected,
	} );

	if ( ! setup.accounts.length ) {
		return (
			<Notice status="warning" isDismissible={ false }>
				{ createInterpolateElement(
					__(
						'There is no account to send to yet. Add one to Flaghoist Log first: <a>Networks and accounts</a>',
						'flaghoist-outbound'
					),
					{
						// eslint-disable-next-line jsx-a11y/anchor-has-content -- the text comes from the sentence.
						a: <a href={ BOOT.wallAccounts } />,
					}
				) }
			</Notice>
		);
	}

	const ready = '' !== text.trim() && selected.length > 0;

	const create = async () => {
		setBusy( true );
		try {
			const answer = await call( '/broadcasts', {
				text,
				account_ids: selected,
				media_ids: media.map( ( item ) => item.id ),
				link_url: cardUrl( card, noCard, firstUrl ),
				tags: details.tags,
				language: details.language,
			} );
			const count = answer.broadcast.variants.length;
			const added = answer.added_contacts || [];
			notify(
				'success',
				sprintf(
					/* translators: %d: number of variants. */
					_n(
						'Broadcast created with %d draft variant. Check it, then schedule it.',
						'Broadcast created with %d draft variants. Check each one, then schedule it.',
						count,
						'flaghoist-outbound'
					),
					count
				),
				<AddedContacts added={ added } />
			);
			onOpen( answer.broadcast.id, answer.variant_id );
		} catch ( failure ) {
			notify( 'error', failure.message );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Card className="flaghoist-outbound-card-panel">
			<CardBody>
				<MentionTextarea
					label={ __( 'Text', 'flaghoist-outbound' ) }
					value={ text }
					onChange={ setText }
					searchArgs={ { account_ids: selected } }
					help={ __(
						'Write once. Type @ and a few letters to mention a contact: on each network it becomes their handle there, or their name where they have none.',
						'flaghoist-outbound'
					) }
				/>
				<AccountPicker
					legend={ __( 'Send to', 'flaghoist-outbound' ) }
					accounts={ setup.accounts }
					projects={ setup.projects }
					selected={ selected }
					onChange={ setSelected }
				/>
				<section
					className="flaghoist-outbound-section"
					aria-label={ __( 'Preview', 'flaghoist-outbound' ) }
				>
					<h2 className="flaghoist-outbound-label">
						{ __( 'Preview', 'flaghoist-outbound' ) }
					</h2>
					<PreviewList
						previews={ previews }
						empty={ __(
							'Tick an account to see how the text looks there.',
							'flaghoist-outbound'
						) }
					/>
				</section>
				<LinkCard
					firstUrl={ firstUrl }
					card={ card }
					noCard={ noCard }
					onCard={ setCard }
					onNoCard={ setNoCard }
					notify={ notify }
				/>
				<Pictures
					media={ media }
					onChange={ setMedia }
					notify={ notify }
				/>
				<p className="flaghoist-outbound-help">
					{ __(
						'Every variant starts with these pictures; each can change them once created.',
						'flaghoist-outbound'
					) }
				</p>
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
						variant="primary"
						onClick={ create }
						disabled={ ! ready || busy }
						accessibleWhenDisabled
						isBusy={ busy }
					>
						{ __( 'Create variants', 'flaghoist-outbound' ) }
					</Button>
				</div>
				{ ! ready ? (
					<p className="flaghoist-outbound-help">
						{ __(
							'Write some text and tick at least one account.',
							'flaghoist-outbound'
						) }
					</p>
				) : null }
			</CardBody>
		</Card>
	);
}
