<?php
/**
 * A tables store that breaks on demand: its export throws part-way, and its delete reports "not there" without
 * deleting. Installed as a provider through reflection, as core's StoresTest does.
 *
 * @package AIWithMeMemory
 */

use AIWithMe\Store\Provider;
use AIWithMe\Store\Record;
use AIWithMe\Store\StoreFault;
use AIWithMe\Store\Stores;
use AIWithMe\Store\TablesStore;

class Aiwm_Memory_Faulty_Store implements Provider {

	public const NAME = 'faulty';

	/** Records export yields before it throws, or null to never throw. */
	public static ?int $fault_after = null;

	/** Whether delete leaves the record and returns false. */
	public static bool $delete_misses = false;

	private TablesStore $inner;

	public function __construct( string $scope, array $fields, bool $read_only ) {
		$this->inner = new TablesStore( $scope, $fields, $read_only );
	}

	/** Makes the feature with this scope use this provider; returns the previous provider list, for restore(). */
	public static function install( string $scope ): array {
		$p      = new ReflectionProperty( Stores::class, 'providers' );
		$before = $p->getValue();
		$p->setValue( null, $before + array( self::NAME => self::class ) );
		update_option( Stores::OPTION, array( $scope => self::NAME ) );
		return $before;
	}

	public static function restore( array $providers ): void {
		( new ReflectionProperty( Stores::class, 'providers' ) )->setValue( null, $providers );
		delete_option( Stores::OPTION );
		self::$fault_after   = null;
		self::$delete_misses = false;
	}

	public function put( Record $r ): bool|WP_Error {
		return $this->inner->put( $r );
	}

	public function get( string $id ): Record|null|WP_Error {
		return $this->inner->get( $id );
	}

	public function query( array $where, int $limit ): array|WP_Error {
		return $this->inner->query( $where, $limit );
	}

	public function delete( string $id ): bool|WP_Error {
		return self::$delete_misses ? false : $this->inner->delete( $id );
	}

	public function count( array $where ): int|WP_Error {
		return $this->inner->count( $where );
	}

	public function export(): iterable|WP_Error {
		$n = 0;
		foreach ( $this->inner->export() as $r ) {
			if ( null !== self::$fault_after && $n++ >= self::$fault_after ) {
				throw new StoreFault( 'The store stopped answering.' );
			}
			yield $r;
		}
	}

	public function import( iterable $records ): array|WP_Error {
		return $this->inner->import( $records );
	}

	public function read_only(): bool {
		return $this->inner->read_only();
	}

	public static function purge_scope( string $scope ): int|WP_Error {
		return TablesStore::purge_scope( $scope );
	}

	public static function purge_owner( int $owner ): int|WP_Error {
		return TablesStore::purge_owner( $owner );
	}
}
