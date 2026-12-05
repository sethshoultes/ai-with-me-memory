<?php
/**
 * The note shape: its caps and how topics are normalised.
 *
 * @package AIWithMeMemory
 */

use AIWithMeMemory\Note;

class NoteTest extends WP_UnitTestCase {

	public function test_valid_input_is_normalised(): void {
		$about = self::factory()->user->create();
		$note  = Note::validate(
			array(
				'text'   => 'Plant the beans in May.',
				'topics' => array( '  Garden ', 'garden', 'PLANS', '' ),
				'about'  => $about,
				'shared' => true,
			)
		);
		$this->assertSame(
			array(
				'text'   => 'Plant the beans in May.',
				'topics' => array( 'garden', 'plans' ),
				'about'  => $about,
				'shared' => true,
			),
			$note
		);
	}

	public function test_defaults_are_no_topics_no_about_and_private(): void {
		$this->assertSame(
			array(
				'text'   => 'x',
				'topics' => array(),
				'about'  => null,
				'shared' => false,
			),
			Note::validate( array( 'text' => 'x' ) )
		);
	}

	public function test_caps_and_shapes_are_refused(): void {
		$bad = array(
			'no text'            => array(),
			'blank text'         => array( 'text' => "  \n " ),
			'text not a string'  => array( 'text' => 5 ),
			'text too long'      => array( 'text' => str_repeat( 'é', Note::MAX_TEXT + 1 ) ),
			'too many topics'    => array(
				'text'   => 'x',
				'topics' => array_map( static fn( $i ) => "t{$i}", range( 1, Note::MAX_TOPICS + 1 ) ),
			),
			'topic too long'     => array(
				'text'   => 'x',
				'topics' => array( str_repeat( 'a', Note::MAX_TOPIC + 1 ) ),
			),
			'topic not a string' => array(
				'text'   => 'x',
				'topics' => array( 3 ),
			),
			'about no such user' => array(
				'text'  => 'x',
				'about' => 999999,
			),
			'about not an int'   => array(
				'text'  => 'x',
				'about' => '1',
			),
			'shared not a bool'  => array(
				'text'   => 'x',
				'shared' => 'yes',
			),
		);
		foreach ( $bad as $why => $input ) {
			$this->assertWPError( Note::validate( $input ), $why );
		}
	}

	public function test_caps_allow_the_limit_itself(): void {
		$note = Note::validate(
			array(
				'text'   => str_repeat( 'é', Note::MAX_TEXT ),
				'topics' => array_merge( array( str_repeat( 'a', Note::MAX_TOPIC ) ), array_map( static fn( $i ) => "t{$i}", range( 2, Note::MAX_TOPICS ) ) ),
			)
		);
		$this->assertNotWPError( $note );
		$this->assertCount( Note::MAX_TOPICS, $note['topics'] );
	}

	public function test_duplicate_topics_count_once_toward_the_cap(): void {
		$topics = array_merge( array_map( static fn( $i ) => "t{$i}", range( 1, Note::MAX_TOPICS ) ), array( 'T1 ' ) );
		$this->assertCount( Note::MAX_TOPICS, Note::validate( array( 'text' => 'x', 'topics' => $topics ) )['topics'] );
	}
}
