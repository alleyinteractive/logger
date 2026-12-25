<?php
/**
 * Plugin Name: Logger Example
 * Description: Writes logs from different kinds of requests, to test their backtraces.
 *
 * phpcs:disable
 */

namespace Logger_Example;

use AI_Logger\Handler\Post_Handler;
use Exception;

require_once __DIR__ . '/class-service.php';
require_once __DIR__ . '/third-party/acme/importer/importer.php';

function write_log( string $message, array $context = [] ): void {
	// Logger prints logs instead of saving them in WP-CLI, so choose the handler.
	ai_logger()->with_handlers( [ new Post_Handler() ] )->warning( "Example: {$message}", [ 'context' => 'logger-example' ] + $context );
}

function register_routes(): void {
	foreach ( [ 'rest', 'http', 'hook', 'nested', 'save', 'closure', 'package', 'exception' ] as $example ) {
		register_rest_route(
			'logger-example/v1',
			"/{$example}",
			[
				'methods'             => 'GET',
				'callback'            => [ new Service(), $example ],
				'permission_callback' => fn () => current_user_can( 'manage_options' ),
			]
		);
	}
}

function log_http_request( mixed $response, array $args, string $url ): mixed {
	if ( 'https://example.com/logger-example' !== $url ) {
		return $response;
	}

	write_log( 'HTTP request', [ 'url' => $url ] );

	// Don't send the request.
	return [ 'response' => [ 'code' => 200 ], 'body' => '', 'headers' => [], 'cookies' => [] ];
}

function log_saved_post( int $post_id, \WP_Post $post ): void {
	if ( 'Logger example' === $post->post_title ) {
		write_log( 'saved post', [ 'post_id' => $post_id ] );
	}
}

function run_cron(): void {
	( new Service() )->import( 'cron event' );
}

function run_ajax(): void {
	( new Service() )->import( 'admin-ajax request' );
	wp_send_json_success();
}

/**
 * Write an example log from WP-CLI.
 */
function run_command(): void {
	( new Service() )->import( 'WP-CLI command' );
}

add_action( 'rest_api_init', __NAMESPACE__ . '\register_routes' );
add_filter( 'pre_http_request', __NAMESPACE__ . '\log_http_request', 10, 3 );
add_action( 'save_post', __NAMESPACE__ . '\log_saved_post', 10, 2 );
add_action( 'logger_example_cron', __NAMESPACE__ . '\run_cron' );
add_action( 'wp_ajax_logger_example', __NAMESPACE__ . '\run_ajax' );

if ( defined( 'WP_CLI' ) && WP_CLI && method_exists( 'WP_CLI', 'add_command' ) ) {
	\WP_CLI::add_command( 'logger-example', __NAMESPACE__ . '\run_command' );
}
