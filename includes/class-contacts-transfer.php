<?php
/**
 * Contacts export and import: the whole directory as a JSON file (complete, for a backup or a move to another site) or a
 * CSV file (one row per handle, for a spreadsheet), and the import of either.
 *
 * Networks travel by their key (`bluesky`, `fediverse`...), never by id: ids differ from one site to another. An import
 * only ever adds: a contact that already holds one of the imported handles gets the missing handles and names (as
 * alternative names); nothing is renamed, removed or merged. People with the same name are not taken for one another
 * unless the imported contact has no handle at all (then the one existing contact with exactly that name is used).
 *
 * The files hold real people's names and handles: they are built for the person who asked and never stored.
 *
 * @package Flaghoist\Outbound
 */

declare( strict_types=1 );

namespace Flaghoist\Outbound;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds export files and imports them.
 *
 * @phpstan-type FileHandle array{network: string, handle: string, profile_url: string}
 * @phpstan-type FileRecord array{name: string, aliases: array<int, string>, handles: array<int, FileHandle>, added_from_text: string}
 * @phpstan-type ExportRecord array{id: int, name: string, aliases: array<int, string>, handles: array<int, FileHandle>, added_from_text: string}
 * @phpstan-type Report array{contacts: int, created: int, updated: int, unchanged: int, handles: int, names: int, held: int, unknown: array<string, int>, invalid: int, invalid_handles: int, examples: array{created: array<int, string>, updated: array<int, string>}, created_ids: array<int, int>}
 */
final class Contacts_Transfer {

	/** The JSON file's format name. */
	public const FORMAT = 'flaghoist-outbound-contacts';

	/** The JSON file's format version (a file of a newer version is refused). */
	public const VERSION = 1;

	/** The CSV file's columns, in order. */
	public const CSV_COLUMNS = array( 'contact', 'name', 'alternative_names', 'network', 'handle', 'profile_url' );

	/** Largest file accepted, in bytes (20 MB: a few thousand contacts make about 1 MB). */
	public const MAX_BYTES = 20971520;

	/** First characters a spreadsheet may run as a formula: such a CSV cell gets a leading apostrophe. */
	public const FORMULA_STARTS = array( '=', '+', '-', '@', "\t", "\r" );

	/** Longest handle the table holds. */
	private const HANDLE_MAX = 255;

	/** Longest profile address (the handles table's column). */
	private const PROFILE_URL_MAX = 2048;

	/** Names listed in an import report, per kind (the counts cover the rest). */
	public const EXAMPLES = 20;

	// Export.

	/**
	 * Every contact with its names and handles, sorted by name.
	 *
	 * @return array<int, ExportRecord>
	 */
	public static function records(): array {
		global $wpdb;
		$table = Schema::handles_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core tables and the plugin's own; values prepared.
		$posts   = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish' ORDER BY post_title ASC, ID ASC", Contacts::TYPE ), ARRAY_A );
		$meta    = $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = %s WHERE m.meta_key IN ( %s, %s )", Contacts::TYPE, Contacts::META_ALIASES, Contacts::META_FROM_TEXT ), ARRAY_A );
		$handles = $wpdb->get_results( "SELECT contact_id, network_id, handle, profile_url FROM {$table} ORDER BY id ASC", ARRAY_A );
		// phpcs:enable

		$keys = array();
		foreach ( Log::networks() as $network ) {
			$keys[ (int) $network['id'] ] = (string) $network['network_key'];
		}
		$records = array();
		foreach ( is_array( $posts ) ? $posts : array() as $post ) {
			$records[ (int) $post['ID'] ] = array(
				'id'              => (int) $post['ID'],
				'name'            => Contacts::stored_name( (string) $post['post_title'] ),
				'aliases'         => array(),
				'handles'         => array(),
				'added_from_text' => '',
			);
		}
		foreach ( is_array( $meta ) ? $meta : array() as $row ) {
			$id = (int) $row['post_id'];
			if ( ! isset( $records[ $id ] ) ) {
				continue;
			}
			if ( Contacts::META_ALIASES === $row['meta_key'] ) {
				$records[ $id ]['aliases'] = Contacts::split_aliases( (string) $row['meta_value'] );
			} else {
				$records[ $id ]['added_from_text'] = (string) $row['meta_value'];
			}
		}
		foreach ( is_array( $handles ) ? $handles : array() as $row ) {
			$id = (int) $row['contact_id'];
			if ( isset( $records[ $id ], $keys[ (int) $row['network_id'] ] ) ) {
				$records[ $id ]['handles'][] = array(
					'network'     => $keys[ (int) $row['network_id'] ],
					'handle'      => (string) $row['handle'],
					'profile_url' => (string) $row['profile_url'],
				);
			}
		}
		foreach ( $records as $id => $record ) {
			// Networks by key, then oldest first (the order kept above).
			usort( $records[ $id ]['handles'], static fn( array $a, array $b ): int => strcmp( $a['network'], $b['network'] ) );
		}
		return array_values( $records );
	}

	/**
	 * The JSON export file.
	 *
	 * @param array<int, ExportRecord> $records From records().
	 * @return string
	 */
	public static function to_json( array $records ): string {
		$networks = array();
		foreach ( Log::networks() as $network ) {
			$networks[ (string) $network['network_key'] ] = (string) $network['label'];
		}
		return (string) wp_json_encode(
			array(
				'format'       => self::FORMAT,
				'version'      => self::VERSION,
				'exported_gmt' => gmdate( 'c' ),
				'source'       => home_url( '/' ),
				'networks'     => $networks,
				'contacts'     => $records,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * The CSV export file: one row per handle (a contact without a handle has one row with the network and handle empty),
	 * rows of one contact sharing its `contact` number. UTF-8 with a byte order mark, so spreadsheet programs read accents.
	 *
	 * @param array<int, ExportRecord> $records From records().
	 * @return string
	 */
	public static function to_csv( array $records ): string {
		$out = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory buffer.
		if ( false === $out ) {
			return '';
		}
		fputcsv( $out, self::CSV_COLUMNS, ',', '"', '' );
		foreach ( $records as $record ) {
			$rows = $record['handles'] ? $record['handles'] : array(
				array(
					'network'     => '',
					'handle'      => '',
					'profile_url' => '',
				),
			);
			foreach ( $rows as $handle ) {
				$cells = array( (string) $record['id'], $record['name'], implode( ', ', $record['aliases'] ), $handle['network'], $handle['handle'], $handle['profile_url'] );
				fputcsv( $out, array_map( array( __CLASS__, 'guard_cell' ), $cells ), ',', '"', '' );
			}
		}
		rewind( $out );
		$csv = (string) stream_get_contents( $out );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the buffer opened above.
		return "\xEF\xBB\xBF" . $csv;
	}

	/**
	 * The export file's name: the site and the day.
	 *
	 * @param string $format json or csv.
	 * @return string
	 */
	public static function filename( string $format ): string {
		$site = (string) wp_parse_url( home_url(), PHP_URL_HOST ) . '-' . trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		return 'contacts-' . sanitize_title( $site ) . '-' . wp_date( 'Y-m-d' ) . '.' . ( 'csv' === $format ? 'csv' : 'json' );
	}

	/**
	 * A CSV cell a spreadsheet will not run as a formula: one starting with = + - @, a tab or a return gets an apostrophe
	 * before it (removed again on import).
	 *
	 * @param string $value Cell.
	 * @return string
	 */
	public static function guard_cell( string $value ): string {
		return '' !== $value && in_array( $value[0], self::FORMULA_STARTS, true ) ? "'" . $value : $value;
	}

	/**
	 * A CSV cell with the export's apostrophe removed.
	 *
	 * @param string $value Cell.
	 * @return string
	 */
	public static function unguard_cell( string $value ): string {
		return strlen( $value ) > 1 && "'" === $value[0] && in_array( $value[1], self::FORMULA_STARTS, true ) ? substr( $value, 1 ) : $value;
	}

	// Import.

	/**
	 * Reads an export file (JSON or CSV, told apart by its content) into records.
	 *
	 * @param string $content File content.
	 * @return array<int, FileRecord>|WP_Error
	 */
	public static function parse( string $content ) {
		if ( strlen( $content ) > self::MAX_BYTES ) {
			return new WP_Error( 'flaghoist_outbound_import_size', __( 'This file is too large for a contacts export (more than 20 MB).', 'flaghoist-outbound' ), array( 'status' => 413 ) );
		}
		if ( str_starts_with( $content, "\xEF\xBB\xBF" ) ) {
			$content = substr( $content, 3 );
		}
		if ( '' === trim( $content ) ) {
			return new WP_Error( 'flaghoist_outbound_import', __( 'The file is empty.', 'flaghoist-outbound' ) );
		}
		if ( ! mb_check_encoding( $content, 'UTF-8' ) || str_contains( $content, "\0" ) ) {
			return new WP_Error( 'flaghoist_outbound_import', __( 'This is not a JSON or CSV file: choose a file made by the export (UTF-8 text).', 'flaghoist-outbound' ) );
		}
		$start = ltrim( $content );
		if ( str_starts_with( $start, '{' ) || str_starts_with( $start, '[' ) ) {
			return self::parse_json( $content );
		}
		return self::parse_csv( $content );
	}

	/**
	 * Reads the JSON file.
	 *
	 * @param string $content File content.
	 * @return array<int, FileRecord>|WP_Error
	 */
	private static function parse_json( string $content ) {
		$data = json_decode( $content, true );
		if ( ! is_array( $data ) || self::FORMAT !== ( $data['format'] ?? '' ) || ! isset( $data['contacts'] ) || ! is_array( $data['contacts'] ) ) {
			return new WP_Error( 'flaghoist_outbound_import', __( 'This JSON file is not a Flaghoist Outbound contacts export.', 'flaghoist-outbound' ) );
		}
		if ( ! is_int( $data['version'] ?? null ) || $data['version'] < 1 || $data['version'] > self::VERSION ) {
			return new WP_Error( 'flaghoist_outbound_import', __( 'This contacts export was made by a newer version of Flaghoist Outbound: update the plugin first.', 'flaghoist-outbound' ) );
		}
		$records = array();
		foreach ( $data['contacts'] as $contact ) {
			if ( ! is_array( $contact ) ) {
				continue;
			}
			$handles = array();
			foreach ( is_array( $contact['handles'] ?? null ) ? $contact['handles'] : array() as $handle ) {
				if ( is_array( $handle ) ) {
					$handles[] = array(
						'network'     => self::scalar( $handle['network'] ?? '' ),
						'handle'      => self::scalar( $handle['handle'] ?? '' ),
						'profile_url' => self::scalar( $handle['profile_url'] ?? '' ),
					);
				}
			}
			$aliases   = is_array( $contact['aliases'] ?? null ) ? $contact['aliases'] : Contacts::split_aliases( self::scalar( $contact['aliases'] ?? '' ) );
			$records[] = array(
				'name'            => self::scalar( $contact['name'] ?? '' ),
				'aliases'         => array_values( array_filter( array_map( array( __CLASS__, 'scalar' ), $aliases ), static fn( string $alias ): bool => '' !== trim( $alias ) ) ),
				'handles'         => $handles,
				'added_from_text' => self::scalar( $contact['added_from_text'] ?? '' ),
			);
		}
		return $records;
	}

	/**
	 * Reads the CSV file (comma or semicolon separated, as spreadsheet programs save it in different languages).
	 *
	 * @param string $content File content, without a byte order mark.
	 * @return array<int, FileRecord>|WP_Error
	 */
	private static function parse_csv( string $content ) {
		$first     = (string) strtok( $content, "\n" );
		$delimiter = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
		$in        = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory buffer.
		if ( false === $in ) {
			return new WP_Error( 'flaghoist_outbound_import', __( 'The file could not be read.', 'flaghoist-outbound' ) );
		}
		fwrite( $in, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- the buffer opened above.
		rewind( $in );
		$header = fgetcsv( $in, null, $delimiter, '"', '' );
		$cols   = array();
		foreach ( is_array( $header ) ? $header : array() as $index => $title ) {
			$cols[ strtolower( trim( (string) $title ) ) ] = $index;
		}
		if ( ! isset( $cols['name'], $cols['network'], $cols['handle'] ) ) {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the buffer opened above.
			return new WP_Error( 'flaghoist_outbound_import', __( 'This CSV file has no “name”, “network” and “handle” columns: use a file made by the CSV export as a model.', 'flaghoist-outbound' ) );
		}
		$cell    = static function ( array $row, string $column ) use ( $cols ): string {
			if ( ! isset( $cols[ $column ], $row[ $cols[ $column ] ] ) ) {
				return '';
			}
			return trim( self::unguard_cell( trim( (string) $row[ $cols[ $column ] ] ) ) );
		};
		$records = array();
		$line    = 1;
		while ( true ) {
			$row = fgetcsv( $in, null, $delimiter, '"', '' );
			if ( false === $row ) {
				break;
			}
			++$line;
			if ( array( null ) === $row ) {
				continue; // A blank line.
			}
			$name  = $cell( $row, 'name' );
			$group = $cell( $row, 'contact' );
			// Rows of one contact share its `contact` value; without one, rows with the same name belong together.
			$key = '' !== $group ? 'c:' . $group : 'n:' . mb_strtolower( $name ) . ( '' === $name ? ':' . $line : '' );
			if ( ! isset( $records[ $key ] ) ) {
				$records[ $key ] = array(
					'name'            => $name,
					'aliases'         => array(),
					'handles'         => array(),
					'added_from_text' => '',
				);
			}
			if ( '' === $records[ $key ]['name'] ) {
				$records[ $key ]['name'] = $name;
			}
			foreach ( Contacts::split_aliases( $cell( $row, 'alternative_names' ) ) as $alias ) {
				if ( ! in_array( $alias, $records[ $key ]['aliases'], true ) ) {
					$records[ $key ]['aliases'][] = $alias;
				}
			}
			if ( '' !== $cell( $row, 'network' ) || '' !== $cell( $row, 'handle' ) ) {
				$records[ $key ]['handles'][] = array(
					'network'     => $cell( $row, 'network' ),
					'handle'      => $cell( $row, 'handle' ),
					'profile_url' => $cell( $row, 'profile_url' ),
				);
			}
		}
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- the buffer opened above.
		return array_values( $records );
	}

	/**
	 * Imports records (the class comment has the rules). A dry run counts what would happen and writes nothing.
	 *
	 * @param array<int, FileRecord> $records From parse().
	 * @param bool                   $dry_run True: only count.
	 * @return Report contacts (read), created, updated, unchanged, handles (added), names (added), held (handles already on
	 *                another contact, left there), unknown (network key => handles skipped), invalid (records with no name
	 *                and no handle), invalid_handles (too long), examples (names created and completed), created_ids.
	 */
	public static function import( array $records, bool $dry_run = true ): array {
		global $wpdb;
		$report = array(
			'contacts'        => count( $records ),
			'created'         => 0,
			'updated'         => 0,
			'unchanged'       => 0,
			'handles'         => 0,
			'names'           => 0,
			'held'            => 0,
			'unknown'         => array(),
			'invalid'         => 0,
			'invalid_handles' => 0,
			'examples'        => array(
				'created' => array(),
				'updated' => array(),
			),
			'created_ids'     => array(),
		);

		$networks = array();
		foreach ( Log::networks() as $network ) {
			$networks[ (string) $network['network_key'] ] = (int) $network['id'];
		}

		// What is there already, in memory: handle => contact, contact => its names, name => contacts.
		$table = Schema::handles_table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core tables and the plugin's own; values prepared.
		$handle_rows = $wpdb->get_results( $wpdb->prepare( "SELECT h.contact_id, h.network_id, h.handle FROM {$table} h INNER JOIN {$wpdb->posts} p ON p.ID = h.contact_id AND p.post_type = %s", Contacts::TYPE ), ARRAY_A );
		$posts       = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", Contacts::TYPE ), ARRAY_A );
		$alias_rows  = $wpdb->get_results( $wpdb->prepare( "SELECT m.post_id, m.meta_value FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = %s WHERE m.meta_key = %s", Contacts::TYPE, Contacts::META_ALIASES ), ARRAY_A );
		// phpcs:enable
		$by_handle = array();
		foreach ( is_array( $handle_rows ) ? $handle_rows : array() as $row ) {
			$by_handle[ $row['network_id'] . '|' . mb_strtolower( (string) $row['handle'] ) ] = (int) $row['contact_id'];
		}
		$names_of = array();
		foreach ( is_array( $posts ) ? $posts : array() as $row ) {
			$title                        = Contacts::stored_name( (string) $row['post_title'] );
			$names_of[ (int) $row['ID'] ] = array( Contacts::normalize_name( $title ) => $title );
		}
		foreach ( is_array( $alias_rows ) ? $alias_rows : array() as $row ) {
			foreach ( Contacts::split_aliases( (string) $row['meta_value'] ) as $alias ) {
				if ( isset( $names_of[ (int) $row['post_id'] ] ) ) {
					$names_of[ (int) $row['post_id'] ][ Contacts::normalize_name( $alias ) ] = $alias;
				}
			}
		}
		$by_name = array();
		foreach ( $names_of as $id => $names ) {
			foreach ( array_keys( $names ) as $key ) {
				$by_name[ $key ][ $id ] = true;
			}
		}

		$created_now = array();
		$next_new    = -1; // A dry run numbers the contacts it would create -1, -2... so later records of the file find them.
		foreach ( $records as $record ) {
			$name    = Broadcasts::clean_line( $record['name'] );
			$handles = array();
			foreach ( $record['handles'] as $handle ) {
				$network_key = sanitize_key( $handle['network'] );
				$value       = Contacts::clean_handle( $handle['handle'] );
				if ( '' === $value ) {
					continue;
				}
				$profile = Log::clean_url( $handle['profile_url'] );
				if ( mb_strlen( $value ) > self::HANDLE_MAX || strlen( $profile ) > self::PROFILE_URL_MAX ) {
					++$report['invalid_handles'];
					continue;
				}
				if ( ! isset( $networks[ $network_key ] ) ) {
					$label                       = '' === $network_key ? '?' : $network_key;
					$report['unknown'][ $label ] = ( $report['unknown'][ $label ] ?? 0 ) + 1;
					continue;
				}
				$handles[ $networks[ $network_key ] . '|' . mb_strtolower( $value ) ] = array(
					'network_id'  => $networks[ $network_key ],
					'handle'      => $value,
					'profile_url' => $profile,
				);
			}
			if ( '' === $name && ! $handles ) {
				++$report['invalid'];
				continue;
			}
			if ( '' === $name ) {
				$name = (string) reset( $handles )['handle'];
			}
			$aliases = array();
			foreach ( $record['aliases'] as $alias ) {
				$alias = trim( str_replace( ',', ' ', sanitize_text_field( $alias ) ) );
				if ( '' !== $alias ) {
					$aliases[] = $alias;
				}
			}

			$contact = 0;
			foreach ( array_keys( $handles ) as $key ) {
				if ( isset( $by_handle[ $key ] ) ) {
					$contact = $by_handle[ $key ];
					break;
				}
			}
			// Same name: only for a record without handles, and only an existing contact (two people of one file who share
			// a name stay two contacts).
			$same = array_diff_key( $by_name[ Contacts::normalize_name( $name ) ] ?? array(), $created_now );
			if ( ! $contact && ! $handles && 1 === count( $same ) ) {
				$contact = (int) array_key_first( $same );
			}

			$is_new = 0 === $contact;
			if ( $is_new ) {
				if ( $dry_run ) {
					$contact = $next_new--;
				} else {
					$created = Contacts::create( $name );
					if ( is_wp_error( $created ) ) {
						++$report['invalid'];
						continue;
					}
					$contact                 = $created;
					$report['created_ids'][] = $contact;
					$from_text               = self::gmt( $record['added_from_text'] );
					if ( '' !== $from_text ) {
						update_post_meta( $contact, Contacts::META_FROM_TEXT, $from_text );
					}
				}
				$names_of[ $contact ]                                     = array( Contacts::normalize_name( $name ) => $name );
				$by_name[ Contacts::normalize_name( $name ) ][ $contact ] = true;
				$created_now[ $contact ]                                  = true;
				++$report['created'];
				if ( count( $report['examples']['created'] ) < self::EXAMPLES ) {
					$report['examples']['created'][] = $name;
				}
			}

			// Names: the imported name and alternative names the contact does not have yet become alternative names.
			$new_names = array();
			foreach ( array_merge( array( $name ), $aliases ) as $candidate ) {
				$key = Contacts::normalize_name( $candidate );
				if ( '' !== $key && ! isset( $names_of[ $contact ][ $key ] ) ) {
					$names_of[ $contact ][ $key ] = $candidate;
					$by_name[ $key ][ $contact ]  = true;
					$new_names[]                  = $candidate;
				}
			}

			// Handles: added unless a contact already holds the same one.
			$added = 0;
			foreach ( $handles as $key => $handle ) {
				if ( isset( $by_handle[ $key ] ) ) {
					if ( $by_handle[ $key ] !== $contact ) {
						++$report['held'];
					}
					continue;
				}
				// Counted only when saved (a dry run counts what it would save).
				if ( ! $dry_run && Contacts::add_handle( $contact, $handle['network_id'], $handle['handle'], $handle['profile_url'] ) <= 0 ) {
					continue;
				}
				$by_handle[ $key ] = $contact;
				++$added;
			}

			if ( $new_names && ! $dry_run ) {
				Contacts::set_aliases( $contact, array_merge( $is_new ? array() : Contacts::aliases( $contact ), $new_names ) );
			}

			$report['handles'] += $added;
			$report['names']   += count( $new_names );
			if ( ! $is_new ) {
				if ( $added || $new_names ) {
					++$report['updated'];
					if ( count( $report['examples']['updated'] ) < self::EXAMPLES ) {
						$report['examples']['updated'][] = (string) reset( $names_of[ $contact ] );
					}
				} else {
					++$report['unchanged'];
				}
			}
		}
		return $report;
	}

	// Helpers.

	/**
	 * A JSON value as a string (numbers too; arrays and objects become '').
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function scalar( $value ): string {
		return is_string( $value ) || is_int( $value ) || is_float( $value ) ? (string) $value : '';
	}

	/**
	 * A GMT time as stored (Y-m-d H:i:s), or '' when it cannot be read.
	 *
	 * @param string $value Time from a file.
	 * @return string
	 */
	private static function gmt( string $value ): string {
		$time = '' !== trim( $value ) ? strtotime( trim( $value ) . ( str_contains( $value, '+' ) || str_ends_with( $value, 'Z' ) ? '' : ' UTC' ) ) : false;
		return false === $time ? '' : gmdate( 'Y-m-d H:i:s', $time );
	}
}
