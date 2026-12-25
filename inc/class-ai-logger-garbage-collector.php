<?php
/**
 * AI_Logger_Garbage_Collector class file.
 *
 * @package AI_Logger
 */

namespace AI_Logger;

/**
 * AI Logger Garbage Collector
 *
 * Removes logs after a certain number of days.
 */
class AI_Logger_Garbage_Collector {
	/**
	 * Cron hook for garbage cleanup.
	 *
	 * @var string
	 */
	public const CRON_HOOK = 'ai_logger_cleanup';

	/**
	 * Default cron schedule.
	 *
	 * @var string
	 */
	public const CRON_INTERVAL = 'every_three_hours';

	/**
	 * Register hooks.
	 */
	public static function add_hooks() {
		add_action( 'cron_schedules', [ static::class, 'add_cron_interval' ] );

		if (
			false === \has_action( static::CRON_HOOK )

			/**
			 * Enable/disable the garbage collector.
			 *
			 * @param bool $enabled Flag to enable the garbage collector (defaults to true).
			 */
			&& true === apply_filters( 'ai_logger_garbage_collector_enabled', true )
		) {
			\add_action( static::CRON_HOOK, [ static::class, 'run_cleanup' ] );

			static::schedule();
		}
	}

	/**
	 * Schedule the cleanup, or reschedule it when the interval has changed.
	 */
	public static function schedule(): void {
		/**
		 * How often the scheduled cleanup runs.
		 *
		 * @param string $interval Name of a cron schedule (defaults to 'every_three_hours').
		 */
		$interval = (string) apply_filters( 'ai_logger_garbage_collector_cron_interval', static::CRON_INTERVAL );
		$current  = \wp_get_schedule( static::CRON_HOOK );

		if ( $current === $interval ) {
			return;
		}

		// WordPress refuses to schedule an event with an unknown interval.
		if ( ! isset( \wp_get_schedules()[ $interval ] ) ) {
			$interval = static::CRON_INTERVAL;

			if ( $current === $interval ) {
				return;
			}
		}

		if ( false !== $current ) {
			\wp_clear_scheduled_hook( static::CRON_HOOK );
		}

		\wp_schedule_event( time(), $interval, static::CRON_HOOK );
	}

	/**
	 * Add a custom cron interval.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array
	 */
	public static function add_cron_interval( $schedules ): array {
		if ( ! is_array( $schedules ) ) {
			$schedules = [];
		}

		$schedules[ static::CRON_INTERVAL ] = [
			'interval' => HOUR_IN_SECONDS * 3,
			'display'  => esc_html__( 'Every 3 Hours', 'ai-logger' ),
		];

		return $schedules;
	}

	/**
	 * Run the garbage collector.
	 *
	 * @param bool $throttle Throttle the cleanup to a single batch of items.
	 * @param int  $sleep    Seconds to pause between batches on unthrottled runs.
	 */
	public static function run_cleanup( bool $throttle = true, int $sleep = 0 ) {
		if ( ! $throttle ) {
			static::delete_expired( [ 'sleep' => $sleep ] );

			return;
		}

		/**
		 * Number of logs to delete per batch on throttled (scheduled) runs.
		 *
		 * @param int $batch_size Batch size (defaults to 100).
		 */
		$batch_size = max( 1, absint( apply_filters( 'ai_logger_garbage_collector_batch_size', 100 ) ) );

		static::count_terms_after( fn () => static::delete_batch( static::query_args(), $batch_size ) );
	}

	/**
	 * Delete every expired log, in batches.
	 *
	 * @param array         $args {
	 *     Optional. Which logs to delete, and how.
	 *
	 *     @type int      $batch_size Logs to delete at a time. Default 1000.
	 *     @type int      $limit      Stop after deleting this many logs. Default 0, for no limit.
	 *     @type int      $sleep      Seconds to pause between batches. Default 0.
	 *     @type int      $max_age    Days to keep logs. Defaults to the filtered value.
	 *     @type string[] $contexts   Only delete logs with one of these context slugs.
	 *     @type string[] $levels     Only delete logs with one of these level slugs.
	 *     @type bool     $fast       Delete directly from the database, without running hooks
	 *                                for each log. Default false.
	 * }
	 * @param callable|null $on_batch Called after each batch with the number of logs handled.
	 * @return array{deleted: int, skipped: int[]} Number of logs deleted, and the IDs that couldn't be.
	 */
	public static function delete_expired( array $args = [], ?callable $on_batch = null ): array {
		return static::count_terms_after( fn () => static::delete_batches( $args, $on_batch ) );
	}

	/**
	 * Delete expired logs, batch by batch.
	 *
	 * @param array         $args     Same arguments as {@see self::delete_expired()}.
	 * @param callable|null $on_batch Same callback as for {@see self::delete_expired()}.
	 * @return array{deleted: int, skipped: int[]} Number of logs deleted, and the IDs that couldn't be.
	 */
	protected static function delete_batches( array $args, ?callable $on_batch ): array {
		$batch_size = max( 1, (int) ( $args['batch_size'] ?? 1000 ) );
		$limit      = (int) ( $args['limit'] ?? 0 );
		$sleep      = (int) ( $args['sleep'] ?? 0 );
		$fast       = ! empty( $args['fast'] );
		$query_args = static::query_args( $args );
		$deleted    = 0;
		$skipped    = [];

		// With one status at a time, the database can read the logs in order from an index.
		// With several it has to sort every expired log for each batch. A limit needs that,
		// to delete the oldest logs of every status first.
		$statuses = static::statuses();

		foreach ( $limit > 0 ? [ $statuses ] : $statuses as $status ) {
			$query_args['post_status'] = $status;
			$skipped_in_status         = 0;

			do {
				$size = $limit > 0 ? min( $batch_size, $limit - $deleted ) : $batch_size;

				if ( $size < 1 ) {
					break 2;
				}

				// Logs that couldn't be deleted stay at the start of the results, so step over them.
				$batch = static::delete_batch( $query_args, $size, $skipped_in_status, $fast );

				$deleted           += $batch['deleted'];
				$skipped            = [ ...$skipped, ...$batch['skipped'] ];
				$skipped_in_status += count( $batch['skipped'] );

				if ( $on_batch && $batch['found'] > 0 ) {
					$on_batch( $batch['found'] );
				}

				$has_more = $batch['found'] === $size;

				if ( $has_more && $sleep > 0 ) {
					sleep( $sleep );
				}
			} while ( $has_more );
		}

		return [
			'deleted' => $deleted,
			'skipped' => $skipped,
		];
	}

	/**
	 * Count the logs that {@see self::delete_expired()} would delete.
	 *
	 * @param array $args Same arguments as {@see self::delete_expired()}.
	 * @return int
	 */
	public static function count_expired( array $args = [] ): int {
		$query = new \WP_Query(
			array_merge(
				static::query_args( $args ),
				[
					'no_found_rows'  => false,
					'posts_per_page' => 1,
				]
			)
		);
		$limit = (int) ( $args['limit'] ?? 0 );

		return $limit > 0 ? min( $limit, $query->found_posts ) : $query->found_posts;
	}

	/**
	 * Build the query for expired logs, oldest first.
	 *
	 * @param array $args Same arguments as {@see self::delete_expired()}.
	 * @return array
	 */
	protected static function query_args( array $args = [] ): array {
		/**
		 * Max age of the logs to keep before deleting.
		 *
		 * @param int $max_age Max age (in days).
		 */
		$max_age = absint( $args['max_age'] ?? apply_filters( 'ai_logger_garbage_collector_max_age', 7 ) );

		$tax_query = [];

		foreach (
			[
				Data_Structures::TAXONOMY_CONTEXT => $args['contexts'] ?? [],
				Data_Structures::TAXONOMY_LEVEL   => $args['levels'] ?? [],
			] as $taxonomy => $terms
		) {
			if ( ! empty( $terms ) ) {
				$tax_query[] = [
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => $terms,
				];
			}
		}

		return [
			'fields'                 => 'ids',
			'ignore_sticky_posts'    => true,
			'no_found_rows'          => true,
			// The ID keeps the order stable for logs written in the same second.
			'orderby'                => [
				'date' => 'ASC',
				'ID'   => 'ASC',
			],
			'post_type'              => Data_Structures::POST_TYPE,
			// By default only published logs are found, and drafts would be kept forever.
			'post_status'            => static::statuses(),
			'suppress_filters'       => false,
			'tax_query'              => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'date_query'             => [
				[
					// A fixed date, so logs written during a long run don't expire while it runs.
					'before' => ( new \DateTimeImmutable( "-{$max_age} days", wp_timezone() ) )->format( 'Y-m-d H:i:s' ),
					'column' => 'post_date',
				],
			],
		];
	}

	/**
	 * Get the statuses that logs have.
	 *
	 * Usually that's only "publish". The database can then read logs in order from
	 * an index, which it can't for every status that WordPress knows.
	 *
	 * Leaves out statuses that WordPress doesn't know, such as one from a removed
	 * plugin. A query for only that status would find the logs of every status.
	 *
	 * @return string[]
	 */
	public static function statuses(): array {
		global $wpdb;

		$statuses = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT DISTINCT post_status FROM {$wpdb->posts} WHERE post_type = %s", Data_Structures::POST_TYPE )
		);

		return array_values( array_filter( $statuses, 'get_post_status_object' ) ) ?: [ 'publish' ];
	}

	/**
	 * Run a callback, and recount the terms of deleted logs once after it.
	 *
	 * Counting reads every log with a term, which takes seconds on a site with
	 * millions of logs.
	 *
	 * @template TReturn
	 *
	 * @param callable(): TReturn $callback Callback that deletes logs.
	 * @return TReturn
	 */
	protected static function count_terms_after( callable $callback ): mixed {
		$already_deferred = wp_defer_term_counting();

		if ( ! $already_deferred ) {
			wp_defer_term_counting( true );
		}

		try {
			return $callback();
		} finally {
			if ( ! $already_deferred ) {
				wp_defer_term_counting( false );
			}
		}
	}

	/**
	 * Delete logs directly from the database.
	 *
	 * @param int[] $log_ids Log IDs.
	 * @return int Number of logs deleted.
	 */
	protected static function delete_directly( array $log_ids ): int {
		global $wpdb;

		$taxonomies = get_object_taxonomies( Data_Structures::POST_TYPE );
		$ids        = implode( ',', array_map( 'absint', $log_ids ) );
		$names      = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders

		// A plugin can change which posts the query finds, so check that these are logs.
		$log_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$ids}) AND post_type = %s", Data_Structures::POST_TYPE ) );
		$ids     = implode( ',', array_map( 'absint', $log_ids ) );

		if ( empty( $log_ids ) ) {
			return 0;
		}

		// Other kinds of objects can have the same ID, so only touch the taxonomies of logs.
		$terms = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT tt.taxonomy, tt.term_taxonomy_id FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tr.object_id IN ({$ids}) AND tt.taxonomy IN ({$names})",
				$taxonomies
			)
		);

		if ( ! empty( $terms ) ) {
			$term_ids = implode( ',', array_map( 'absint', wp_list_pluck( $terms, 'term_taxonomy_id' ) ) );
			$wpdb->query( "DELETE FROM {$wpdb->term_relationships} WHERE object_id IN ({$ids}) AND term_taxonomy_id IN ({$term_ids})" );
		}

		// Delete the logs last. If this stops halfway, the next cleanup finds them again.
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE post_id IN ({$ids})" );
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$ids}) AND post_type = %s", Data_Structures::POST_TYPE ) );

		// phpcs:enable

		foreach ( $terms as $term ) {
			wp_update_term_count( (int) $term->term_taxonomy_id, $term->taxonomy );
		}

		wp_cache_delete_multiple( $log_ids, 'posts' );
		wp_cache_delete_multiple( $log_ids, 'post_meta' );

		foreach ( $taxonomies as $taxonomy ) {
			wp_cache_delete_multiple( $log_ids, "{$taxonomy}_relationships" );
		}

		wp_cache_delete( _count_posts_cache_key( Data_Structures::POST_TYPE ), 'counts' );
		wp_cache_set_posts_last_changed();

		return $deleted;
	}

	/**
	 * Delete one batch of logs.
	 *
	 * @param array $query_args Query for the logs to delete.
	 * @param int   $size       Number of logs in the batch.
	 * @param int   $offset     Number of logs to step over.
	 * @param bool  $fast       Whether to delete directly from the database.
	 * @return array{found: int, deleted: int, skipped: int[]} Number of logs found and deleted, and the IDs that couldn't be.
	 */
	protected static function delete_batch( array $query_args, int $size, int $offset = 0, bool $fast = false ): array {
		$log_ids = ( new \WP_Query(
			array_merge(
				$query_args,
				[
					'offset'         => $offset,
					'posts_per_page' => $size,
				]
			)
		) )->posts;

		$found   = count( $log_ids );
		$deleted = 0;
		$skipped = [];

		if ( 0 === $found ) {
			return compact( 'found', 'deleted', 'skipped' );
		}

		if ( $fast ) {
			$deleted = static::delete_directly( $log_ids );
		} else {
			foreach ( $log_ids as $log_id ) {
				if ( wp_delete_post( $log_id, true ) ) {
					$deleted++;
				}
			}
		}

		// Free the object cache built up while deleting the batch.
		wp_cache_flush_runtime();

		// Check what is left instead of trusting wp_delete_post(). A plugin can block it
		// and report success, and another process can delete a log first.
		global $wpdb;

		$skipped = array_map(
			'intval',
			$wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE ID IN (" . implode( ',', array_fill( 0, $found, '%d' ) ) . ') ORDER BY post_date, ID', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$log_ids
				)
			)
		);
		$deleted = min( $deleted, $found - count( $skipped ) );

		return compact( 'found', 'deleted', 'skipped' );
	}
}
