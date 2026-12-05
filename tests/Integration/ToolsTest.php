<?php
/**
 * The save and recall tools, on the default tables store.
 *
 * @package AIWithMeMemory
 */

use AIWithMe\Features;
use AIWithMe\OAuth\Clients;
use AIWithMe\OAuth\Consent;
use AIWithMe\OAuth\Metadata;
use AIWithMe\Schema;
use AIWithMe\Store\Record;
use AIWithMe\Store\Stores;
use AIWithMeMemory\Note;
use AIWithMeMemory\Tools;

require_once dirname( __DIR__ ) . '/Support/FailingDeleteStore.php';
require_once dirname( __DIR__ ) . '/Support/SpyStore.php';

class ToolsTest extends WP_UnitTestCase {

	use Aiwm_Memory_Mcp_Requests;

	private int $alice;
	private int $bob;

	/** @var array{0: array, 1: bool}|null Core's provider registry before a test added one. */
	private ?array $providers_before = null;

	public function set_up(): void {
		parent::set_up();
		Schema::install();
		wp_get_abilities();
		$this->assertSame( 'tables', Stores::active( 'memory' ) );
		$this->alice = self::factory()->user->create(
			array(
				'role'         => 'contributor',
				'display_name' => 'Alice Example',
			)
		);
		$this->bob   = self::factory()->user->create(
			array(
				'role'         => 'contributor',
				'display_name' => 'Bob Example',
			)
		);
	}

	public function tear_down(): void {
		if ( null !== $this->providers_before ) {
			foreach ( array( 'providers', 'providers_fired' ) as $i => $prop ) {
				$p = new ReflectionProperty( Stores::class, $prop );
				$p->setAccessible( true );
				$p->setValue( null, $this->providers_before[ $i ] );
			}
			$this->providers_before = null;
			delete_option( Stores::OPTION );
		}
		$this->mcp_tear_down();
		parent::tear_down();
	}

	/** Puts a note an hour in the past, so newest-first has an order to show. */
	private static function backdate( string $id ): void {
		$r = self::stored( $id );
		$t = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
		Stores::for( 'memory' )->put( new Record( $r->id, $r->owner, $r->fields, $r->body, $t, $t ) );
	}

	private static function run_tool( string $name, array $input ): mixed {
		return wp_get_ability( 'ai-with-me-memory/' . $name )->execute( $input );
	}

	private function save_as( int $user, array $input ): array {
		wp_set_current_user( $user );
		$r = self::run_tool( 'save', $input );
		$this->assertNotWPError( $r );
		return $r;
	}

	private function recall_as( int $user, array $input = array() ): array {
		wp_set_current_user( $user );
		$r = self::run_tool( 'recall', $input );
		$this->assertNotWPError( $r );
		return $r;
	}

	private static function stored( string $id ): Record {
		$r = Stores::for( 'memory' )->get( $id );
		self::assertInstanceOf( Record::class, $r );
		return $r;
	}

	private static function count_for( int $owner ): int {
		return Stores::for( 'memory' )->count( array( 'owner' => $owner ) );
	}

	public function test_save_sets_owner_and_source_and_ignores_inputs_for_them(): void {
		wp_set_current_user( $this->alice );

		// Called directly, the handler never reads them.
		$direct = Tools::save(
			array(
				'text'   => 'Water the ferns.',
				'owner'  => $this->bob,
				'source' => 'Not the app',
			)
		);
		$this->assertNotWPError( $direct );
		$record = self::stored( $direct['id'] );
		$this->assertSame( $this->alice, $record->owner );
		$this->assertArrayNotHasKey( 'source', $record->fields, 'an in-process call has no connection, so no source' );
		$this->assertNull( $this->recall_as( $this->alice )['notes'][0]['source'] );
		wp_set_current_user( $this->alice );
		$this->assertSame( 'Water the ferns.', $record->body );

		// Through the ability, they are not inputs at all.
		foreach ( array( 'owner' => $this->bob, 'source' => 'Not the app' ) as $key => $value ) {
			$this->assertWPError( self::run_tool( 'save', array( 'text' => 'x', $key => $value ) ), $key );
		}
		$this->assertSame( 1, self::count_for( $this->alice ) );
		$this->assertSame( 0, self::count_for( $this->bob ) );
	}

	public function test_source_is_the_tokens_client_not_an_input(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( Features::OPTION, array( Features::switch_key( 'memory' ) => true ) );
		$token = $this->mcp_token( $this->alice, 'Example App' );

		$saved = $this->mcp_call( $token, 'ai-with-me-memory/save', array( 'text' => 'From the app.' ) );
		$this->assertFalse( $saved['isError'], (string) wp_json_encode( $saved ) );
		$id     = $saved['structuredContent']['id'];
		$record = self::stored( $id );
		$this->assertSame( 'Example App', $record->fields['source'] );
		$this->assertSame( $this->alice, $record->owner );

		$this->mcp_tear_down();
		$refused = $this->mcp_call(
			$this->mcp_token( $this->alice, 'Example App' ),
			'ai-with-me-memory/save',
			array(
				'text'   => 'Spoofed.',
				'source' => 'Another App',
			)
		);
		$this->assertTrue( $refused['isError'] );
		$this->assertSame( 1, self::count_for( $this->alice ) );
	}

	public function test_save_has_no_id_input_and_always_makes_a_new_note(): void {
		$this->assertArrayNotHasKey( 'id', wp_get_ability( 'ai-with-me-memory/save' )->get_input_schema()['properties'] );

		$first  = $this->save_as( $this->alice, array( 'text' => 'Same words.' ) );
		$second = $this->save_as( $this->alice, array( 'text' => 'Same words.' ) );
		$this->assertTrue( wp_is_uuid( $first['id'] ) );
		$this->assertNotSame( $first['id'], $second['id'] );
		$this->assertSame( 2, self::count_for( $this->alice ) );
		$this->assertSame( $first['created'], $first['updated'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $first['created'] );

		$this->assertWPError( self::run_tool( 'save', array( 'text' => 'x', 'id' => $first['id'] ) ) );
		$this->assertSame( 'Same words.', self::stored( $first['id'] )->body, 'an id input overwrites nothing' );
		$this->assertSame( 2, self::count_for( $this->alice ) );
	}

	public function test_caps_refuse_long_text_too_many_topics_and_the_5001st_note(): void {
		wp_set_current_user( $this->alice );
		$this->assertWPError( self::run_tool( 'save', array( 'text' => str_repeat( 'a', Note::MAX_TEXT + 1 ) ) ) );
		$this->assertWPError(
			self::run_tool(
				'save',
				array(
					'text'   => 'x',
					'topics' => array_map( static fn( $i ) => "t{$i}", range( 1, Note::MAX_TOPICS + 1 ) ),
				)
			)
		);
		$this->assertSame( 0, self::count_for( $this->alice ) );

		$t      = gmdate( 'Y-m-d H:i:s' );
		$filler = static function ( int $owner, int $n ) use ( $t ) {
			for ( $i = 0; $i < $n; $i++ ) {
				yield new Record( wp_generate_uuid4(), $owner, array(), 'filler', $t, $t );
			}
		};
		$this->assertSame( Note::MAX_NOTES - 1, Stores::for( 'memory' )->import( $filler( $this->alice, Note::MAX_NOTES - 1 ) )['added'] );

		$this->save_as( $this->alice, array( 'text' => 'The last one that fits.' ) );
		$this->assertSame( Note::MAX_NOTES, self::count_for( $this->alice ) );
		$over = self::run_tool( 'save', array( 'text' => 'One too many.' ) );
		$this->assertWPError( $over );
		$this->assertSame( 'aiwm_memory_full', $over->get_error_code() );
		$this->assertSame( Note::MAX_NOTES, self::count_for( $this->alice ) );

		// The cap is per owner.
		$this->save_as( $this->bob, array( 'text' => 'Bob still has room.' ) );
	}

	public function test_recall_by_topics_words_and_about(): void {
		$garden = $this->save_as(
			$this->alice,
			array(
				'text'   => 'Tomatoes go in the north bed.',
				'topics' => array( 'Garden' ),
				'about'  => $this->bob,
			)
		)['id'];
		self::backdate( $garden );
		$travel = $this->save_as(
			$this->alice,
			array(
				'text'   => 'Book the ferry early.',
				'topics' => array( 'travel', 'plans' ),
			)
		)['id'];
		$ids    = fn( array $input ) => array_column( $this->recall_as( $this->alice, $input )['notes'], 'id' );

		$this->assertSame( array( $travel, $garden ), $ids( array() ), 'no filter lists the most recent first' );
		$this->assertSame( array( $garden ), $ids( array( 'topics' => array( ' GARDEN ' ) ) ) );
		$this->assertSame( array( $travel ), $ids( array( 'topics' => array( 'plans', 'nothing' ) ) ), 'any listed topic matches' );
		$this->assertSame( array( $garden ), $ids( array( 'words' => 'north TOMATOES' ) ) );
		$this->assertSame( array(), $ids( array( 'words' => 'tomatoes ferry' ) ), 'every word must appear' );
		$this->assertSame( array( $garden ), $ids( array( 'about' => $this->bob ) ) );
		$this->assertSame( array( $travel ), $ids( array( 'limit' => 1 ) ) );

		$note = $this->recall_as( $this->alice, array( 'about' => $this->bob ) )['notes'][0];
		$this->assertSame(
			array(
				'id'      => $garden,
				'text'    => 'Tomatoes go in the north bed.',
				'topics'  => array( 'garden' ),
				'about'   => $this->bob,
				'shared'  => false,
				'source'  => null,
				'created' => $note['created'],
				'updated' => $note['updated'],
			),
			$note
		);
		$this->assertNull( $this->recall_as( $this->alice, array( 'topics' => array( 'travel' ) ) )['notes'][0]['about'], 'no about is null, not 0' );

		wp_set_current_user( $this->alice );
		$this->assertWPError( self::run_tool( 'recall', array( 'words' => 'one two three four five six seven eight nine ten eleven' ) ) );
		$this->assertWPError( self::run_tool( 'recall', array( 'limit' => Note::MAX_RECALL + 1 ) ) );
		$this->assertStringStartsWith( 'Search with', Tools::recall( array( 'topics' => array_map( static fn( $i ) => "t{$i}", range( 1, Note::MAX_TOPICS + 1 ) ) ) )->get_error_message(), 'recall speaks of a search, not a note' );
	}

	public function test_recall_never_returns_another_owners_private_note(): void {
		$secret = $this->save_as(
			$this->alice,
			array(
				'text'   => 'Zebra crossing plan.',
				'topics' => array( 'secret' ),
				'about'  => $this->bob,
			)
		)['id'];
		$asks   = array(
			array(),
			array( 'topics' => array( 'secret' ) ),
			array( 'words' => 'zebra' ),
			array( 'about' => $this->bob ),
			array(
				'topics'         => array( 'secret' ),
				'include_shared' => true,
			),
			array( 'include_shared' => true ),
			array(
				'words'          => 'zebra',
				'include_shared' => true,
			),
			array(
				'about'          => $this->bob,
				'include_shared' => true,
			),
		);
		foreach ( $asks as $input ) {
			$reply = $this->recall_as( $this->bob, $input );
			$this->assertSame( array(), $reply['notes'] );
			$this->assertSame( array(), $reply['shared_by_others'] ?? array() );
			$json = (string) wp_json_encode( $reply );
			$this->assertStringNotContainsString( $secret, $json );
			$this->assertStringNotContainsStringIgnoringCase( 'zebra', $json );
		}

		// The control: the same asks find it for its owner.
		$this->assertSame( array( $secret ), array_column( $this->recall_as( $this->alice, array( 'words' => 'zebra' ) )['notes'], 'id' ) );
	}

	public function test_recall_returns_only_your_own_notes_by_default(): void {
		$mine = $this->save_as( $this->alice, array( 'text' => 'Mine.' ) )['id'];
		self::backdate( $mine );
		$this->save_as(
			$this->bob,
			array(
				'text'   => 'Bob shares this.',
				'shared' => true,
			)
		);
		$reply = $this->recall_as( $this->alice );
		$this->assertSame( array( $mine ), array_column( $reply['notes'], 'id' ) );
		$this->assertArrayNotHasKey( 'shared_by_others', $reply );

		// The query itself is scoped to the owner: with Bob's note newer, one slot still holds yours.
		$this->assertSame( array( $mine ), array_column( $this->recall_as( $this->alice, array( 'limit' => 1 ) )['notes'], 'id' ) );
	}

	public function test_shared_notes_come_only_on_request_in_their_own_list_with_by(): void {
		$own_shared = $this->save_as(
			$this->alice,
			array(
				'text'   => 'Alice shares this.',
				'shared' => true,
			)
		)['id'];
		$bobs       = $this->save_as(
			$this->bob,
			array(
				'text'   => 'Bob shares this.',
				'topics' => array( 'club' ),
				'shared' => true,
			)
		)['id'];
		self::backdate( $bobs );
		$this->save_as( $this->bob, array( 'text' => 'Bob keeps this.' ) );

		$reply = $this->recall_as( $this->alice, array( 'include_shared' => true ) );
		$this->assertSame( array( $own_shared ), array_column( $reply['notes'], 'id' ), 'your own shared note is yours' );
		$this->assertSame( array( $bobs ), array_column( $reply['shared_by_others'], 'id' ) );
		$this->assertSame( 'Bob Example', $reply['shared_by_others'][0]['by'] );
		$this->assertSame( $this->bob, $reply['shared_by_others'][0]['by_id'] );

		// A display name is the owner's to edit; by_id is who wrote it.
		wp_update_user(
			array(
				'ID'           => $this->bob,
				'display_name' => 'Alice Example',
			)
		);
		$posing = $this->recall_as( $this->alice, array( 'include_shared' => true ) )['shared_by_others'][0];
		$this->assertSame( 'Alice Example', $posing['by'] );
		$this->assertSame( $this->bob, $posing['by_id'] );
		$this->assertTrue( $reply['shared_by_others'][0]['shared'] );

		// The shared query itself is scoped to shared notes: Bob's newer private note does not take the one slot.
		$this->assertSame( array( $bobs ), array_column( $this->recall_as( $this->alice, array( 'include_shared' => true, 'limit' => 1 ) )['shared_by_others'], 'id' ) );

		// Filters apply to the shared list too.
		$this->assertSame( array(), $this->recall_as( $this->alice, array( 'include_shared' => true, 'topics' => array( 'other' ) ) )['shared_by_others'] );
		$this->assertSame( array( $bobs ), array_column( $this->recall_as( $this->alice, array( 'include_shared' => true, 'topics' => array( 'club' ) ) )['shared_by_others'], 'id' ) );
	}

	public function test_forget_removes_your_own_note(): void {
		$private = $this->save_as( $this->alice, array( 'text' => 'Private.' ) )['id'];
		$shared  = $this->save_as(
			$this->alice,
			array(
				'text'   => 'Shared.',
				'shared' => true,
			)
		)['id'];
		foreach ( array( $private, $shared ) as $id ) {
			$this->assertSame( array( 'forgotten' => true ), self::run_tool( 'forget', array( 'id' => $id ) ) );
			$this->assertNull( Stores::for( 'memory' )->get( $id ) );
		}
		$this->assertSame( array(), $this->recall_as( $this->alice )['notes'] );
	}

	public function test_forget_of_another_owners_note_is_not_found(): void {
		$missing = wp_generate_uuid4();
		wp_set_current_user( $this->bob );
		$gone = self::run_tool( 'forget', array( 'id' => $missing ) );
		$this->assertWPError( $gone );
		$this->assertSame( 'aiwm_memory_not_found', $gone->get_error_code() );

		foreach ( array( false, true ) as $shared ) {
			$id = $this->save_as(
				$this->alice,
				array(
					'text'   => 'Alice only.',
					'shared' => $shared,
				)
			)['id'];
			wp_set_current_user( $this->bob );
			$r = self::run_tool( 'forget', array( 'id' => $id ) );
			$this->assertWPError( $r );
			$this->assertSame( $gone->get_error_code(), $r->get_error_code() );
			$this->assertSame( $gone->get_error_message(), $r->get_error_message() );
			$this->assertSame( $gone->get_error_data(), $r->get_error_data() );
			$this->assertStringNotContainsString( $id, $r->get_error_message() );
			$this->assertSame( $this->alice, self::stored( $id )->owner, 'the note is untouched' );
			$kept = array_values( array_filter( $this->recall_as( $this->alice )['notes'], static fn( $n ) => $n['id'] === $id ) );
			$this->assertCount( 1, $kept, 'Alice still recalls it' );
			$this->assertSame( 'Alice only.', $kept[0]['text'] );
		}
	}

	public function test_forget_twice_or_with_a_bad_id_is_not_found(): void {
		$id = $this->save_as( $this->alice, array( 'text' => 'Once.' ) )['id'];
		$this->assertSame( array( 'forgotten' => true ), self::run_tool( 'forget', array( 'id' => $id ) ) );
		foreach ( array( $id, 'not-a-uuid', '' ) as $bad ) {
			$r = Tools::forget( array( 'id' => $bad ) );
			$this->assertWPError( $r, $bad );
			$this->assertSame( 'aiwm_memory_not_found', $r->get_error_code() );
		}
		$this->assertWPError( Tools::forget( array() ) );
		$this->assertWPError( Tools::forget( array( 'id' => 5 ) ) );
	}

	public function test_forget_is_described_by_cores_destructive_wording_at_consent(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( Features::OPTION, array( Features::switch_key( 'memory' ) => true ) );
		$client = Clients::register(
			array(
				'client_name'   => 'Example App',
				'redirect_uris' => array( 'https://claude.ai/api/mcp/auth_callback' ),
			)
		)['client_id'];
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$query = array(
			'client_id'             => $client,
			'redirect_uri'          => 'https://claude.ai/api/mcp/auth_callback',
			'response_type'         => 'code',
			'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', true ) ), '+/', '-_' ), '=' ),
			'code_challenge_method' => 'S256',
			'state'                 => 'x',
			'scope'                 => 'site',
			'resource'              => Metadata::resource_url(),
		);
		$page  = Consent::reply( 'GET', $query, array(), array(), $editor );
		$this->assertSame( 200, $page->status );

		// Core's wording is whatever it says for its own destructive tool, with the tool's label in front.
		preg_match_all( '/<li class="destructive">(.*?)<\/li>/', $page->body, $m );
		$by_label = array();
		foreach ( $m[1] as $line ) {
			$by_label[ html_entity_decode( $line ) ] = true;
		}
		$labels = array_column( wp_json_file_decode( dirname( __DIR__, 2 ) . '/tools/memory.tools.json', array( 'associative' => true ) )['tools'], 'label', 'name' );
		$core   = array_values( array_filter( array_keys( $by_label ), static fn( $l ) => str_starts_with( $l, 'Update draft post' ) ) );
		$this->assertCount( 1, $core, 'core shows its own destructive tool' );
		$suffix = substr( $core[0], strlen( 'Update draft post' ) );
		$this->assertArrayHasKey( $labels['ai-with-me-memory/forget'] . $suffix, $by_label );
		$this->assertArrayNotHasKey( $labels['ai-with-me-memory/save'] . $suffix, $by_label );
		$this->assertArrayNotHasKey( $labels['ai-with-me-memory/recall'] . $suffix, $by_label );
	}

	public function test_forget_when_the_store_cannot_answer_is_an_error_not_success(): void {
		$id = $this->save_as( $this->alice, array( 'text' => 'Stays.' ) )['id'];
		update_option( Stores::OPTION, array( Features::switch_key( 'memory' ) => 'no-such-store' ) );
		wp_set_current_user( $this->alice );
		$r = self::run_tool( 'forget', array( 'id' => $id ) );
		$this->assertWPError( $r );
		$this->assertNotSame( 'aiwm_memory_not_found', $r->get_error_code() );
		delete_option( Stores::OPTION );
		$this->assertSame( $this->alice, self::stored( $id )->owner );
	}

	/** Adds a test provider the way a plugin does, on the registration action, and selects it for memory. */
	private function use_provider( string $slug, string $class ): void {
		global $wp_current_filter;
		$providers = new ReflectionProperty( Stores::class, 'providers' );
		$providers->setAccessible( true );
		$fired = new ReflectionProperty( Stores::class, 'providers_fired' );
		$fired->setAccessible( true );
		$this->providers_before = array( $providers->getValue(), $fired->getValue() );
		$added = null;
		$hook  = static function () use ( &$added, $slug, $class ) {
			$added = Stores::add_provider( $slug, $class );
		};
		$fired->setValue( null, false );
		add_action( Stores::PROVIDER_ACTION, $hook );
		$wp_current_filter[] = 'plugins_loaded';
		try {
			Stores::register_providers();
		} finally {
			array_pop( $wp_current_filter );
			remove_action( Stores::PROVIDER_ACTION, $hook );
		}
		$this->assertTrue( $added, 'core refused the test provider' );
		update_option( Stores::OPTION, array( Features::switch_key( 'memory' ) => $slug ) );
	}

	private function use_failing_delete_store( bool|WP_Error $result ): void {
		$this->use_provider( 'ai-with-me-memory/failing-delete', Aiwm_Memory_Failing_Delete_Store::class );
		Aiwm_Memory_Failing_Delete_Store::$result = $result;
	}

	public function test_another_users_forget_over_mcp_is_refused_before_the_provider_deletes(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( Features::OPTION, array( Features::switch_key( 'memory' ) => true ) );
		$this->use_provider( 'ai-with-me-memory/spy', Aiwm_Memory_Spy_Store::class );
		Aiwm_Memory_Spy_Store::$writes = array();

		$saved = $this->mcp_call( $this->mcp_token( $this->alice, 'Alice App' ), 'ai-with-me-memory/save', array( 'text' => 'Alice only.' ) );
		$this->assertFalse( $saved['isError'], (string) wp_json_encode( $saved ) );
		$id = $saved['structuredContent']['id'];
		$this->mcp_tear_down();

		$bob_token = $this->mcp_token( $this->bob, 'Bob App' );
		$missing   = $this->mcp_call( $bob_token, 'ai-with-me-memory/forget', array( 'id' => wp_generate_uuid4() ) );
		$this->mcp_tear_down();
		$refused = $this->mcp_call( $bob_token, 'ai-with-me-memory/forget', array( 'id' => $id ) );
		$this->mcp_tear_down();

		$this->assertSame( array( 'put' ), array_column( Aiwm_Memory_Spy_Store::$writes, 'op' ), 'no delete reached the provider' );
		$this->assertTrue( $missing['isError'] );
		$this->assertTrue( $refused['isError'] );
		$this->assertSame( $missing, $refused, "another owner's note answers exactly as a missing id does" );
		$this->assertStringContainsString( 'No note with that id.', (string) wp_json_encode( $refused ) );
		$this->assertSame( $this->alice, self::stored( $id )->owner );
		$kept = array_values( array_filter( $this->recall_as( $this->alice )['notes'], static fn( $n ) => $n['id'] === $id ) );
		$this->assertCount( 1, $kept, 'Alice still recalls it' );

		// Bob's own save reaches the provider with Bob as the owner: the signed-in user is the only write owner.
		$bobs = $this->mcp_call( $bob_token, 'ai-with-me-memory/save', array( 'text' => 'Bob only.' ) );
		$this->assertFalse( $bobs['isError'], (string) wp_json_encode( $bobs ) );
		$writes = Aiwm_Memory_Spy_Store::$writes;
		$this->assertCount( 2, $writes );
		$this->assertSame( 'put', $writes[1]['op'] );
		$this->assertSame( $this->bob, $writes[1]['owner'] );
		$this->assertSame( $this->alice, $writes[0]['owner'] );
		$this->assertSame( array( $this->alice, $this->bob ), array_column( $writes, 'owner' ) );
	}

	public function test_forget_returns_the_error_when_delete_fails(): void {
		$id = $this->save_as( $this->alice, array( 'text' => 'Stays.' ) )['id'];
		$this->use_failing_delete_store( new WP_Error( 'aiwm_store_fault', 'The site\'s database did not answer.' ) );
		wp_set_current_user( $this->alice );
		$r = self::run_tool( 'forget', array( 'id' => $id ) );
		$this->assertWPError( $r );
		$this->assertSame( 'aiwm_store_fault', $r->get_error_code() );
	}

	public function test_forget_is_not_found_when_the_note_vanishes_before_delete(): void {
		$id = $this->save_as( $this->alice, array( 'text' => 'Gone.' ) )['id'];
		$this->use_failing_delete_store( false );
		wp_set_current_user( $this->alice );
		$r = self::run_tool( 'forget', array( 'id' => $id ) );
		$this->assertWPError( $r );
		$this->assertSame( 'aiwm_memory_not_found', $r->get_error_code() );
	}

	public function test_a_store_that_cannot_answer_is_an_error_not_an_empty_list(): void {
		update_option( Stores::OPTION, array( Features::switch_key( 'memory' ) => 'no-such-store' ) );
		wp_set_current_user( $this->alice );
		$this->assertWPError( self::run_tool( 'recall', array() ) );
		$this->assertWPError( self::run_tool( 'save', array( 'text' => 'x' ) ) );
	}

	public function test_only_signed_in_users_who_can_read_may_call(): void {
		wp_set_current_user( 0 );
		$this->assertWPError( self::run_tool( 'recall', array() ) );
		$this->assertWPError( self::run_tool( 'save', array( 'text' => 'x' ) ) );
		wp_set_current_user( $this->alice );
		$this->assertTrue( Tools::permission() );
	}

	public function test_registered_abilities_match_the_tools_file(): void {
		$file  = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/tools/memory.tools.json' ), true );
		$names = array_column( $file['tools'], 'name' );
		$this->assertSame( array( 'ai-with-me-memory/save', 'ai-with-me-memory/recall', 'ai-with-me-memory/forget' ), $names );
		$this->assertSame( array( 'memory' ), $file['features'] );

		foreach ( $file['tools'] as $tool ) {
			$ability = wp_get_ability( $tool['name'] );
			$this->assertInstanceOf( WP_Ability::class, $ability, $tool['name'] );
			$this->assertSame( 'memory', $tool['feature'] );
			$this->assertSame( Features::category( 'memory' ), $ability->get_category() );
			$this->assertSame( $tool['label'], $ability->get_label() );
			$this->assertSame( $tool['description'], $ability->get_description() );
			$this->assertSame( $tool['input_schema'], $ability->get_input_schema() );
			$this->assertSame( $tool['output_schema'], $ability->get_output_schema() );
			$this->assertSame( $tool['annotations'], $ability->get_meta()['annotations'] );
			$this->assertStringNotContainsString( "\u{2014}", (string) wp_json_encode( $tool, JSON_UNESCAPED_UNICODE ) );
		}

		$by = array_column( $file['tools'], null, 'name' );
		$this->assertSame(
			array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => false,
			),
			$by['ai-with-me-memory/save']['annotations']
		);
		$this->assertSame(
			array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			$by['ai-with-me-memory/recall']['annotations']
		);

		$this->assertSame(
			array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			),
			$by['ai-with-me-memory/forget']['annotations']
		);

		// The caps the AI is shown are the caps Note enforces.
		$save = $by['ai-with-me-memory/save']['input_schema'];
		$this->assertSame( array( 'text' ), $save['required'] );
		$this->assertSame( Note::MAX_TEXT, $save['properties']['text']['maxLength'] );
		$this->assertSame( Note::MAX_TOPICS, $save['properties']['topics']['maxItems'] );
		$this->assertSame( Note::MAX_TOPIC, $save['properties']['topics']['items']['maxLength'] );
		$recall = $by['ai-with-me-memory/recall'];
		$this->assertSame( Note::MAX_RECALL, $recall['input_schema']['properties']['limit']['maximum'] );
		$this->assertSame( Note::MAX_WORDS_LENGTH, $recall['input_schema']['properties']['words']['maxLength'] );
		$this->assertTrue( $by['ai-with-me-memory/forget']['output_schema']['properties']['forgotten']['const'] );
		$this->assertSame( array( 'type' => 'integer' ), $recall['output_schema']['properties']['shared_by_others']['items']['properties']['by_id'] );
		$this->assertStringContainsString( 'by_id', $recall['description'] );
		$this->assertStringContainsString( 'notes may have been saved through a different app', $recall['description'] );

		wp_set_current_user( $this->alice );
		$this->assertWPError( self::run_tool( 'recall', array( 'words' => str_repeat( 'a', Note::MAX_WORDS_LENGTH + 1 ) ) ) );
	}
}
