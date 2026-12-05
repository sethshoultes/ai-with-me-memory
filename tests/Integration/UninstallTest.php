<?php
/**
 * Deleting the plugin removes memory's records through core's store, and nothing else's.
 *
 * @package AIWithMeMemory
 */

use AIWithMe\Features;
use AIWithMe\Schema;
use AIWithMe\Store\Record;
use AIWithMe\Store\Stores;
use AIWithMe\Store\TablesStore;
use AIWithMeMemory\Plugin;
use AIWithMeMemory\Tools;

class UninstallTest extends WP_UnitTestCase {

	/**
	 * In its own process: uninstall defines WP_UNINSTALL_PLUGIN, and it runs on a request that never touched the
	 * abilities registry.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_uninstall_purges_memorys_records_and_leaves_other_features_alone(): void {
		Schema::install();
		$root  = dirname( __DIR__, 2 );
		$scope = Stores::scope( $root . '/ai-with-me-memory.php', Tools::FEATURE );
		$user  = self::factory()->user->create();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$mine  = new TablesStore( $scope, array(), false );
		$mine->put( new Record( wp_generate_uuid4(), $user, array( 'shared' => false ), 'Goes.', $now, $now ) );
		$other = new TablesStore( 'other/other.php|notes', array(), false );
		$other->put( new Record( wp_generate_uuid4(), $user, array(), 'Stays.', $now, $now ) );
		update_option( Plugin::NOTICE_OPTION, '1' );
		$this->assertFalse( ( new ReflectionProperty( Features::class, 'fired' ) )->getValue(), 'control: no feature registered yet' );

		define( 'WP_UNINSTALL_PLUGIN', 'ai-with-me-memory/ai-with-me-memory.php' );
		include $root . '/uninstall.php';

		$this->assertSame( 0, $mine->count( array() ) );
		$this->assertSame( 1, $other->count( array() ) );
		$this->assertFalse( get_option( Plugin::NOTICE_OPTION ) );
		wp_get_abilities();
		$this->assertSame( Features::switch_key( Tools::FEATURE ), $scope, 'uninstall purged the scope the feature writes to' );
	}
}
