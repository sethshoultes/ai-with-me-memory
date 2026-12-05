<?php
/**
 * Tools > Export Personal Data and Erase Personal Data, on the default tables store.
 *
 * @package AIWithMeMemory
 */

use AIWithMe\Features;
use AIWithMe\Schema;
use AIWithMe\Store\Record;
use AIWithMe\Store\Stores;
use AIWithMe\Store\TablesStore;
use AIWithMeMemory\Privacy;
use AIWithMeMemory\Tools;

class PrivacyTest extends WP_UnitTestCase {

	private int $alice;
	private int $bob;

	/** @var array|null Stores' providers before a test installed the faulty one. */
	private ?array $providers = null;

	public function set_up(): void {
		parent::set_up();
		// No wp_get_abilities(): an admin-ajax export request never touches the registry, so these tests do not either.
		Schema::install();
		$this->alice = self::factory()->user->create( array( 'user_email' => 'alice@example.com' ) );
		$this->bob   = self::factory()->user->create( array( 'user_email' => 'bob@example.com' ) );
	}

	private static function exporter(): callable {
		return apply_filters( 'wp_privacy_personal_data_exporters', array() )['ai-with-me-memory']['callback'];
	}

	private static function eraser(): callable {
		return apply_filters( 'wp_privacy_personal_data_erasers', array() )['ai-with-me-memory']['callback'];
	}

	public function tear_down(): void {
		if ( null !== $this->providers ) {
			Aiwm_Memory_Faulty_Store::restore( $this->providers );
		}
		parent::tear_down();
	}

	private static function scope(): string {
		return Stores::scope( dirname( __DIR__, 2 ) . '/ai-with-me-memory.php', Tools::FEATURE );
	}

	/** The memory scope's tables store, reached without Features, so the registry stays untouched. */
	private static function store(): TablesStore {
		return new TablesStore( self::scope(), array(), false );
	}

	/** Puts a note straight into the store, created $age seconds ago. */
	private static function put( int $owner, string $text, array $fields = array(), int $age = 0 ): string {
		$id = wp_generate_uuid4();
		$t  = gmdate( 'Y-m-d H:i:s', time() - $age );
		self::store()->put( new Record( $id, $owner, $fields + array( 'topics' => array(), 'shared' => false ), $text, $t, $t ) );
		return $id;
	}

	private static function count_for( int $owner ): int {
		return self::store()->count( array( 'owner' => $owner ) );
	}

	private static function break_store(): void {
		update_option( Stores::OPTION, array( self::scope() => 'no-such-store' ) );
	}

	private static function fired(): bool {
		return ( new ReflectionProperty( Features::class, 'fired' ) )->getValue();
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_export_and_erase_work_on_a_request_that_never_touched_the_abilities_registry(): void {
		$id = self::put( $this->alice, 'Kept for the export.' );
		$this->assertFalse( self::fired(), 'control: nothing in this request has registered features yet' );

		$out = ( self::exporter() )( 'alice@example.com', 1 );
		$this->assertNotWPError( $out );
		$this->assertSame( 'ai-with-me-memory-' . $id, $out['data'][0]['item_id'] );

		$erased = ( self::eraser() )( 'alice@example.com', 1 );
		$this->assertNotWPError( $erased );
		$this->assertTrue( $erased['items_removed'] );
		$this->assertSame( 0, self::count_for( $this->alice ) );
	}

	public function test_personal_data_export_has_every_note_field(): void {
		$id = self::put(
			$this->alice,
			'Water the ferns on Fridays.',
			array(
				'topics' => array( 'garden', 'weekly' ),
				'about'  => $this->bob,
				'shared' => true,
				'source' => 'Example App',
			)
		);
		self::put( $this->bob, 'Bob wrote this about Alice.', array( 'about' => $this->alice ) );

		$out = ( self::exporter() )( 'alice@example.com', 1 );
		$this->assertTrue( $out['done'] );
		$this->assertCount( 1, $out['data'], 'only her own notes, not ones others wrote about her' );
		$item = $out['data'][0];
		$this->assertSame( 'ai-with-me-memory', $item['group_id'] );
		$this->assertSame( 'ai-with-me-memory-' . $id, $item['item_id'] );
		$stored = self::store()->get( $id );
		$this->assertSame(
			array(
				'ID'            => $id,
				'Text'          => 'Water the ferns on Fridays.',
				'Topics'        => 'garden, weekly',
				'About user ID' => (string) $this->bob,
				'Shared'        => 'Yes',
				'Source app'    => 'Example App',
				'Created (UTC)' => $stored->created,
				'Updated (UTC)' => $stored->updated,
			),
			array_column( $item['data'], 'value', 'name' )
		);
	}

	public function test_export_leaves_out_an_absent_about_and_source(): void {
		self::put( $this->alice, 'No app, no subject.' );
		$names = array_column( ( self::exporter() )( 'alice@example.com', 1 )['data'][0]['data'], 'name' );
		$this->assertNotContains( 'About user ID', $names );
		$this->assertNotContains( 'Source app', $names );
		$this->assertContains( 'Shared', $names );
	}

	public function test_export_pages_through_more_notes_than_one_page(): void {
		$ids = array();
		for ( $i = 0; $i <= Privacy::PAGE; $i++ ) {
			// Oldest first, so the pages run in this order.
			$ids[] = self::put( $this->alice, "Note {$i}.", array(), 1000 - $i );
		}
		self::put( $this->bob, 'Not hers.' );

		$first = ( self::exporter() )( 'alice@example.com', 1 );
		$this->assertFalse( $first['done'] );
		$this->assertCount( Privacy::PAGE, $first['data'] );
		$second = ( self::exporter() )( 'alice@example.com', 2 );
		$this->assertTrue( $second['done'] );
		$this->assertCount( 1, $second['data'] );

		$exported = array_map( static fn( $item ) => array_column( $item['data'], 'value', 'name' )['ID'], array_merge( $first['data'], $second['data'] ) );
		$this->assertSame( $ids, $exported, 'every note once, in order' );
	}

	public function test_personal_data_eraser_forgets_only_that_users_notes(): void {
		for ( $i = 0; $i <= Privacy::PAGE; $i++ ) {
			self::put( $this->alice, "Note {$i}." );
		}
		$bobs = self::put( $this->bob, 'Bob wrote this about Alice.', array( 'about' => $this->alice ) );

		$first = ( self::eraser() )( 'alice@example.com', 1 );
		$this->assertTrue( $first['items_removed'] );
		$this->assertFalse( $first['done'], 'a full page means there may be more' );
		$second = ( self::eraser() )( 'alice@example.com', 2 );
		$this->assertTrue( $second['items_removed'] );
		$this->assertTrue( $second['done'] );

		$this->assertSame( 0, self::count_for( $this->alice ) );
		$this->assertNotNull( self::store()->get( $bobs ), 'a note someone else owns stays' );

		$again = ( self::eraser() )( 'alice@example.com', 1 );
		$this->assertFalse( $again['items_removed'], 'nothing left to remove' );
		$this->assertTrue( $again['done'] );
	}

	public function test_export_when_the_store_cannot_answer_is_an_error_not_an_empty_export(): void {
		self::put( $this->alice, 'Still here.' );
		self::break_store();
		$this->assertWPError( ( self::exporter() )( 'alice@example.com', 1 ) );
	}

	public function test_erase_when_the_store_cannot_answer_is_an_error_not_done(): void {
		self::put( $this->alice, 'Still here.' );
		self::break_store();
		$this->assertWPError( ( self::eraser() )( 'alice@example.com', 1 ) );
		delete_option( Stores::OPTION );
		$this->assertSame( 1, self::count_for( $this->alice ) );
	}

	public function test_an_unknown_email_has_nothing_to_export_or_erase(): void {
		self::put( $this->alice, 'Hers.' );
		$this->assertSame( array( 'data' => array(), 'done' => true ), ( self::exporter() )( 'nobody@example.com', 1 ) );
		$this->assertFalse( ( self::eraser() )( 'nobody@example.com', 1 )['items_removed'] );
		$this->assertSame( 1, self::count_for( $this->alice ) );
	}

	public function test_a_user_with_no_notes_exports_nothing_and_is_done(): void {
		self::put( $this->bob, 'Not hers.' );
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			( self::exporter() )( 'alice@example.com', 1 )
		);
	}

	public function test_exactly_one_page_of_notes_is_done_on_page_one(): void {
		for ( $i = 0; $i < Privacy::PAGE; $i++ ) {
			self::put( $this->alice, "Note {$i}." );
		}
		$out = ( self::exporter() )( 'alice@example.com', 1 );
		$this->assertCount( Privacy::PAGE, $out['data'] );
		$this->assertTrue( $out['done'], 'no empty second page' );
	}

	public function test_a_fault_part_way_through_the_export_is_an_error_not_a_short_page(): void {
		self::put( $this->alice, 'First.', array(), 20 );
		self::put( $this->alice, 'Second.', array(), 10 );
		$this->providers                        = Aiwm_Memory_Faulty_Store::install( self::scope() );
		Aiwm_Memory_Faulty_Store::$fault_after = 1;
		$out                                    = ( self::exporter() )( 'alice@example.com', 1 );
		$this->assertWPError( $out );
		$this->assertSame( 'aiwm_store_fault', $out->get_error_code() );
	}

	public function test_a_full_page_where_no_delete_lands_stops_and_says_so(): void {
		for ( $i = 0; $i < Privacy::PAGE; $i++ ) {
			self::put( $this->alice, "Note {$i}." );
		}
		$this->providers                         = Aiwm_Memory_Faulty_Store::install( self::scope() );
		Aiwm_Memory_Faulty_Store::$delete_misses = true;
		$out                                     = ( self::eraser() )( 'alice@example.com', 1 );
		$this->assertFalse( $out['items_removed'] );
		$this->assertTrue( $out['done'], 'a page that removed nothing would come back the same, forever' );
		$this->assertTrue( $out['items_retained'] );
		$this->assertNotEmpty( $out['messages'] );
	}
}
