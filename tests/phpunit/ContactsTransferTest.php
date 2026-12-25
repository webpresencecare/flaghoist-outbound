<?php
/**
 * Contacts export and import: the JSON and CSV files, the guard against spreadsheet formulas, reading files back, and the
 * import rules (only adds; matched by handle on the same network, or by a unique name for a contact without handles).
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Contacts;
use Flaghoist\Outbound\Contacts_Transfer;

/**
 * @covers \Flaghoist\Outbound\Contacts_Transfer
 */
class ContactsTransferTest extends Outbound_TestCase {

	/**
	 * A file record.
	 *
	 * @param string                           $name    Name.
	 * @param array<int, array{string, string}> $handles Pairs of network key and handle.
	 * @param string[]                         $aliases Alternative names.
	 * @return array<string, mixed>
	 */
	private function record( string $name, array $handles = array(), array $aliases = array() ): array {
		return array(
			'name'            => $name,
			'aliases'         => $aliases,
			'handles'         => array_map(
				static fn( array $pair ): array => array(
					'network'     => $pair[0],
					'handle'      => $pair[1],
					'profile_url' => '',
				),
				$handles
			),
			'added_from_text' => '',
		);
	}

	/**
	 * The exported record of a contact.
	 *
	 * @param int $id Contact id.
	 * @return array<string, mixed>
	 */
	private function exported( int $id ): array {
		foreach ( Contacts_Transfer::records() as $record ) {
			if ( $id === $record['id'] ) {
				return $record;
			}
		}
		$this->fail( 'Contact not exported.' );
	}

	public function test_records_hold_names_handles_by_network_key_and_the_text_mark(): void {
		$fedi = $this->network();
		$bsky = $this->bluesky();
		$id   = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ), array( $bsky, 'jane.bsky.social' ) ), array( 'Janie', 'J. Doe' ) );
		Contacts::add_handle( $id, $fedi, 'other@example.social', 'https://example.social/users/other' );
		update_post_meta( $id, Contacts::META_FROM_TEXT, '2026-11-12 10:00:00' );

		$record = $this->exported( $id );

		$this->assertSame( 'Jane Doe', $record['name'] );
		$this->assertSame( array( 'Janie', 'J. Doe' ), $record['aliases'] );
		$this->assertSame( '2026-11-12 10:00:00', $record['added_from_text'] );
		$this->assertSame(
			array(
				array(
					'network'     => 'bluesky',
					'handle'      => 'jane.bsky.social',
					'profile_url' => '',
				),
				array(
					'network'     => 'fedi',
					'handle'      => 'jane@example.social',
					'profile_url' => '',
				),
				array(
					'network'     => 'fedi',
					'handle'      => 'other@example.social',
					'profile_url' => 'https://example.social/users/other',
				),
			),
			$record['handles']
		);
	}

	public function test_the_json_file_names_its_format_and_networks(): void {
		$this->network();
		$id   = $this->contact( 'Jane Doe' );
		$data = json_decode( Contacts_Transfer::to_json( Contacts_Transfer::records() ), true );
		$this->assertSame( 'flaghoist-outbound-contacts', $data['format'] );
		$this->assertSame( 1, $data['version'] );
		$this->assertSame( home_url( '/' ), $data['source'] );
		$this->assertSame( 'Fediverse', $data['networks']['fedi'] );
		$this->assertContains( $id, array_column( $data['contacts'], 'id' ) );
		$this->assertNotFalse( strtotime( $data['exported_gmt'] ) );
	}

	public function test_the_csv_file_has_one_row_per_handle_and_no_formulas(): void {
		$records = array(
			array(
				'id'              => 7,
				'name'            => '=HYPERLINK("https://evil.example")',
				'aliases'         => array( '+1 Fan', '@home' ),
				'handles'         => array(
					array(
						'network'     => 'fedi',
						'handle'      => '-dash@example.social',
						'profile_url' => '',
					),
					array(
						'network'     => 'fedi',
						'handle'      => 'second@example.social',
						'profile_url' => '',
					),
				),
				'added_from_text' => '',
			),
			array(
				'id'              => 8,
				'name'            => 'No Handle',
				'aliases'         => array(),
				'handles'         => array(),
				'added_from_text' => '',
			),
		);
		$csv     = Contacts_Transfer::to_csv( $records );

		$this->assertStringStartsWith( "\xEF\xBB\xBF", $csv, 'A byte order mark, for spreadsheets.' );
		$lines = array_values( array_filter( explode( "\n", substr( $csv, 3 ) ) ) );
		$this->assertCount( 4, $lines );
		$this->assertSame( 'contact,name,alternative_names,network,handle,profile_url', $lines[0] );
		$rows = array_map( static fn( string $line ): array => str_getcsv( $line, ',', '"', '' ), $lines );
		$this->assertSame( array( '7', '\'=HYPERLINK("https://evil.example")', '\'+1 Fan, @home', 'fedi', '\'-dash@example.social', '' ), $rows[1] );
		$this->assertSame( 'second@example.social', $rows[2][4] );
		$this->assertSame( array( '8', 'No Handle', '', '', '', '' ), $rows[3] );
	}

	public function test_the_formula_guard_goes_both_ways(): void {
		foreach ( array( '=1+1', '+1', '-1', '@a', "\tx", "\rx" ) as $value ) {
			$this->assertSame( "'" . $value, Contacts_Transfer::guard_cell( $value ) );
			$this->assertSame( $value, Contacts_Transfer::unguard_cell( Contacts_Transfer::guard_cell( $value ) ) );
		}
		$this->assertSame( 'Jane', Contacts_Transfer::guard_cell( 'Jane' ) );
		$this->assertSame( '', Contacts_Transfer::guard_cell( '' ) );
		$this->assertSame( "'Quoted", Contacts_Transfer::unguard_cell( "'Quoted" ), 'Only the guard is removed.' );
	}

	public function test_a_csv_file_is_read_back_with_either_separator(): void {
		$csv     = "\xEF\xBB\xBFcontact;name;alternative_names;network;handle;profile_url\n"
			. "1;Jane Doe;Janie, J. Doe;fedi;jane@example.social;\n"
			. "1;Jane Doe;;bluesky;jane.bsky.social;\n"
			. "\n"
			. "2;'=Odd Name;;fedi;'-odd@example.social;https://example.social/@odd\n";
		$records = Contacts_Transfer::parse( $csv );

		$this->assertIsArray( $records );
		$this->assertCount( 2, $records );
		$this->assertSame( 'Jane Doe', $records[0]['name'] );
		$this->assertSame( array( 'Janie', 'J. Doe' ), $records[0]['aliases'] );
		$this->assertSame( array( 'jane@example.social', 'jane.bsky.social' ), array_column( $records[0]['handles'], 'handle' ) );
		$this->assertSame( '=Odd Name', $records[1]['name'] );
		$this->assertSame( '-odd@example.social', $records[1]['handles'][0]['handle'] );
		$this->assertSame( 'https://example.social/@odd', $records[1]['handles'][0]['profile_url'] );
	}

	public function test_csv_rows_without_a_contact_column_group_by_name(): void {
		$records = Contacts_Transfer::parse( "Name,Network,Handle\nJane Doe,fedi,jane@example.social\njane doe,bluesky,jane.bsky.social\nJohn Roe,fedi,john@example.social\n" );
		$this->assertIsArray( $records );
		$this->assertSame( array( 'Jane Doe', 'John Roe' ), array_column( $records, 'name' ) );
		$this->assertCount( 2, $records[0]['handles'] );
	}

	public function test_files_that_are_no_contacts_export_are_refused(): void {
		$this->assertWPError( Contacts_Transfer::parse( '' ) );
		$this->assertWPError( Contacts_Transfer::parse( "\xEF\xBB\xBF  \n" ) );
		$this->assertWPError( Contacts_Transfer::parse( "name,email\nJane,jane@example.com\n" ), 'No network and handle columns.' );
		$this->assertWPError( Contacts_Transfer::parse( '{"format":"another-contacts","version":1,"contacts":[]}' ) );
		$this->assertWPError( Contacts_Transfer::parse( '{"format":"flaghoist-outbound-contacts","version":2,"contacts":[]}' ), 'A newer version.' );
		$this->assertWPError( Contacts_Transfer::parse( '{"format":"flaghoist-outbound-contacts","version":1}' ), 'No contacts list.' );
		$this->assertWPError( Contacts_Transfer::parse( '{"format": broken' ) );
		$this->assertWPError( Contacts_Transfer::parse( "\x89PNG\r\n\x1a\n\0\0\0" ), 'Not text.' );
		$this->assertWPError( Contacts_Transfer::parse( "name,network,handle\n\xC3\x28,fedi,x\n" ), 'Not UTF-8.' );
		$too_large = Contacts_Transfer::parse( str_repeat( 'a', Contacts_Transfer::MAX_BYTES + 1 ) );
		$this->assertWPError( $too_large );
		$this->assertSame( 'flaghoist_outbound_import_size', $too_large->get_error_code() );
	}

	public function test_a_json_file_is_read_back_leniently(): void {
		$records = Contacts_Transfer::parse(
			(string) wp_json_encode(
				array(
					'format'   => 'flaghoist-outbound-contacts',
					'version'  => 1,
					'contacts' => array(
						array(
							'name'    => 'Jane Doe',
							'aliases' => 'Janie, J. Doe',
							'handles' => array(
								array(
									'network' => 'fedi',
									'handle'  => 'jane@example.social',
								),
								'not a handle',
							),
						),
						'not a contact',
						array(
							'name'    => array( 'not', 'a', 'name' ),
							'aliases' => array( 'Kept', array( 'dropped' ), '' ),
						),
					),
				)
			)
		);
		$this->assertIsArray( $records );
		$this->assertCount( 2, $records );
		$this->assertSame( array( 'Janie', 'J. Doe' ), $records[0]['aliases'] );
		$this->assertSame( '', $records[0]['handles'][0]['profile_url'] );
		$this->assertCount( 1, $records[0]['handles'] );
		$this->assertSame( '', $records[1]['name'] );
		$this->assertSame( array( 'Kept' ), $records[1]['aliases'] );
	}

	public function test_import_completes_a_contact_found_by_handle_on_the_same_network(): void {
		$fedi = $this->network();
		$bsky = $this->bluesky();
		$id   = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ), array( 'Janie' ) );
		$file = array( $this->record( 'Jane D.', array( array( 'fedi', 'JANE@example.social' ), array( 'bluesky', 'jane.bsky.social' ) ), array( 'janie', 'J. D.' ) ) );

		$check = Contacts_Transfer::import( $file, true );
		$this->assertSame( 1, $check['updated'] );
		$this->assertSame( 0, $check['created'] );
		$this->assertSame( 1, $check['handles'] );
		$this->assertSame( 2, $check['names'] );
		$this->assertSame( array( 'Jane Doe' ), $check['examples']['updated'] );
		$this->assertCount( 1, Contacts::handles( $id ), 'A check writes nothing.' );
		$this->assertSame( array( 'Janie' ), Contacts::aliases( $id ) );

		$done = Contacts_Transfer::import( $file, false );
		unset( $check['created_ids'], $done['created_ids'] );
		$this->assertSame( $check, $done, 'The check says what the import does.' );
		$this->assertSame( 'Jane Doe', Contacts::name( $id ), 'Nothing is renamed.' );
		$this->assertSame( array( 'Janie', 'Jane D.', 'J. D.' ), Contacts::aliases( $id ) );
		$this->assertSame( $id, Contacts::find_by_handle( $bsky, 'jane.bsky.social' ) );

		$again = Contacts_Transfer::import( $file, false );
		$this->assertSame( 1, $again['unchanged'] );
		$this->assertSame( 0, $again['handles'] + $again['names'] );
	}

	public function test_import_matches_a_contact_without_handles_by_a_unique_name_only(): void {
		$fedi   = $this->network();
		$single = $this->contact( 'Jösé  Pérez' );
		$this->contact( 'Twin Name' );
		$this->contact( 'Twin Name' );
		$report = Contacts_Transfer::import(
			array(
				$this->record( 'jose perez', array(), array( 'Pepe' ) ),
				$this->record( 'Twin Name' ),
				$this->record( 'jose perez', array( array( 'fedi', 'jose@example.social' ) ) ),
			),
			false
		);
		$this->assertSame( 1, $report['updated'], 'Accents, case and spaces ignored.' );
		$this->assertSame( 2, $report['created'], 'Two people with that name; a record with handles never matches by name.' );
		$this->assertSame( array( 'Pepe' ), Contacts::aliases( $single ), 'The name it already has is not added again.' );
		$this->assertNotSame( $single, Contacts::find_by_handle( $fedi, 'jose@example.social' ) );
	}

	public function test_import_leaves_handles_held_by_another_contact_and_skips_unknown_networks(): void {
		$fedi   = $this->network();
		$jane   = $this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ) );
		$john   = $this->contact( 'John Roe', array( array( $fedi, 'john@example.social' ) ) );
		$report = Contacts_Transfer::import(
			array(
				$this->record( 'Jane Doe', array( array( 'fedi', 'jane@example.social' ), array( 'fedi', 'john@example.social' ), array( 'nowhere', 'jane' ), array( 'nowhere', 'jane2' ), array( '', 'x' ) ) ),
				$this->record( '', array() ),
				$this->record( '', array( array( 'fedi', str_repeat( 'x', 256 ) ) ) ),
			),
			false
		);
		$this->assertSame( 1, $report['held'] );
		$this->assertSame(
			array(
				'nowhere' => 2,
				'?'       => 1,
			),
			$report['unknown']
		);
		$this->assertSame( 2, $report['invalid'], 'No name and no (usable) handle.' );
		$this->assertSame( 1, $report['invalid_handles'] );
		$this->assertSame( $john, Contacts::find_by_handle( $fedi, 'john@example.social' ), 'Left with its contact.' );
		$this->assertCount( 1, Contacts::handles( $jane ) );
	}

	public function test_import_counts_only_the_handles_it_saved(): void {
		$fedi   = $this->network();
		$record = $this->record( 'Long Profile', array( array( 'fedi', 'long@example.social' ), array( 'fedi', 'short@example.social' ) ) );

		$record['handles'][0]['profile_url'] = 'https://example.social/' . str_repeat( 'a', 2100 );

		$report = Contacts_Transfer::import( array( $record ), false );
		$this->assertSame( 1, $report['invalid_handles'], 'Longer than the column: refused, never reported as added.' );
		$this->assertSame( 1, $report['handles'] );
		$this->assertSame( array( 'short@example.social' ), array_column( Contacts::handles( (int) $report['created_ids'][0] ), 'handle' ) );
		$this->assertSame( 0, Contacts::find_by_handle( $fedi, 'long@example.social' ) );
	}

	public function test_a_name_with_signs_comes_back_as_it_was(): void {
		$this->user();
		$report = Contacts_Transfer::import( array( $this->record( 'Tom <Jr> & Co' ) ), false );
		$id     = (int) $report['created_ids'][0];
		$this->assertSame( 'Tom <Jr> & Co', Contacts::name( $id ) );
		$this->assertSame( 'Tom <Jr> & Co', $this->exported( $id )['name'] );
		$this->assertSame( 1, Contacts_Transfer::import( array( $this->record( 'tom <jr> & co' ) ), true )['unchanged'], 'Matched by its name again.' );
	}

	public function test_records_of_one_file_find_each_other_in_a_check_too(): void {
		$fedi = $this->network();
		$file = array(
			$this->record( 'Qwx New Person', array( array( 'fedi', 'new@example.social' ) ) ),
			$this->record( 'Qwx N. Person', array( array( 'fedi', 'new@example.social' ), array( 'fedi', 'new2@example.social' ) ) ),
			$this->record( '', array( array( 'fedi', 'nameless@example.social' ) ) ),
		);

		$check = Contacts_Transfer::import( $file, true );
		$done  = Contacts_Transfer::import( $file, false );

		$this->assertSame( 2, $check['created'] );
		$this->assertSame( 1, $check['updated'] );
		$this->assertCount( 2, $done['created_ids'] );
		unset( $check['created_ids'], $done['created_ids'] );
		$this->assertSame( $check, $done );
		$person = Contacts::find_by_handle( $fedi, 'new2@example.social' );
		$this->assertSame( 'Qwx New Person', Contacts::name( $person ) );
		$this->assertSame( array( 'Qwx N. Person' ), Contacts::aliases( $person ) );
		$this->assertSame( 'nameless@example.social', Contacts::name( Contacts::find_by_handle( $fedi, 'nameless@example.social' ) ), 'No name: the handle.' );
	}

	public function test_an_export_imported_again_changes_nothing_and_keeps_the_text_mark(): void {
		$fedi = $this->network();
		$this->contact( 'Jane Doe', array( array( $fedi, 'jane@example.social' ) ), array( 'Janie' ) );
		$this->contact( 'No Handle' );
		$records = Contacts_Transfer::parse( Contacts_Transfer::to_json( Contacts_Transfer::records() ) );
		$this->assertIsArray( $records );

		$report = Contacts_Transfer::import( $records, false );
		$this->assertSame( 0, $report['created'] );
		$this->assertSame( count( $records ), $report['unchanged'] );

		$csv = Contacts_Transfer::parse( Contacts_Transfer::to_csv( Contacts_Transfer::records() ) );
		$this->assertIsArray( $csv );
		$this->assertSame( count( $records ), Contacts_Transfer::import( $csv, true )['unchanged'] );

		$typed = $this->record( 'Typed Person', array( array( 'fedi', 'typed@example.social' ) ) );

		$typed['added_from_text'] = '2026-11-12T10:00:00+00:00';
		Contacts_Transfer::import( array( $typed ), false );
		$this->assertSame( '2026-11-12 10:00:00', get_post_meta( Contacts::find_by_handle( $fedi, 'typed@example.social' ), Contacts::META_FROM_TEXT, true ) );
	}

	public function test_the_file_name_names_the_site_and_the_day(): void {
		$this->assertMatchesRegularExpression( '/^contacts-[a-z0-9-]+-\d{4}-\d{2}-\d{2}\.csv$/', Contacts_Transfer::filename( 'csv' ) );
		$this->assertStringEndsWith( '.json', Contacts_Transfer::filename( 'json' ) );
	}
}
