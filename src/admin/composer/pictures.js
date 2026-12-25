/**
 * Pictures of a variant, from the Media Library through core's REST routes (`/wp/v2/media`): upload new ones, choose
 * existing ones (search), give each its alt text (saved on the picture), reorder, take off. Networks with a picture
 * limit send only the first ones: the others are marked "Not sent".
 */
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import {
	Button,
	FormFileUpload,
	Modal,
	SearchControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	check,
	chevronDown,
	chevronUp,
	closeSmall,
	Icon,
} from '@wordpress/icons';

import { useDebounced } from './common';

/**
 * A picture from a `/wp/v2/media` answer.
 *
 * @param {Object} item Attachment.
 * @return {Object} { id, url, alt }.
 */
function fromRest( item ) {
	return {
		id: item.id,
		url:
			item.media_details?.sizes?.thumbnail?.source_url ||
			item.source_url ||
			'',
		alt: item.alt_text || '',
	};
}

/**
 * The window that lists the Media Library's pictures.
 *
 * @param {Object}                    props
 * @param {number[]}                  props.chosen  Ids already on the variant.
 * @param {(items: Object[]) => void} props.onPick  Receives the pictures picked.
 * @param {() => void}                props.onClose Closes the window.
 */
function LibraryModal( { chosen, onPick, onClose } ) {
	const [ search, setSearch ] = useState( '' );
	const late = useDebounced( search, 300 );
	const [ items, setItems ] = useState( null );
	const [ picked, setPicked ] = useState( [] );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		const params = new URLSearchParams( {
			media_type: 'image',
			per_page: '40',
			orderby: 'date',
			order: 'desc',
			_fields: 'id,alt_text,source_url,media_details,title',
		} );
		if ( late ) {
			params.set( 'search', late );
		}
		setItems( null );
		apiFetch( { path: '/wp/v2/media?' + params.toString() } )
			.then( ( answer ) => {
				setItems( answer );
				setError( '' );
			} )
			.catch( ( failure ) => {
				setItems( [] );
				setError( failure.message );
			} );
	}, [ late ] );

	const toggle = ( item ) =>
		setPicked( ( current ) =>
			current.some( ( one ) => one.id === item.id )
				? current.filter( ( one ) => one.id !== item.id )
				: [ ...current, fromRest( item ) ]
		);

	return (
		<Modal
			title={ __( 'Choose pictures', 'flaghoist-outbound' ) }
			onRequestClose={ onClose }
			size="large"
			className="flaghoist-outbound-library"
		>
			<SearchControl
				__nextHasNoMarginBottom
				// Its own id (see the contacts' merge search: two copies of the components count ids separately).
				id="flaghoist-outbound-picture-search"
				label={ __( 'Search the pictures', 'flaghoist-outbound' ) }
				value={ search }
				onChange={ setSearch }
			/>
			{ error ? <p role="alert">{ error }</p> : null }
			{ null === items ? <Spinner /> : null }
			{ items && ! items.length && ! error ? (
				<p>{ __( 'No picture found.', 'flaghoist-outbound' ) }</p>
			) : null }
			{ items?.length ? (
				<ul className="flaghoist-outbound-library-grid">
					{ items.map( ( item ) => {
						const on = picked.some( ( one ) => one.id === item.id );
						const already = chosen.includes( item.id );
						const name =
							item.alt_text ||
							item.title?.rendered ||
							sprintf(
								/* translators: %d: attachment id. */
								__( 'Picture %d', 'flaghoist-outbound' ),
								item.id
							);
						return (
							<li key={ item.id }>
								<Button
									className={ `flaghoist-outbound-library-item${
										on ? ' is-picked' : ''
									}` }
									isPressed={ on }
									disabled={ already }
									accessibleWhenDisabled
									label={
										already
											? sprintf(
													/* translators: %s: picture name. */
													__(
														'%s (already on this post)',
														'flaghoist-outbound'
													),
													name
												)
											: name
									}
									showTooltip={ false }
									onClick={ () => toggle( item ) }
								>
									<img
										src={ fromRest( item ).url }
										alt=""
										loading="lazy"
									/>
									{ on ? (
										<span className="flaghoist-outbound-library-check">
											<Icon icon={ check } />
										</span>
									) : null }
								</Button>
							</li>
						);
					} ) }
				</ul>
			) : null }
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
					disabled={ ! picked.length }
					accessibleWhenDisabled
					onClick={ () => {
						onPick( picked );
						onClose();
					} }
				>
					{ picked.length
						? sprintf(
								/* translators: %d: number of pictures. */
								_n(
									'Add %d picture',
									'Add %d pictures',
									picked.length,
									'flaghoist-outbound'
								),
								picked.length
							)
						: __( 'Add pictures', 'flaghoist-outbound' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * The pictures field.
 *
 * @param {Object}                         props
 * @param {Array}                          props.media    [ { id, url, alt } ].
 * @param {(media: Object[]) => void}      props.onChange Receives the pictures.
 * @param {number}                         props.max      Most pictures sent (0: no limit).
 * @param {boolean}                        props.disabled Read only.
 * @param {(s: string, m: string) => void} props.notify   Says something.
 */
export default function Pictures( {
	media,
	onChange,
	max = 0,
	disabled = false,
	notify,
} ) {
	const [ open, setOpen ] = useState( false );
	const [ uploading, setUploading ] = useState( 0 );
	const list = Array.isArray( media ) ? media : [];

	const move = ( from, to ) => {
		const next = [ ...list ];
		const [ item ] = next.splice( from, 1 );
		next.splice( to, 0, item );
		onChange( next );
		speak(
			sprintf(
				/* translators: %d: new position. */
				__( 'Picture moved to position %d.', 'flaghoist-outbound' ),
				to + 1
			)
		);
	};

	const saveAlt = ( item ) => {
		apiFetch( {
			path: `/wp/v2/media/${ item.id }`,
			method: 'POST',
			data: { alt_text: item.alt },
		} ).catch( ( failure ) => notify( 'error', failure.message ) );
	};

	const upload = async ( files ) => {
		const added = [];
		setUploading( files.length );
		for ( const file of files ) {
			const body = new window.FormData();
			body.append( 'file', file, file.name );
			try {
				const item = await apiFetch( {
					path: '/wp/v2/media',
					method: 'POST',
					body,
				} );
				added.push( fromRest( item ) );
			} catch ( failure ) {
				notify(
					'error',
					sprintf(
						/* translators: 1: file name, 2: error message. */
						__(
							'%1$s was not uploaded: %2$s',
							'flaghoist-outbound'
						),
						file.name,
						failure.message
					)
				);
			}
		}
		setUploading( 0 );
		if ( added.length ) {
			onChange( [ ...list, ...added ] );
			speak(
				sprintf(
					/* translators: %d: number of pictures. */
					_n(
						'%d picture uploaded. Give it its alt text.',
						'%d pictures uploaded. Give them their alt text.',
						added.length,
						'flaghoist-outbound'
					),
					added.length
				)
			);
		}
	};

	return (
		<fieldset className="flaghoist-outbound-pictures">
			<legend className="flaghoist-outbound-label">
				{ __( 'Pictures', 'flaghoist-outbound' ) }
			</legend>
			{ max > 0 ? (
				<p className="flaghoist-outbound-help">
					{ sprintf(
						/* translators: %d: most pictures a post can have. */
						_n(
							'This network takes at most %d picture per post: the others are not sent.',
							'This network takes at most %d pictures per post: the others are not sent.',
							max,
							'flaghoist-outbound'
						),
						max
					) }
				</p>
			) : null }
			{ list.map( ( item, index ) => {
				const notSent = max > 0 && index >= max;
				return (
					<div
						key={ item.id }
						className={ `flaghoist-outbound-picture${
							notSent ? ' is-not-sent' : ''
						}` }
					>
						{ item.url ? (
							<img
								src={ item.url }
								alt=""
								width={ 64 }
								height={ 64 }
							/>
						) : (
							<span className="flaghoist-outbound-picture-empty" />
						) }
						<div className="flaghoist-outbound-grow">
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ sprintf(
									/* translators: %d: position of the picture. */
									__(
										'Alt text of picture %d',
										'flaghoist-outbound'
									),
									index + 1
								) }
								help={
									notSent
										? __(
												'Not sent: past this network’s limit.',
												'flaghoist-outbound'
											)
										: undefined
								}
								value={ item.alt }
								disabled={ disabled }
								onChange={ ( alt ) =>
									onChange(
										list.map( ( one ) =>
											one.id === item.id
												? { ...one, alt }
												: one
										)
									)
								}
								onBlur={ () => saveAlt( item ) }
							/>
						</div>
						{ disabled ? null : (
							<div className="flaghoist-outbound-picture-actions">
								<Button
									size="compact"
									icon={ chevronUp }
									label={ sprintf(
										/* translators: %d: position of the picture. */
										__(
											'Move picture %d up',
											'flaghoist-outbound'
										),
										index + 1
									) }
									disabled={ 0 === index }
									accessibleWhenDisabled
									onClick={ () => move( index, index - 1 ) }
								/>
								<Button
									size="compact"
									icon={ chevronDown }
									label={ sprintf(
										/* translators: %d: position of the picture. */
										__(
											'Move picture %d down',
											'flaghoist-outbound'
										),
										index + 1
									) }
									disabled={ index === list.length - 1 }
									accessibleWhenDisabled
									onClick={ () => move( index, index + 1 ) }
								/>
								<Button
									size="compact"
									icon={ closeSmall }
									isDestructive
									label={ sprintf(
										/* translators: %d: position of the picture. */
										__(
											'Take picture %d off (it stays in the Media Library)',
											'flaghoist-outbound'
										),
										index + 1
									) }
									onClick={ () => {
										onChange(
											list.filter(
												( one ) => one.id !== item.id
											)
										);
										speak(
											__(
												'Picture taken off.',
												'flaghoist-outbound'
											)
										);
									} }
								/>
							</div>
						) }
					</div>
				);
			} ) }
			{ disabled ? null : (
				<div className="flaghoist-outbound-row">
					<Button
						__next40pxDefaultSize
						variant="secondary"
						onClick={ () => setOpen( true ) }
					>
						{ __(
							'Choose from the Media Library',
							'flaghoist-outbound'
						) }
					</Button>
					<FormFileUpload
						__next40pxDefaultSize
						variant="secondary"
						accept="image/*"
						multiple
						onChange={ ( event ) =>
							upload( Array.from( event.target.files || [] ) )
						}
					>
						{ __( 'Upload pictures', 'flaghoist-outbound' ) }
					</FormFileUpload>
					{ uploading ? <Spinner /> : null }
				</div>
			) }
			{ open ? (
				<LibraryModal
					chosen={ list.map( ( item ) => item.id ) }
					onPick={ ( items ) => {
						onChange( [ ...list, ...items ] );
						speak(
							sprintf(
								/* translators: %d: number of pictures. */
								_n(
									'%d picture added.',
									'%d pictures added.',
									items.length,
									'flaghoist-outbound'
								),
								items.length
							)
						);
					} }
					onClose={ () => setOpen( false ) }
				/>
			) : null }
		</fieldset>
	);
}
