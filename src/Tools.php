<?php
/**
 * The handlers for the tools in tools/memory.tools.json. Owner rules live in each query, never in the permission check.
 *
 * @package AIWithMeMemory
 */

namespace AIWithMeMemory;

use AIWithMe\Connection;
use AIWithMe\Store\Checked;
use AIWithMe\Store\Record;
use AIWithMe\Store\Stores;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Tools {

	public const FEATURE = 'memory';

	/** @return array<string,array{execute_callback: callable, permission_callback: callable}> For register()'s `tools`. */
	public static function handlers(): array {
		$permission = array( self::class, 'permission' );
		return array(
			'ai-with-me-memory/save'   => array(
				'execute_callback'    => array( self::class, 'save' ),
				'permission_callback' => $permission,
			),
			'ai-with-me-memory/recall' => array(
				'execute_callback'    => array( self::class, 'recall' ),
				'permission_callback' => $permission,
			),
			'ai-with-me-memory/forget' => array(
				'execute_callback'    => array( self::class, 'forget' ),
				'permission_callback' => $permission,
			),
		);
	}

	public static function permission(): bool {
		return is_user_logged_in() && current_user_can( 'read' );
	}

	/**
	 * Saves a new note. The owner and source come from the signed-in user and connection, never from input.
	 *
	 * @param array<string,mixed>|null $input The tool input.
	 * @return array{id: string, created: string, updated: string}|WP_Error
	 */
	public static function save( ?array $input = null ): array|WP_Error {
		$note = Note::validate( $input ?? array() );
		if ( is_wp_error( $note ) ) {
			return $note;
		}
		$owner = get_current_user_id();
		$store = Stores::for( self::FEATURE );
		// A soft cap: two saves racing at 4,999 can both land.
		$count = $store->count( array( 'owner' => $owner ) );
		if ( is_wp_error( $count ) ) {
			return $count;
		}
		if ( $count >= Note::MAX_NOTES ) {
			/* translators: %d: the most notes one person may keep. */
			return new WP_Error( 'aiwm_memory_full', sprintf( __( 'You already have %d notes, the most one person may keep. Forget some before saving more.', 'ai-with-me-memory' ), Note::MAX_NOTES ), array( 'status' => 409 ) );
		}
		$fields = array(
			'topics' => $note['topics'],
			'shared' => $note['shared'],
		);
		$source = self::source();
		if ( null !== $source ) {
			$fields['source'] = $source;
		}
		if ( null !== $note['about'] ) {
			$fields['about'] = $note['about'];
		}
		$now    = gmdate( 'Y-m-d H:i:s' );
		$record = new Record( wp_generate_uuid4(), $owner, $fields, $note['text'], $now, $now );
		$put    = $store->put( $record );
		if ( is_wp_error( $put ) ) {
			return $put;
		}
		return array(
			'id'      => $record->id,
			'created' => $record->created,
			'updated' => $record->updated,
		);
	}

	/**
	 * Deletes one of the caller's own notes. Another owner's note and a missing one give the same error.
	 *
	 * @param array<string,mixed>|null $input The tool input.
	 * @return array{forgotten: true}|WP_Error
	 */
	public static function forget( ?array $input = null ): array|WP_Error {
		$id = $input['id'] ?? null;
		if ( ! is_string( $id ) ) {
			return self::not_found();
		}
		$store  = Stores::for( self::FEATURE );
		$record = $store->get( $id );
		if ( is_wp_error( $record ) ) {
			return $record;
		}
		if ( null === $record || get_current_user_id() !== $record->owner ) {
			return self::not_found();
		}
		$deleted = $store->delete( $id );
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}
		return false === $deleted ? self::not_found() : array( 'forgotten' => true );
	}

	/** One answer for a missing note and someone else's, so an id's existence is never confirmed. */
	private static function not_found(): WP_Error {
		return new WP_Error( 'aiwm_memory_not_found', __( 'No note with that id.', 'ai-with-me-memory' ), array( 'status' => 404 ) );
	}

	/** The app whose token made this call, or null in-process: any string could be a client's chosen name. */
	private static function source(): ?string {
		$name = Connection::current()['client_name'] ?? null;
		return null === $name ? null : mb_substr( $name, 0, Checked::MAX_VALUE );
	}

	/**
	 * Your own notes, newest first, and other people's shared notes when asked for.
	 *
	 * @param array<string,mixed>|null $input The tool input.
	 * @return array{notes: array, shared_by_others?: array}|WP_Error
	 */
	public static function recall( ?array $input = null ): array|WP_Error {
		$input = $input ?? array();
		$limit = $input['limit'] ?? 10;
		if ( ! is_int( $limit ) || $limit < 1 || $limit > Note::MAX_RECALL ) {
			/* translators: %d: the most notes recall returns. */
			return Note::invalid( sprintf( __( 'limit is 1 to %d.', 'ai-with-me-memory' ), Note::MAX_RECALL ) );
		}
		$filter = self::filter( $input );
		if ( is_wp_error( $filter ) ) {
			return $filter;
		}
		$me    = get_current_user_id();
		$store = Stores::for( self::FEATURE );

		$own = $store->query( array( 'owner' => $me ) + $filter, $limit );
		if ( is_wp_error( $own ) ) {
			return $own;
		}
		// Each record is checked again itself: the index can disagree with it after a failed write.
		$out = array( 'notes' => array_values( array_map( array( Note::class, 'output' ), array_filter( $own, static fn( Record $r ) => $me === $r->owner ) ) ) );

		if ( true === ( $input['include_shared'] ?? false ) ) {
			$others = $store->query(
				$filter + array(
					'shared' => true,
					'not'    => array( 'owner' => $me ),
				),
				$limit
			);
			if ( is_wp_error( $others ) ) {
				return $others;
			}
			$out['shared_by_others'] = array();
			foreach ( $others as $r ) {
				$by = get_userdata( $r->owner );
				if ( true === ( $r->fields['shared'] ?? null ) && $me !== $r->owner && false !== $by ) {
					$out['shared_by_others'][] = Note::output( $r ) + array(
						'by'    => $by->display_name,
						'by_id' => $r->owner,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Recall's filters as a store filter, without the owner.
	 *
	 * @param array<string,mixed> $input The tool input.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function filter( array $input ): array|WP_Error {
		$where  = array();
		$topics = Note::topics( $input['topics'] ?? array() );
		if ( is_wp_error( $topics ) ) {
			/* translators: 1: the most topics, 2: the most characters in one. */
			return Note::invalid( sprintf( __( 'Search with a list of at most %1$d topics, each at most %2$d characters.', 'ai-with-me-memory' ), Note::MAX_TOPICS, Note::MAX_TOPIC ) );
		}
		if ( array() !== $topics ) {
			$where['topics'] = array( 'any' => $topics );
		}
		$words = $input['words'] ?? '';
		if ( ! is_string( $words ) ) {
			return Note::invalid( __( 'words must be text.', 'ai-with-me-memory' ) );
		}
		$count = count( preg_split( '/\s+/', trim( $words ), -1, PREG_SPLIT_NO_EMPTY ) );
		if ( $count > Checked::MAX_WORDS ) {
			/* translators: %d: the most words a search may have. */
			return Note::invalid( sprintf( __( 'Search with at most %d words.', 'ai-with-me-memory' ), Checked::MAX_WORDS ) );
		}
		if ( $count > 0 ) {
			$where['text'] = $words;
		}
		$about = $input['about'] ?? null;
		if ( null !== $about ) {
			if ( ! is_int( $about ) || $about < 1 ) {
				return Note::invalid( __( 'about must be a user id.', 'ai-with-me-memory' ) );
			}
			$where['about'] = $about;
		}
		return $where;
	}
}
