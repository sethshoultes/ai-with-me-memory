<?php
/**
 * Tools > Export Personal Data and Erase Personal Data: a person's own notes. Notes others wrote about them are the
 * author's, so they are neither exported nor erased here.
 *
 * @package AIWithMeMemory
 */

namespace AIWithMeMemory;

use AIWithMe\Store\Record;
use AIWithMe\Store\Store;
use AIWithMe\Store\StoreFault;
use AIWithMe\Store\Stores;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Privacy {

	/** Notes per export or erase request: at 8,000 characters each, up to about 3 MB of UTF-8 text. */
	public const PAGE = 100;

	private const KEY = 'ai-with-me-memory';

	public static function hook(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
	}

	/** The memory store. Features are declared when the abilities registry is first touched, and an admin-ajax privacy request never touches it. */
	private static function store(): Store {
		wp_get_abilities();
		return Stores::for( Tools::FEATURE );
	}

	/** On wp_privacy_personal_data_exporters. */
	public static function exporters( array $exporters ): array {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'AI With Me Memory notes', 'ai-with-me-memory' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/** On wp_privacy_personal_data_erasers. */
	public static function erasers( array $erasers ): array {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'AI With Me Memory notes', 'ai-with-me-memory' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of the person's notes, oldest first. query() cannot page (newest first, no offset, at most 1,000), so
	 * this walks the store's export, whose order by creation is stable while notes are added.
	 *
	 * @return array{data: array, done: bool}|WP_Error
	 */
	public static function export( string $email, int $page = 1 ): array|WP_Error {
		$user = get_user_by( 'email', $email );
		if ( false === $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$records = self::store()->export();
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		$skip = ( max( 1, $page ) - 1 ) * self::PAGE;
		$data = array();
		$more = false;
		try {
			foreach ( $records as $r ) {
				if ( $user->ID !== $r->owner ) {
					continue;
				}
				if ( $skip > 0 ) {
					--$skip;
				} elseif ( count( $data ) < self::PAGE ) {
					$data[] = self::item( $r );
				} else {
					$more = true;
					break;
				}
			}
		} catch ( StoreFault $e ) {
			return new WP_Error( 'aiwm_store_fault', __( 'The notes store stopped answering part-way, so the export is incomplete.', 'ai-with-me-memory' ) );
		}
		return array(
			'data' => $data,
			'done' => ! $more,
		);
	}

	/** One note as an export item. An absent about or source is left out, not written as empty. */
	private static function item( Record $r ): array {
		$note   = Note::output( $r );
		$values = array(
			__( 'ID', 'ai-with-me-memory' )            => $note['id'],
			__( 'Text', 'ai-with-me-memory' )          => $note['text'],
			__( 'Topics', 'ai-with-me-memory' )        => implode( ', ', $note['topics'] ),
			__( 'About user ID', 'ai-with-me-memory' ) => null === $note['about'] ? null : (string) $note['about'],
			__( 'Shared', 'ai-with-me-memory' )        => $note['shared'] ? __( 'Yes', 'ai-with-me-memory' ) : __( 'No', 'ai-with-me-memory' ),
			__( 'Source app', 'ai-with-me-memory' )    => $note['source'],
			__( 'Created (UTC)', 'ai-with-me-memory' ) => $note['created'],
			__( 'Updated (UTC)', 'ai-with-me-memory' ) => $note['updated'],
		);
		$data   = array();
		foreach ( array_filter( $values, static fn( $v ) => null !== $v ) as $name => $value ) {
			$data[] = array(
				'name'  => $name,
				'value' => $value,
			);
		}
		return array(
			'group_id'    => self::KEY,
			'group_label' => __( 'Memory notes', 'ai-with-me-memory' ),
			'item_id'     => self::KEY . '-' . $note['id'],
			'data'        => $data,
		);
	}

	/**
	 * Forgets up to a page of the person's notes. It reads the first page every time, because each call deletes what it
	 * read, so WordPress's page number is not needed.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}|WP_Error
	 */
	public static function erase( string $email, int $page = 1 ): array|WP_Error {
		$user    = get_user_by( 'email', $email );
		$store   = self::store();
		$records = false === $user ? array() : $store->query( array( 'owner' => $user->ID ), self::PAGE );
		if ( is_wp_error( $records ) ) {
			return $records;
		}
		$removed = false;
		foreach ( $records as $r ) {
			$gone = $store->delete( $r->id );
			if ( is_wp_error( $gone ) ) {
				return $gone;
			}
			$removed = $removed || $gone;
		}
		// A full page that removed nothing would be read again unchanged, so it stops and says so.
		$stuck = count( $records ) === self::PAGE && ! $removed;
		return array(
			'items_removed'  => $removed,
			'items_retained' => $stuck,
			'messages'       => $stuck ? array( __( 'Some notes could not be removed. Run the erase again.', 'ai-with-me-memory' ) ) : array(),
			'done'           => count( $records ) < self::PAGE || $stuck,
		);
	}
}
