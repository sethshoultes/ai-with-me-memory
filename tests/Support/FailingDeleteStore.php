<?php
/**
 * A store provider whose reads and writes are the default tables store's, and whose delete() answers with $result.
 *
 * @package AIWithMeMemory
 */

use AIWithMe\Store\Provider;
use AIWithMe\Store\Record;
use AIWithMe\Store\TablesStore;

class Aiwm_Memory_Failing_Delete_Store implements Provider {

	/** What delete() returns: a WP_Error, or false for a record that was already gone. */
	public static bool|WP_Error $result = false;

	private TablesStore $real;

	public function __construct( string $scope, array $fields, bool $read_only ) {
		$this->real = new TablesStore( $scope, $fields, $read_only );
	}

	public function put( Record $r ): bool|WP_Error {
		return $this->real->put( $r );
	}

	public function get( string $id ): Record|null|WP_Error {
		return $this->real->get( $id );
	}

	public function query( array $where, int $limit ): array|WP_Error {
		return $this->real->query( $where, $limit );
	}

	public function delete( string $id ): bool|WP_Error {
		return self::$result;
	}

	public function count( array $where ): int|WP_Error {
		return $this->real->count( $where );
	}

	public function export(): iterable|WP_Error {
		return $this->real->export();
	}

	public function import( iterable $records ): array|WP_Error {
		return $this->real->import( $records );
	}

	public function read_only(): bool {
		return $this->real->read_only();
	}

	public static function purge_scope( string $scope ): int|WP_Error {
		return TablesStore::purge_scope( $scope );
	}

	public static function purge_owner( int $owner ): int|WP_Error {
		return TablesStore::purge_owner( $owner );
	}
}
