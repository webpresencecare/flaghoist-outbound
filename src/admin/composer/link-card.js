/**
 * The link card: the card of the first address in the text (title, description, picture), looked up on request
 * (Flaghoist Log fetches it once and keeps it), with a tick box to leave it off this post. A card made for another
 * address than the text's first one is dropped on save.
 */
import { Button, CheckboxControl, Spinner } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

import { call } from './common';

/**
 * The host of an address, without www.
 *
 * @param {string} url Address.
 * @return {string} Host.
 */
function host( url ) {
	try {
		return new URL( url ).hostname.replace( /^www\./, '' );
	} catch {
		return '';
	}
}

/**
 * The field.
 *
 * @param {Object}                         props
 * @param {string}                         props.firstUrl The first address in the text ('' for none).
 * @param {?Object}                        props.card     The card: { url, title, description, image_url }.
 * @param {boolean}                        props.noCard   "Do not attach a link card" ticked.
 * @param {(card: ?Object) => void}        props.onCard   Receives a card.
 * @param {(off: boolean) => void}         props.onNoCard Receives the tick box.
 * @param {(s: string, m: string) => void} props.notify   Says something.
 * @param {boolean}                        props.disabled Read only.
 */
export default function LinkCard( {
	firstUrl,
	card,
	noCard,
	onCard,
	onNoCard,
	notify,
	disabled = false,
} ) {
	const [ busy, setBusy ] = useState( false );
	const stale = card && firstUrl && card.url !== firstUrl;

	const lookUp = () => {
		setBusy( true );
		call( '/link-card', { url: firstUrl } )
			.then( ( answer ) => {
				onCard( answer.link );
				onNoCard( false );
				notify(
					'success',
					__( 'Link card found.', 'flaghoist-outbound' )
				);
			} )
			.catch( () =>
				notify(
					'warning',
					__(
						'No preview could be built for this address. The post still goes out with the link in its text.',
						'flaghoist-outbound'
					)
				)
			)
			.finally( () => setBusy( false ) );
	};

	if ( ! firstUrl && ! card ) {
		return (
			<p className="flaghoist-outbound-help">
				{ __(
					'A link in the text can get a preview card (title, description, picture), shown on the network and on the timeline. On Bluesky it is shown only when the post has no pictures.',
					'flaghoist-outbound'
				) }
			</p>
		);
	}

	return (
		<fieldset className="flaghoist-outbound-link">
			<legend className="flaghoist-outbound-label">
				{ __( 'Link card', 'flaghoist-outbound' ) }
			</legend>
			{ card ? (
				<div
					className={ `flaghoist-outbound-card${
						noCard || stale ? ' is-off' : ''
					}` }
				>
					{ card.image_url ? (
						<img src={ card.image_url } alt="" loading="lazy" />
					) : null }
					<div>
						<strong>{ card.title || card.url }</strong>
						{ card.description ? (
							<span>{ card.description }</span>
						) : null }
						<small>{ host( card.url ) }</small>
					</div>
				</div>
			) : null }
			{ stale ? (
				<p className="flaghoist-outbound-help">
					{ __(
						'This card is for another address than the first one in the text: it is dropped when you save. Look up the new one.',
						'flaghoist-outbound'
					) }
				</p>
			) : null }
			{ firstUrl && ( ! card || stale ) && ! disabled ? (
				<div className="flaghoist-outbound-row">
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ lookUp }
						disabled={ busy }
						accessibleWhenDisabled
						isBusy={ busy }
					>
						{ sprintf(
							/* translators: %s: site name (host). */
							__(
								'Look up a preview of the link to %s',
								'flaghoist-outbound'
							),
							host( firstUrl )
						) }
					</Button>
					{ busy ? <Spinner /> : null }
				</div>
			) : null }
			{ card && ! stale ? (
				<CheckboxControl
					__nextHasNoMarginBottom
					label={ __(
						'Do not attach a link card to this post',
						'flaghoist-outbound'
					) }
					checked={ noCard }
					disabled={ disabled }
					onChange={ onNoCard }
				/>
			) : null }
		</fieldset>
	);
}

/**
 * The address to send as `link_url`: the card's, unless it is left off or made for another address.
 *
 * @param {?Object} card     Card.
 * @param {boolean} noCard   Left off.
 * @param {string}  firstUrl The text's first address.
 * @return {string} Address, '' for no card.
 */
export function cardUrl( card, noCard, firstUrl ) {
	if ( ! card || noCard || ( firstUrl && card.url !== firstUrl ) ) {
		return '';
	}
	return card.url;
}
