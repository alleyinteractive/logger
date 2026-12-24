<?php
/**
 * A package that calls the code of the site.
 *
 * phpcs:disable
 */

namespace Acme;

class Importer {
	public function __construct( private \Closure $callback ) {}

	public function run( array $items ): bool {
		foreach ( $items as $item ) {
			$this->import( $item );
		}

		return true;
	}

	private function import( string $item ): void {
		call_user_func( $this->callback, $item );
	}
}
