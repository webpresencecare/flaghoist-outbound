/**
 * Export and import: the whole directory saved as a JSON or CSV file (the file is built by the REST route and saved by
 * the browser), and a file imported in two steps: a check that writes nothing and says what would happen, then the
 * import itself.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Card,
	CardBody,
	CardHeader,
	FormFileUpload,
	Notice,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

import { API, MAX_BYTES } from './common';

/**
 * Saves a text as a file in the browser.
 *
 * @param {string} content  File content.
 * @param {string} type     Media type.
 * @param {string} filename File name.
 */
function download( content, type, filename ) {
	const url = URL.createObjectURL( new Blob( [ content ], { type } ) );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	link.click();
	link.remove();
	setTimeout( () => URL.revokeObjectURL( url ), 1000 );
}

/**
 * Names given as examples, with "and N more".
 *
 * @param {string[]} names Examples.
 * @param {number}   total How many there are.
 * @return {string} Text.
 */
function examples( names, total ) {
	if ( ! names?.length ) {
		return '';
	}
	const list = names.join( ', ' );
	return total > names.length
		? sprintf(
				/* translators: 1: names, 2: how many more. */
				__( '%1$s and %2$d more', 'flaghoist-outbound' ),
				list,
				total - names.length
			)
		: list;
}

/**
 * What an import did, or would do.
 *
 * @param {Object} props
 * @param {Object} props.report The route's answer.
 */
function ImportReport( { report } ) {
	const lines = [
		[ __( 'Contacts in the file', 'flaghoist-outbound' ), report.contacts ],
		[
			__( 'New contacts', 'flaghoist-outbound' ),
			report.created,
			examples( report.examples?.created, report.created ),
		],
		[
			__(
				'Existing contacts that get handles or names',
				'flaghoist-outbound'
			),
			report.updated,
			examples( report.examples?.updated, report.updated ),
		],
		[
			__( 'Existing contacts already complete', 'flaghoist-outbound' ),
			report.unchanged,
		],
		[ __( 'Handles added', 'flaghoist-outbound' ), report.handles ],
		[
			__( 'Names added as alternative names', 'flaghoist-outbound' ),
			report.names,
		],
	];
	if ( report.held ) {
		lines.push( [
			__(
				'Handles that already belong to another contact, left there (merge the two contacts if they are one person)',
				'flaghoist-outbound'
			),
			report.held,
		] );
	}
	if ( report.invalid ) {
		lines.push( [
			__(
				'Entries without a name or a handle, skipped',
				'flaghoist-outbound'
			),
			report.invalid,
		] );
	}
	if ( report.invalid_handles ) {
		lines.push( [
			__( 'Handles too long, skipped', 'flaghoist-outbound' ),
			report.invalid_handles,
		] );
	}
	const unknown = Object.entries( report.unknown || {} );
	return (
		<>
			<ul className="flaghoist-outbound-report">
				{ lines.map( ( [ label, count, names ] ) => (
					<li key={ label }>
						{ sprintf(
							/* translators: 1: what is counted, 2: how many. */
							__( '%1$s: %2$d', 'flaghoist-outbound' ),
							label,
							count
						) }
						{ names && (
							<span className="flaghoist-outbound-help">
								{ ' ' }
								{ sprintf(
									/* translators: %s: names. */
									__( '(%s)', 'flaghoist-outbound' ),
									names
								) }
							</span>
						) }
					</li>
				) ) }
			</ul>
			{ unknown.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: network keys, each with the number of handles skipped. */
						__(
							'Skipped, no network with this key on this site: %s. Add the network in Flaghoist Log (same key), then import again.',
							'flaghoist-outbound'
						),
						unknown
							.map( ( [ key, count ] ) =>
								sprintf(
									/* translators: 1: network key, 2: number of handles. */
									__( '%1$s (%2$d)', 'flaghoist-outbound' ),
									key,
									count
								)
							)
							.join( ', ' )
					) }
				</Notice>
			) }
		</>
	);
}

/**
 * The Export and import card.
 *
 * @param {Object}                                    props
 * @param {(status: string, message: string) => void} props.notify     Says what happened.
 * @param {() => void}                                props.onImported The list changed.
 */
export default function Transfer( { notify, onImported } ) {
	const [ busy, setBusy ] = useState( '' );
	// The file checked: { name, content, report }; after the import: { name, report, done: true }.
	const [ pending, setPending ] = useState( null );

	const exportFile = async ( format ) => {
		setBusy( format );
		try {
			const file = await apiFetch( {
				path: `${ API }/export?format=${ format }`,
			} );
			download( file.content, file.type, file.filename );
			notify(
				'success',
				sprintf(
					/* translators: 1: number of contacts, 2: file name. */
					_n(
						'%1$d contact exported to %2$s.',
						'%1$d contacts exported to %2$s.',
						file.count,
						'flaghoist-outbound'
					),
					file.count,
					file.filename
				)
			);
		} catch ( error ) {
			notify( 'error', error.message );
		}
		setBusy( '' );
	};

	const check = async ( file ) => {
		if ( ! file ) {
			return;
		}
		if ( ! /\.(json|csv)$/i.test( file.name ) ) {
			notify(
				'error',
				__(
					'Choose a JSON or CSV file made by the export.',
					'flaghoist-outbound'
				)
			);
			return;
		}
		if ( file.size > MAX_BYTES ) {
			notify(
				'error',
				__(
					'This file is too large for a contacts export (more than 20 MB).',
					'flaghoist-outbound'
				)
			);
			return;
		}
		setBusy( 'check' );
		setPending( null );
		try {
			const content = await file.text();
			const report = await apiFetch( {
				path: `${ API }/import`,
				method: 'POST',
				data: { content, dry_run: true },
			} );
			setPending( { name: file.name, content, report } );
			notify(
				'info',
				sprintf(
					/* translators: %s: file name. */
					__(
						'“%s” checked: nothing was written yet. See below what importing it would do.',
						'flaghoist-outbound'
					),
					file.name
				)
			);
		} catch ( error ) {
			notify( 'error', error.message );
		}
		setBusy( '' );
	};

	const run = async () => {
		setBusy( 'import' );
		try {
			const report = await apiFetch( {
				path: `${ API }/import`,
				method: 'POST',
				data: { content: pending.content, dry_run: false },
			} );
			setPending( { name: pending.name, report, done: true } );
			notify(
				'success',
				sprintf(
					/* translators: 1: file name, 2: new contacts, 3: existing contacts completed. */
					__(
						'“%1$s” imported. New contacts: %2$d. Existing contacts completed: %3$d.',
						'flaghoist-outbound'
					),
					pending.name,
					report.created,
					report.updated
				)
			);
			onImported();
		} catch ( error ) {
			notify( 'error', error.message );
		}
		setBusy( '' );
	};

	return (
		<Card className="flaghoist-outbound-card">
			<CardHeader>
				<h2 className="flaghoist-outbound-card-title">
					{ __( 'Export and import', 'flaghoist-outbound' ) }
				</h2>
			</CardHeader>
			<CardBody>
				<p>
					{ __(
						'The file holds other people’s names and handles: keep it private, and delete it when you no longer need it.',
						'flaghoist-outbound'
					) }
				</p>
				<div className="flaghoist-outbound-row">
					<Button
						__next40pxDefaultSize
						variant="secondary"
						isBusy={ 'json' === busy }
						disabled={ !! busy }
						accessibleWhenDisabled
						onClick={ () => exportFile( 'json' ) }
					>
						{ __(
							'Export all contacts (JSON)',
							'flaghoist-outbound'
						) }
					</Button>
					<Button
						__next40pxDefaultSize
						variant="secondary"
						isBusy={ 'csv' === busy }
						disabled={ !! busy }
						accessibleWhenDisabled
						onClick={ () => exportFile( 'csv' ) }
					>
						{ __(
							'Export all contacts (CSV)',
							'flaghoist-outbound'
						) }
					</Button>
				</div>
				<p className="flaghoist-outbound-help">
					{ __(
						'JSON: the complete directory, as a backup or to move it to another site. CSV: one row per handle (contact, name, alternative_names, network, handle, profile_url), for a spreadsheet; rows with the same “contact” number are one person. Networks are written by their key, so the site you import into needs networks with the same keys.',
						'flaghoist-outbound'
					) }
				</p>
			</CardBody>
			<CardBody>
				<h3 className="flaghoist-outbound-subtitle">
					{ __( 'Import a file', 'flaghoist-outbound' ) }
				</h3>
				<p className="flaghoist-outbound-help">
					{ __(
						'An import only adds. A contact that already has one of the file’s handles (same network, any case) gets the handles and names it lacks; a contact without any handle is matched by its exact name, if only one contact has it; everything else becomes a new contact. Nothing is renamed, removed or merged. The file is checked first: nothing is written until you confirm.',
						'flaghoist-outbound'
					) }
				</p>
				<FormFileUpload
					__next40pxDefaultSize
					variant="secondary"
					accept=".json,.csv,application/json,text/csv"
					isBusy={ 'check' === busy }
					disabled={ !! busy }
					onChange={ ( event ) => {
						const file = event.currentTarget.files?.[ 0 ];
						// Choosing the same file again must check it again.
						event.currentTarget.value = '';
						check( file );
					} }
				>
					{ __(
						'Choose a file to check (JSON or CSV)',
						'flaghoist-outbound'
					) }
				</FormFileUpload>
				{ pending && (
					<div
						className="flaghoist-outbound-import"
						aria-live="polite"
					>
						<h3 className="flaghoist-outbound-subtitle">
							{ pending.done
								? sprintf(
										/* translators: %s: file name. */
										__(
											'Imported: “%s”',
											'flaghoist-outbound'
										),
										pending.name
									)
								: sprintf(
										/* translators: %s: file name. */
										__(
											'Check of “%s”: importing it would do this',
											'flaghoist-outbound'
										),
										pending.name
									) }
						</h3>
						<ImportReport report={ pending.report } />
						{ ! pending.done && (
							<div className="flaghoist-outbound-buttons">
								<Button
									__next40pxDefaultSize
									variant="tertiary"
									onClick={ () => setPending( null ) }
									disabled={ 'import' === busy }
									accessibleWhenDisabled
								>
									{ __( 'Cancel', 'flaghoist-outbound' ) }
								</Button>
								<Button
									__next40pxDefaultSize
									variant="primary"
									isBusy={ 'import' === busy }
									disabled={
										!! busy ||
										! (
											pending.report.created +
											pending.report.updated
										)
									}
									accessibleWhenDisabled
									onClick={ run }
								>
									{ __( 'Import', 'flaghoist-outbound' ) }
								</Button>
							</div>
						) }
					</div>
				) }
			</CardBody>
		</Card>
	);
}
