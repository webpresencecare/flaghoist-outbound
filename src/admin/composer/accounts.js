/**
 * Accounts to tick, grouped by project. Retired accounts are never offered (the server leaves them out).
 */
import { CheckboxControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

import { byProject } from './common';

/**
 * How an account is sent, for its line.
 *
 * @param {Object} account Account.
 * @return {string} Help.
 */
function accountHelp( account ) {
	const how = account.automated
		? __( 'automated', 'flaghoist-outbound' )
		: __( 'by hand (reminder)', 'flaghoist-outbound' );
	if ( account.style?.video_url ) {
		return sprintf(
			/* translators: %s: automated or by hand. */
			__(
				'%s; video: add its address on its own variant',
				'flaghoist-outbound'
			),
			how
		);
	}
	return how;
}

/**
 * The picker.
 *
 * @param {Object}                  props
 * @param {Array}                   props.accounts Accounts (Rest_Composer::account_data()).
 * @param {Array}                   props.projects Projects.
 * @param {number[]}                props.selected Ticked ids.
 * @param {(ids: number[]) => void} props.onChange Receives the ticked ids.
 * @param {string}                  props.legend   Legend.
 */
export default function AccountPicker( {
	accounts,
	projects,
	selected,
	onChange,
	legend,
} ) {
	const groups = byProject( accounts, projects );
	const toggle = ( id, on ) =>
		onChange(
			on ? [ ...selected, id ] : selected.filter( ( one ) => one !== id )
		);
	return (
		<fieldset className="flaghoist-outbound-accounts">
			<legend className="flaghoist-outbound-label">{ legend }</legend>
			{ groups.map( ( group ) => (
				<fieldset
					key={ group.id }
					className="flaghoist-outbound-project"
				>
					<legend>{ group.name }</legend>
					{ group.accounts.map( ( account ) => (
						<CheckboxControl
							__nextHasNoMarginBottom
							key={ account.id }
							label={ account.title }
							help={ accountHelp( account ) }
							checked={ selected.includes( account.id ) }
							onChange={ ( on ) => toggle( account.id, on ) }
						/>
					) ) }
				</fieldset>
			) ) }
		</fieldset>
	);
}
