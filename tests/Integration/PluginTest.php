<?php
/**
 * The add-on's scaffold: it registers the memory feature on contract 2, off, and stands down on an older core.
 *
 * @package AIWithMeMemory
 */

use AIWithMe\Features;
use AIWithMeMemory\Plugin;

class PluginTest extends WP_UnitTestCase {

	/** @return array<string,mixed>|null The accepted memory feature, or null. */
	private static function memory(): ?array {
		foreach ( Features::all() as $feature ) {
			if ( 'memory' === $feature['id'] ) {
				return $feature;
			}
		}
		return null;
	}

	public function test_feature_registers_on_contract_2(): void {
		$this->assertSame( 2, Features::CONTRACT );
		$memory = self::memory();
		$this->assertNotNull( $memory, 'core accepted the memory feature' );
		$this->assertSame( 'Memory', $memory['label'] );
		$this->assertSame( 'Save notes, find them again, and forget them, on this site.', $memory['consent'] );
		$this->assertSame( 'ai-with-me-memory/ai-with-me-memory.php', $memory['provider'] );
		$this->assertSame(
			array(
				'topics' => 'list',
				'about'  => 'int',
				'shared' => 'bool',
				'source' => 'string',
			),
			Features::store_fields( 'memory' )
		);
	}

	public function test_memory_registered_its_update_checker(): void {
		$this->assertTrue( method_exists( '\AIWithMe\Updates\Checker', 'register_for' ), 'the pinned core has the registration method' );
		$this->assertSame( 'ai-with-me-memory/ai-with-me-memory.php', plugin_basename( AIWM_MEMORY_FILE ) );
		// Core registers a slug once, so a refusal here means Memory already holds it.
		$this->assertFalse(
			\AIWithMe\Updates\Checker::register_for( AIWM_MEMORY_FILE, 'ai-with-me-memory', 'https://ai-with-me.com/updates/ai-with-me-memory.json' ),
			'Memory registered itself on plugins_loaded'
		);
	}

	public function test_feature_starts_off(): void {
		$this->assertNotNull( self::memory() );
		$this->assertFalse( Features::is_on( 'memory' ), 'only core features start on; an administrator switches this one on' );
	}

	public function test_older_core_gets_a_notice_and_no_feature(): void {
		foreach ( array( null, 1 ) as $contract ) {
			$this->assertNotNull( Plugin::problem( $contract ), 'a core with contract ' . var_export( $contract, true ) . ' is refused' );
		}
		$this->assertNull( Plugin::problem( 2 ) );

		// hook() on an older core hooks a notice and not the registration.
		remove_all_actions( 'aiwm_register_features' );
		remove_all_actions( 'admin_notices' );
		Plugin::hook( 1 );
		$this->assertFalse( has_action( 'aiwm_register_features' ), 'no registration is hooked' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		do_action( 'admin_notices' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'needs AI With Me 0.2.0 or newer', $html );
	}

	public function test_core_contract_is_read_from_the_loaded_core(): void {
		$this->assertSame( Features::CONTRACT, Plugin::core_contract() );
	}

	/** What the activation notice prints for $role now. */
	private static function notice_as( string $role ): string {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
		ob_start();
		Plugin::activation_notice();
		return (string) ob_get_clean();
	}

	public function test_activation_notice_links_to_the_switch_once_for_administrators(): void {
		$this->assertSame( 10, has_action( 'activate_ai-with-me-memory/ai-with-me-memory.php', array( Plugin::class, 'activate' ) ) );
		$this->assertSame( 10, has_action( 'admin_notices', array( Plugin::class, 'activation_notice' ) ) );
		$this->assertSame( '', self::notice_as( 'administrator' ), 'nothing before activation' );

		Plugin::activate();
		$this->assertSame( '', self::notice_as( 'editor' ), 'only those who can switch features see it' );
		$html = self::notice_as( 'administrator' );
		$this->assertStringContainsString( 'Memory starts off', $html );
		$this->assertSame( 'ai-with-me-connections', \AIWithMe\Admin\Connections::SLUG, 'the screen with the feature switches' );
		$this->assertStringContainsString( 'href="' . esc_url( admin_url( 'options-general.php?page=ai-with-me-connections' ) ) . '"', $html );
		$this->assertSame( '', self::notice_as( 'administrator' ), 'shown once' );
	}

	public function test_no_activation_notice_when_memory_is_already_on(): void {
		update_option( Features::OPTION, array( Features::switch_key( 'memory' ) => true ) );
		Plugin::activate();
		$this->assertSame( '', self::notice_as( 'administrator' ) );
		update_option( Features::OPTION, array() );
		$this->assertSame( '', self::notice_as( 'administrator' ), 'and it is not kept for later' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_no_activation_notice_when_on_even_before_the_abilities_registry_is_touched(): void {
		update_option( Features::OPTION, array( 'ai-with-me-memory/ai-with-me-memory.php|memory' => true ) );
		Plugin::activate();
		$this->assertFalse( ( new ReflectionProperty( Features::class, 'fired' ) )->getValue(), 'control: an admin page load has not registered features' );
		$this->assertSame( '', self::notice_as( 'administrator' ) );
	}
}
