<?php
/**
 * A store provider that is the default tables store, and records the owner of every record put and every id deleted.
 *
 * @package AIWithMeMemory
 */

use AIWithMe\Store\Provider;
use AIWithMe\Store\Record;
use AIWithMe\Store\TablesStore;

class Aiwm_Memory_Spy_Store implements Provider {

	/** @var array<int,array{op: string, id: string, owner?: int}> Every put and delete, in order. */
	public static array $writes = array();

	private TablesStore $real;

	public function __construct( string $scope, array $fields, bool $read_only ) {
		$this->real = new TablesStore( $scope, $fields, $read_only );
	}

	public function put( Record $r ): bool|WP_Error {
		self::$writes[] = array(
			'op'    => 'put',
			'id'    => $r->id,
			'owner' => $r->owner,
		);
		return $this->real->put( $r );
	}

	public function get( string $id ): Record|null|WP_Error {
		return $this->real->get( $id );
	}

	public function query( array $where, int $limit ): array|WP_Error {
		return $this->real->query( $where, $limit );
	}

	public function delete( string $id ): bool|WP_Error {
		self::$writes[] = array(
			'op' => 'delete',
			'id' => $id,
		);
		return $this->real->delete( $id );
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
