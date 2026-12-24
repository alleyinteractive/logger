<?php
/**
 * CLI class file.
 *
 * @package AI_Logger
 */

namespace AI_Logger;

use AI_Logger\Handler\Post_Handler;
use DateTimeInterface;
use Monolog\Logger;
use Psr\Log\LogLevel;
use WP_CLI;

// phpcs:disable WordPressVIPMinimum.Classes.RestrictedExtendClasses.wp_cli

if ( ! class_exists( 'WP_CLI_Command' ) ) {
	return;
}

/**
 * AI_Logger CLI Command
 *
 * Cannot extend `WPCOM_VIP_CLI_Command` since this plugin can run
 * outside the context of a VIP site.
 */
final class CLI {
	/**
	 * Number of logs to read at a time.
	 *
	 * @var int
	 */
	private const READ_BATCH_SIZE = 100;

	/**
	 * Fields a log can be displayed with.
	 *
	 * @var string[]
	 */
	private const FIELDS = [ 'id', 'level', 'message', 'context', 'timestamp', 'channel', 'url', 'user', 'data' ];

	/**
	 * Fields displayed by default.
	 *
	 * @var string
	 */
	private const DEFAULT_FIELDS = 'id,level,message,context,timestamp';

	/**
	 * Constructor.
	 */
	public function __construct() {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}

		WP_CLI::add_command( 'ai-logger list', [ $this, 'list_logs' ] );
		WP_CLI::add_command( 'ai-logger get', [ $this, 'get' ] );
		WP_CLI::add_command( 'ai-logger delete', [ $this, 'delete' ] );
		WP_CLI::add_command( 'ai-logger cleanup', [ $this, 'cleanup' ] );
		WP_CLI::add_command( 'ai-logger generate', [ $this, 'generate' ] );

		// Names from before 3.0.
		WP_CLI::add_command( 'ai-logger display', [ $this, 'display' ] );
		WP_CLI::add_command( 'ai-logger display-object', [ $this, 'display_object' ] );
		WP_CLI::add_command( 'ai-logger generate-for-object', [ $this, 'generate_for_object' ] );
	}

	/**
	 * List logs, newest first.
	 *
	 * Lists the site's logs, or the logs saved to one post or term.
	 *
	 * ## OPTIONS
	 *
	 * [--post=<id>]
	 * : List the logs saved to this post.
	 *
	 * [--term=<id>]
	 * : List the logs saved to this term.
	 *
	 * [--meta-key=<key>]
	 * : Meta key of the logs saved to the post or term.
	 * ---
	 * default: log
	 * ---
	 *
	 * [--level=<levels>]
	 * : Only list logs with one of these levels, separated by commas.
	 *
	 * [--log-context=<slugs>]
	 * : Only list logs with one of these contexts, separated by commas.
	 *
	 * [--after=<date>]
	 * : Only list logs written after this date, in the site's timezone. Accepts
	 * dates such as "2026-01-31 14:00" and "2 hours ago".
	 *
	 * [--before=<date>]
	 * : Only list logs written before this date.
	 *
	 * [--count=<number>]
	 * : Number of logs to list, or -1 for all of them.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--offset=<number>]
	 * : Number of logs to skip.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--fields=<fields>]
	 * : Fields to list, separated by commas: id, level, message, context,
	 * timestamp, channel, url, user and data.
	 * ---
	 * default: id,level,message,context,timestamp
	 * ---
	 *
	 * [--format=<format>]
	 * : How to print the logs.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # List the last 50 logs.
	 *     $ wp ai-logger list
	 *
	 *     # List errors from the last two hours.
	 *     $ wp ai-logger list --level=error,critical --after="2 hours ago"
	 *
	 *     # List the logs saved to post 123.
	 *     $ wp ai-logger list --post=123
	 *
	 *     # Save 5,000 logs with their data to a file.
	 *     $ wp ai-logger list --count=5000 --fields=id,message,url,data --format=json > logs.json
	 *
	 * @param array $args Arguments for the command.
	 * @param array $assoc_args Associated flags for the command.
	 */
	public function list_logs( $args, $assoc_args ): void {
		$fields = $this->get_fields( $assoc_args );
		$format = $assoc_args['format'] ?? 'table';

		foreach ( [ 'after', 'before' ] as $bound ) {
			if ( isset( $assoc_args[ $bound ] ) && false === strtotime( $assoc_args[ $bound ] ) ) {
				WP_CLI::error( "--{$bound} is not a date: {$assoc_args[ $bound ]}" );
			}
		}

		[ $type, $object_id ] = $this->get_object( $assoc_args );

		if ( $type ) {
			$logs = $this->get_object_logs( $type, $object_id, $assoc_args );
			// Logs saved to a post or term have no ID of their own.
			$fields = array_values( array_diff( $fields, [ 'id' ] ) );
		} else {
			$logs = $this->get_log_ids( $assoc_args );
		}

		if ( empty( $logs ) && 'table' === $format ) {
			WP_CLI::log( 'No logs found.' );

			return;
		}

		WP_CLI\Utils\format_items(
			$format,
			$type || 'count' === $format ? $logs : $this->read_logs( $logs, $fields ),
			$fields
		);
	}

	/**
	 * Get one log, with its data.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Log ID.
	 *
	 * [--field=<field>]
	 * : Only print this field.
	 *
	 * [--fields=<fields>]
	 * : Fields to print, separated by commas. Defaults to all of them.
	 *
	 * [--format=<format>]
	 * : How to print the log.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - markdown
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Get a log.
	 *     $ wp ai-logger get 123
	 *
	 *     # Get only the data of a log, as JSON.
	 *     $ wp ai-logger get 123 --field=data --format=json
	 *
	 *     # Get a log for a ticket or a coding agent.
	 *     $ wp ai-logger get 123 --format=markdown
	 *
	 * @param array $args Arguments for the command.
	 * @param array $assoc_args Associated flags for the command.
	 */
	public function get( $args, $assoc_args ): void {
		$log_id = $this->get_log_id( $args[0] );
		$record = get_post_meta( $log_id, '_logger_record', true );

		if ( empty( $record ) || ! is_array( $record ) ) {
			WP_CLI::error( "Log {$log_id} has no data." );
		}

		$view = new Log_View( $record );

		if ( 'markdown' === ( $assoc_args['format'] ?? '' ) ) {
			WP_CLI::line( $view->to_markdown( admin_url( "post.php?post={$log_id}&action=edit" ) ) );

			return;
		}

		$row = $this->get_row( $record, $log_id ) + [
			'backtrace' => array_map( Log_View::describe_step( ... ), $view->backtrace() ),
		];

		$formatter = new WP_CLI\Formatter( $assoc_args, array_keys( $row ) );
		$formatter->display_item( $row );
	}

	/**
	 * Delete logs by ID.
	 *
	 * Deleted logs can't be restored. To delete old logs, use
	 * `wp ai-logger cleanup`.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more log IDs.
	 *
	 * ## EXAMPLES
	 *
	 *     # Delete two logs.
	 *     $ wp ai-logger delete 123 124
	 *
	 * @param array $args Arguments for the command.
	 */
	public function delete( $args ): void {
		// Check every ID first, so a typo doesn't leave the work half done.
		$log_ids = array_unique( array_map( $this->get_log_id( ... ), $args ) );
		$deleted = 0;

		foreach ( $log_ids as $log_id ) {
			wp_delete_post( $log_id, true );

			if ( get_post( $log_id ) ) {
				WP_CLI::warning( "Log {$log_id} couldn't be deleted." );
			} else {
				$deleted++;
			}
		}

		if ( count( $log_ids ) !== $deleted ) {
			WP_CLI::error( "Deleted: {$deleted}. Skipped: " . ( count( $log_ids ) - $deleted ) . '.' );
		}

		WP_CLI::success( "Deleted: {$deleted}." );
	}

	/**
	 * Generate example logs (used for development).
	 *
	 * Generates logs for the site, or saves them to one post or term.
	 *
	 * ## OPTIONS
	 *
	 * [--post=<id>]
	 * : Save the logs to this post.
	 *
	 * [--term=<id>]
	 * : Save the logs to this term.
	 *
	 * [--meta-key=<key>]
	 * : Meta key to save the logs to the post or term with.
	 * ---
	 * default: log
	 * ---
	 *
	 * [--count=<number>]
	 * : Number of logs to generate.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--log-context=<name>]
	 * : Context for the logs.
	 * ---
	 * default: wp-cli generator
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Generate 100 logs.
	 *     $ wp ai-logger generate --count=100
	 *
	 *     # Save five logs to post 123.
	 *     $ wp ai-logger generate --post=123 --count=5
	 *
	 * @param array $args Arguments for the command.
	 * @param array $assoc_args Associated flags for the command.
	 */
	public function generate( $args, $assoc_args ): void {
		$count    = $this->get_number( $assoc_args, 'count', 20 );
		$meta_key = $assoc_args['meta-key'] ?? 'log';

		[ $type, $object_id ] = $this->get_object( $assoc_args );

		$handler = match ( $type ) {
			'post'  => new Handler\Post_Meta_Handler( $object_id, $meta_key ),
			'term'  => new Handler\Term_Meta_Handler( $object_id, $meta_key ),
			default => new Post_Handler(),
		};

		$this->generate_logs(
			$type ? new Logger( 'Log Generator', [ $handler ] ) : ai_logger()->with_handlers( [ $handler ] ),
			$count,
			[
				'context'      => $assoc_args['log-context'] ?? 'wp-cli generator',
				'example_data' => [
					'key'   => 'value',
					'key_2' => 'value_2',
					'key_3' => [
						'key' => 'value',
					],
				],
			]
		);

		WP_CLI::success( "Generated {$count} log entries" . ( $type ? " for {$type} {$object_id}" : '' ) . '.' );
	}

	/**
	 * Deprecated. Use `wp ai-logger list`.
	 *
	 * @param array $args Arguments for the command.
	 * @param array $assoc_args Associated flags for the command.
	 */
	public function display( $args, $assoc_args ): void {
		WP_CLI::warning( '`wp ai-logger display` is deprecated. Use `wp ai-logger list`.' );

		$this->list_logs( [], $assoc_args + [ 'fields' => 'level,message,context,timestamp' ] );
	}

	/**
	 * Deprecated. Use `wp ai-logger list --post=<id>` or `--term=<id>`.
	 *
	 * @param array $args Arguments for the command.
	 * @param array $assoc_args Associated flags for the command.
	 */
	public function display_object( $args, $assoc_args ): void {
		WP_CLI::warning( '`wp ai-logger display-object` is deprecated. Use `wp ai-logger list --post=<id>` or `--term=<id>`.' );

		$this->list_logs( [], $this->get_object_flags( $args, $assoc_args ) + [ 'count' => '-1' ] );
	}

	/**
	 * Deprecated. Use `wp ai-logger generate --post=<id>` or `--term=<id>`.
	 *
	 * @param array $args Arguments for the command.
	 * @param array $assoc_args Associated flags for the command.
	 */
	public function generate_for_object( $args, $assoc_args ): void {
		WP_CLI::warning( '`wp ai-logger generate-for-object` is deprecated. Use `wp ai-logger generate --post=<id>` or `--term=<id>`.' );

		$this->generate( [], $this->get_object_flags( $args, $assoc_args ) );
	}

	/**
	 * Delete expired logs, oldest first.
	 *
	 * Logs expire after 7 days, unless the site changes it with the
	 * `ai_logger_garbage_collector_max_age` filter. Preview a cleanup with
	 * `--dry-run`: deleted logs can't be restored.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Show how many logs would be deleted, without deleting them.
	 *
	 * [--max-age[=<days>]]
	 * : Delete logs older than this many days, instead of the site's setting.
	 *
	 * [--log-context[=<slugs>]]
	 * : Only delete logs with one of these contexts, separated by commas.
	 *
	 * [--level[=<levels>]]
	 * : Only delete logs with one of these levels, separated by commas.
	 *
	 * [--limit[=<number>]]
	 * : Stop after deleting this many logs.
	 *
	 * [--batch-size=<number>]
	 * : Number of logs to delete at a time.
	 * ---
	 * default: 1000
	 * ---
	 *
	 * [--sleep=<seconds>]
	 * : Seconds to pause between batches, to give the database a rest.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--fast]
	 * : Delete directly from the database. Much faster for a large backlog, but
	 * other plugins aren't told about each deleted log. Don't use it if a plugin
	 * must react to deleted logs, or keeps some of them from being deleted.
	 *
	 * ## EXAMPLES
	 *
	 *     # See how many logs would be deleted.
	 *     $ wp ai-logger cleanup --dry-run
	 *
	 *     # Delete expired logs, pausing for a second between batches of 500.
	 *     $ wp ai-logger cleanup --batch-size=500 --sleep=1
	 *
	 *     # Clear a backlog of millions of logs.
	 *     $ wp ai-logger cleanup --fast --sleep=1
	 *
	 *     # Delete debug and info logs older than a day.
	 *     $ wp ai-logger cleanup --level=debug,info --max-age=1
	 *
	 * @param array $args Arguments for the command.
	 * @param array $assoc_args Associated flags for the command.
	 */
	public function cleanup( $args, $assoc_args ): void {
		// WP-CLI ignores a flag whose value was forgotten, and would delete more than
		// intended. The options above accept it, so that it can be refused here.
		foreach ( [ 'max-age', 'log-context', 'level', 'limit' ] as $flag ) {
			if ( true === ( $assoc_args[ $flag ] ?? null ) ) {
				WP_CLI::error( "--{$flag} needs a value." );
			}
		}

		$options = [
			'batch_size' => $this->get_number( $assoc_args, 'batch-size', 1000, 1 ),
			'contexts'   => $this->get_list( $assoc_args, 'log-context' ),
			'fast'       => WP_CLI\Utils\get_flag_value( $assoc_args, 'fast', false ),
			'levels'     => $this->get_list( $assoc_args, 'level' ),
			'limit'      => isset( $assoc_args['limit'] ) ? $this->get_number( $assoc_args, 'limit', 0, 1 ) : 0,
			'max_age'    => isset( $assoc_args['max-age'] ) ? $this->get_number( $assoc_args, 'max-age', 0 ) : null,
			'sleep'      => $this->get_number( $assoc_args, 'sleep', 0 ),
		];

		$total = AI_Logger_Garbage_Collector::count_expired( $options );

		if ( WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false ) ) {
			WP_CLI::success( "Dry run: {$total} expired logs would be deleted." );

			return;
		}

		$progress = WP_CLI\Utils\make_progress_bar( 'Deleting expired logs', $total );
		$result   = AI_Logger_Garbage_Collector::delete_expired(
			$options,
			fn ( int $handled ) => $progress->tick( $handled )
		);

		$progress->finish();

		$skipped = count( $result['skipped'] );

		if ( $skipped > 0 ) {
			WP_CLI::warning(
				sprintf(
					"%d logs couldn't be deleted: %s%s",
					$skipped,
					implode( ', ', array_slice( $result['skipped'], 0, 20 ) ),
					$skipped > 20 ? '…' : ''
				)
			);
		}

		WP_CLI::success( "Cleanup complete. Deleted: {$result['deleted']}. Skipped: {$skipped}." );
	}

	/**
	 * Get the IDs of the site's logs that match the flags.
	 *
	 * @param array $assoc_args Associated flags for the command.
	 * @return int[]
	 */
	private function get_log_ids( array $assoc_args ): array {
		$date_query = array_intersect_key( $assoc_args, array_flip( [ 'after', 'before' ] ) );
		$tax_query  = [];

		foreach (
			[
				'log-context' => Post_Handler::TAXONOMY_LOG_CONTEXT,
				'level'       => Post_Handler::TAXONOMY_LOG_LEVEL,
			] as $flag => $taxonomy
		) {
			if ( isset( $assoc_args[ $flag ] ) ) {
				$tax_query[] = [
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => $this->get_list( $assoc_args, $flag ),
				];
			}
		}

		return get_posts( [ // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts
			'date_query'             => $date_query ? [ $date_query ] : [],
			'fields'                 => 'ids',
			'offset'                 => $this->get_number( $assoc_args, 'offset', 0 ),
			'orderby'                => [
				'date' => 'DESC',
				'ID'   => 'DESC',
			],
			'post_status'            => AI_Logger_Garbage_Collector::statuses(),
			'post_type'              => Post_Handler::POST_TYPE,
			'posts_per_page'         => $this->get_count( $assoc_args ),
			'suppress_filters'       => false,
			'tax_query'              => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		] );
	}

	/**
	 * Get the logs saved to a post or term that match the flags.
	 *
	 * @param string $type       Object type, "post" or "term".
	 * @param int    $object_id  Object ID.
	 * @param array  $assoc_args Associated flags for the command.
	 * @return array[]
	 */
	private function get_object_logs( string $type, int $object_id, array $assoc_args ): array {
		$timezone = wp_timezone();
		$after    = isset( $assoc_args['after'] ) ? new \DateTimeImmutable( $assoc_args['after'], $timezone ) : null;
		$before   = isset( $assoc_args['before'] ) ? new \DateTimeImmutable( $assoc_args['before'], $timezone ) : null;
		$levels   = array_map( 'sanitize_title', $this->get_list( $assoc_args, 'level' ) );
		$contexts = array_map( 'sanitize_title', $this->get_list( $assoc_args, 'log-context' ) );
		$records  = array_filter(
			array_reverse( (array) \get_metadata( $type, $object_id, $assoc_args['meta-key'] ?? 'log', false ) ),
			function ( $record ) use ( $after, $before, $levels, $contexts ): bool {
				$datetime = is_array( $record ) ? ( $record['datetime'] ?? null ) : null;
				$context  = is_array( $record ) ? ( $record['context']['context'] ?? '' ) : '';

				return is_array( $record )
					&& ( ! $after || $datetime > $after )
					&& ( ! $before || ( $datetime && $datetime < $before ) )
					&& ( ! $levels || in_array( sanitize_title( $record['level_name'] ?? '' ), $levels, true ) )
					&& ( ! $contexts || in_array( sanitize_title( $context ), $contexts, true ) );
			}
		);

		return array_map(
			fn ( array $record ) => $this->get_row( $record ),
			array_slice( $records, $this->get_number( $assoc_args, 'offset', 0 ), $this->get_count( $assoc_args ) )
		);
	}

	/**
	 * Read logs in batches, so a large export doesn't hold them all in memory.
	 *
	 * @param int[]    $log_ids Log IDs.
	 * @param string[] $fields  Fields to keep.
	 * @return \Generator<array>
	 */
	private function read_logs( array $log_ids, array $fields ): \Generator {
		foreach ( array_chunk( $log_ids, self::READ_BATCH_SIZE ) as $batch ) {
			update_meta_cache( 'post', $batch );

			foreach ( $batch as $log_id ) {
				$record = get_post_meta( $log_id, '_logger_record', true );

				if ( ! empty( $record ) && is_array( $record ) ) {
					yield array_intersect_key( $this->get_row( $record, $log_id ), array_flip( $fields ) );
				}
			}

			wp_cache_flush_runtime();
		}
	}

	/**
	 * Get the displayed fields of a log.
	 *
	 * @param array $record Log record.
	 * @param int   $log_id Log ID, when the log has one.
	 * @return array
	 */
	private function get_row( array $record, int $log_id = 0 ): array {
		$data     = (array) ( $record['context'] ?? [] );
		$datetime = $record['datetime'] ?? null;

		unset( $data['context'] );

		return [
			'id'        => $log_id ?: '',
			'level'     => $record['level_name'] ?? '',
			'message'   => $record['message'] ?? '',
			'context'   => $record['context']['context'] ?? '',
			'timestamp' => $datetime instanceof DateTimeInterface ? wp_date( 'm/d/Y H:i:s', $datetime->getTimestamp() ) : '',
			'channel'   => $record['channel'] ?? '',
			'url'       => $record['extra']['url'] ?? '',
			'user'      => $record['extra']['user']['user_login'] ?? '',
			'data'      => $data,
		];
	}

	/**
	 * Write example logs with random levels.
	 *
	 * @param \Psr\Log\LoggerInterface $logger  Logger to use.
	 * @param int                      $count   Number of logs to write.
	 * @param array                    $context Context for each log.
	 */
	private function generate_logs( \Psr\Log\LoggerInterface $logger, int $count, array $context ): void {
		$levels = [
			LogLevel::EMERGENCY,
			LogLevel::ALERT,
			LogLevel::CRITICAL,
			LogLevel::ERROR,
			LogLevel::WARNING,
			LogLevel::NOTICE,
			LogLevel::INFO,
			LogLevel::DEBUG,
		];

		for ( $i = 0; $i < $count; $i++ ) {
			$logger->log(
				$levels[ array_rand( $levels ) ],
				'Example log message: ' . ( $i + 1 ),
				array_merge( $context, [ 'example_context' => $i ] )
			);
		}
	}

	/**
	 * Get a log ID, and refuse IDs of anything else.
	 *
	 * @param string $id ID to check.
	 * @return int
	 */
	private function get_log_id( string $id ): int {
		if ( ! ctype_digit( $id ) || Post_Handler::POST_TYPE !== get_post_type( (int) $id ) ) {
			WP_CLI::error( "There is no log with ID {$id}." );
		}

		return (int) $id;
	}

	/**
	 * Get the post or term from the flags.
	 *
	 * @param array $assoc_args Associated flags for the command.
	 * @return array{0: string, 1: int} Object type and ID. The type is empty without a post or term.
	 */
	private function get_object( array $assoc_args ): array {
		$types = array_keys( array_intersect_key( [ 'post' => 1, 'term' => 1 ], $assoc_args ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound

		if ( empty( $types ) ) {
			return [ '', 0 ];
		}

		if ( count( $types ) > 1 ) {
			WP_CLI::error( 'Use --post or --term, not both.' );
		}

		$type      = $types[0];
		$object_id = $this->get_number( $assoc_args, $type, 0, 1 );

		if ( 'post' === $type ? ! get_post( $object_id ) : ! get_term( $object_id ) instanceof \WP_Term ) {
			WP_CLI::error( "There is no {$type} with ID {$object_id}." );
		}

		return [ $type, $object_id ];
	}

	/**
	 * Convert the arguments of the deprecated object commands to flags.
	 *
	 * @param array $args       Object type and ID.
	 * @param array $assoc_args Associated flags for the command.
	 * @return array
	 */
	private function get_object_flags( array $args, array $assoc_args ): array {
		if ( 2 !== count( $args ) || ! in_array( $args[0], [ 'post', 'term' ], true ) ) {
			WP_CLI::error( 'Expected an object type (post or term) and an object ID.' );
		}

		return [
			$args[0]   => $args[1],
			'meta-key' => $assoc_args['meta_key'] ?? 'log',
		] + $assoc_args;
	}

	/**
	 * Get the number of logs to list.
	 *
	 * @param array $assoc_args Associated flags for the command.
	 * @return int
	 */
	private function get_count( array $assoc_args ): int {
		return '-1' === ( $assoc_args['count'] ?? '' ) ? PHP_INT_MAX : $this->get_number( $assoc_args, 'count', 50, 1 );
	}

	/**
	 * Get the fields to display.
	 *
	 * @param array $assoc_args Associated flags for the command.
	 * @return string[]
	 */
	private function get_fields( array $assoc_args ): array {
		$fields  = $this->get_list( $assoc_args + [ 'fields' => self::DEFAULT_FIELDS ], 'fields' );
		$unknown = array_diff( $fields, self::FIELDS );

		if ( ! empty( $unknown ) ) {
			WP_CLI::error( 'Unknown fields: ' . implode( ', ', $unknown ) . '. Available fields: ' . implode( ', ', self::FIELDS ) . '.' );
		}

		return $fields;
	}

	/**
	 * Get a flag with values separated by commas.
	 *
	 * @param array  $assoc_args Associated flags for the command.
	 * @param string $flag       Name of the flag.
	 * @return string[]
	 */
	private function get_list( array $assoc_args, string $flag ): array {
		$values = array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args[ $flag ] ?? '' ) ) ), 'strlen' );

		// An empty filter must not turn into "all logs".
		if ( isset( $assoc_args[ $flag ] ) && empty( $values ) ) {
			WP_CLI::error( "--{$flag} needs a value." );
		}

		return array_values( $values );
	}

	/**
	 * Get a flag that must be a whole number.
	 *
	 * Refuses anything else, since a typo such as `--max-age=1d` would otherwise
	 * become 0 and delete every log.
	 *
	 * @param array  $assoc_args Associated flags for the command.
	 * @param string $flag       Name of the flag.
	 * @param int    $default    Value when the flag isn't used.
	 * @param int    $min        Lowest value allowed.
	 * @return int
	 */
	private function get_number( array $assoc_args, string $flag, int $default, int $min = 0 ): int {
		$value = $assoc_args[ $flag ] ?? $default;

		if ( ! ctype_digit( (string) $value ) || (int) $value < $min ) {
			WP_CLI::error( "--{$flag} must be a whole number of {$min} or more." );
		}

		return (int) $value;
	}
}
