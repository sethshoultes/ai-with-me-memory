<?php
/**
 * The note shape and its caps.
 *
 * @package AIWithMeMemory
 */

namespace AIWithMeMemory;

use AIWithMe\Store\Record;
use WP_Error;

defined( 'ABSPATH' ) || exit;

final class Note {

	public const MAX_TEXT   = 8000;
	public const MAX_TOPICS = 10;
	public const MAX_TOPIC  = 40;
	public const MAX_NOTES  = 5000;
	public const MAX_RECALL = 20;

	/** recall's words: 10 words of up to 40 characters, with spaces. */
	public const MAX_WORDS_LENGTH = 450;

	/**
	 * A note's input, checked against the caps, with topics trimmed, lowercased and de-duplicated.
	 *
	 * @param array<string,mixed> $input The tool input.
	 * @return array{text: string, topics: string[], about: int|null, shared: bool}|WP_Error
	 */
	public static function validate( array $input ): array|WP_Error {
		$text = $input['text'] ?? null;
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			return self::invalid( __( 'text is required.', 'ai-with-me-memory' ) );
		}
		if ( mb_strlen( $text ) > self::MAX_TEXT ) {
			/* translators: %d: the most characters a note may have. */
			return self::invalid( sprintf( __( 'A note is at most %d characters.', 'ai-with-me-memory' ), self::MAX_TEXT ) );
		}
		$topics = self::topics( $input['topics'] ?? array() );
		if ( is_wp_error( $topics ) ) {
			return $topics;
		}
		$about = $input['about'] ?? null;
		if ( null !== $about && ( ! is_int( $about ) || false === get_userdata( $about ) ) ) {
			return self::invalid( __( 'about must be the id of a user on this site.', 'ai-with-me-memory' ) );
		}
		$shared = $input['shared'] ?? false;
		if ( ! is_bool( $shared ) ) {
			return self::invalid( __( 'shared must be true or false.', 'ai-with-me-memory' ) );
		}
		return array(
			'text'   => $text,
			'topics' => $topics,
			'about'  => $about,
			'shared' => $shared,
		);
	}

	/**
	 * Topics trimmed, lowercased and de-duplicated, empty ones dropped, then checked against the caps.
	 *
	 * @param mixed $topics The input list.
	 * @return string[]|WP_Error
	 */
	public static function topics( mixed $topics ): array|WP_Error {
		if ( ! is_array( $topics ) || ! array_is_list( $topics ) ) {
			return self::invalid( __( 'topics must be a list of words.', 'ai-with-me-memory' ) );
		}
		$out = array();
		foreach ( $topics as $topic ) {
			if ( ! is_string( $topic ) ) {
				return self::invalid( __( 'topics must be a list of words.', 'ai-with-me-memory' ) );
			}
			$topic = mb_strtolower( trim( $topic ) );
			if ( mb_strlen( $topic ) > self::MAX_TOPIC ) {
				/* translators: %d: the most characters a topic may have. */
				return self::invalid( sprintf( __( 'A topic is at most %d characters.', 'ai-with-me-memory' ), self::MAX_TOPIC ) );
			}
			if ( '' !== $topic ) {
				$out[ $topic ] = $topic;
			}
		}
		if ( count( $out ) > self::MAX_TOPICS ) {
			/* translators: %d: the most topics a note may have. */
			return self::invalid( sprintf( __( 'A note has at most %d topics.', 'ai-with-me-memory' ), self::MAX_TOPICS ) );
		}
		return array_values( $out );
	}

	/** A stored note as recall returns it. */
	public static function output( Record $r ): array {
		return array(
			'id'      => $r->id,
			'text'    => $r->body,
			'topics'  => $r->fields['topics'] ?? array(),
			'about'   => $r->fields['about'] ?? null,
			'shared'  => true === ( $r->fields['shared'] ?? null ),
			'source'  => $r->fields['source'] ?? null,
			'created' => $r->created,
			'updated' => $r->updated,
		);
	}

	public static function invalid( string $message ): WP_Error {
		return new WP_Error( 'aiwm_memory_invalid', $message, array( 'status' => 400 ) );
	}
}
