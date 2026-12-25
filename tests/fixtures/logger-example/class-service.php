<?php
/**
 * phpcs:disable
 */

namespace Logger_Example;

use RuntimeException;

class Service {
	public function rest() {
		return $this->import( 'REST request' );
	}

	public function import( string $source ): bool {
		write_log( $source, [ 'source' => $source ] );

		return true;
	}

	/**
	 * The plugin's request goes through WordPress, which calls the plugin again.
	 */
	public function http() {
		return is_array( wp_remote_get( 'https://example.com/logger-example' ) );
	}

	/**
	 * Another plugin listens to this plugin.
	 */
	public function hook() {
		do_action( 'logger_example_imported', 12 );

		return true;
	}

	public function nested() {
		return apply_filters( 'logger_example_title', 'Title' );
	}

	public function save() {
		$post_id = wp_insert_post( [ 'post_title' => 'Logger example' ] );

		return (bool) wp_delete_post( $post_id, true );
	}

	public function closure() {
		return array_map(
			function ( int $item ): int {
				write_log( 'closure' );

				return $item;
			},
			[ 1 ]
		);
	}

	public function package() {
		return ( new \Acme\Importer( fn ( string $item ) => write_log( 'package callback', [ 'item' => $item ] ) ) )->run( [ 'one' ] );
	}

	public function exception() {
		try {
			throw new RuntimeException( 'The import failed.' );
		} catch ( RuntimeException $e ) {
			write_log( 'caught exception', [ 'exception' => $e ] );
		}

		return true;
	}
}
