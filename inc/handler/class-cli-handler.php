<?php
/**
 * CLI_Handler class file.
 *
 * @package AI_Logger
 */

namespace AI_Logger\Handler;

use AI_Logger\Record;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Logger;
use Monolog\LogRecord;

/**
 * WP-CLI Handler to pipe logs to the wp-cli output.
 */
class CLI_Handler extends AbstractProcessingHandler {
	/**
	 * Write a log to the wp-cli.
	 *
	 * Uses the WP-CLI method that fits the level, so `--debug` and `--quiet` work
	 * and problems go to STDERR.
	 *
	 * @link https://github.com/php-fig/log/blob/master/Psr/Log/AbstractLogger.php
	 *
	 * @param array|LogRecord $record Log Record.
	 */
	protected function write( array|LogRecord $record ): void {
		$record = Record::to_array( $record );

		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		if ( empty( $record['level'] ) || empty( $record['message'] ) || empty( $record['level_name'] ) ) {
			return;
		}

		$message = "Logger [{$record['level_name']}]: {$record['message']}";

		if ( $record['level'] >= Logger::ERROR ) {
			// Print the error without stopping the script: a logged error is
			// often one failed item in a longer run.
			\WP_CLI::error( $message, false );
		} elseif ( $record['level'] >= Logger::WARNING ) {
			\WP_CLI::warning( $message );
		} elseif ( $record['level'] >= Logger::INFO ) {
			\WP_CLI::log( $message );
		} else {
			\WP_CLI::debug( $message, 'ai-logger' );
		}
	}
}
