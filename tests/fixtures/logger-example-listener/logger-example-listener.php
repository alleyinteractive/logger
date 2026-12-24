<?php
/**
 * Plugin Name: Logger Example Listener
 * Description: Listens to the hooks of Logger Example.
 *
 * phpcs:disable
 */

namespace Logger_Example_Listener;

function log_import( int $count ): void {
	\Logger_Example\write_log( 'hook of another plugin', [ 'count' => $count ] );
}

function filter_title( string $title ): string {
	do_action( 'logger_example_title_changed', $title );

	return $title;
}

function log_title(): void {
	\Logger_Example\write_log( 'nested hooks' );
}

add_action( 'logger_example_imported', __NAMESPACE__ . '\log_import' );
add_filter( 'logger_example_title', __NAMESPACE__ . '\filter_title' );
add_action( 'logger_example_title_changed', __NAMESPACE__ . '\log_title' );
