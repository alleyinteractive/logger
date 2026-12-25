<?php
namespace AI_Logger\Tests;

use AI_Logger\CLI;
use AI_Logger\Data_Structures;
use AI_Logger\Handler\CLI_Handler;
use Mantle\Testkit\Test_Case;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use WP_CLI;
use WP_CLI\ExitException;

/**
 * Test the WP-CLI commands and handler.
 */
class CliTest extends Test_Case {
	private CLI $cli;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once __DIR__ . '/doubles/wp-cli.php';
	}

	protected function setUp(): void {
		parent::setUp();

		if ( ! defined( 'WP_CLI' ) ) {
			define( 'WP_CLI', true );
		}

		$this->cli      = new CLI();
		WP_CLI::$output = [];
	}

	public function test_cleanup_deletes_expired_logs(): void {
		$expired = $this->create_log( '-8 days' );
		$recent  = $this->create_log( '-6 days' );

		$this->cli->cleanup( [], [] );

		$this->assertNull( get_post( $expired ) );
		$this->assertNotNull( get_post( $recent ) );
		$this->assertSame( [ 'success', 'Cleanup complete. Deleted: 1. Skipped: 0.' ], end( WP_CLI::$output ) );
	}

	public function test_cleanup_deletes_expired_logs_with_any_status(): void {
		$expired = array_map(
			fn ( string $status ) => $this->create_log( '-8 days', [ 'post_status' => $status ] ),
			[ 'publish', 'draft', 'private', 'pending', 'trash' ]
		);
		$recent  = $this->create_log( '-6 days', [ 'post_status' => 'draft' ] );

		$this->cli->cleanup( [], [] );

		$this->assertSame( [], array_filter( array_map( 'get_post', $expired ) ) );
		$this->assertNotNull( get_post( $recent ) );
	}

	public function test_cleanup_dry_run_matches_a_real_run(): void {
		foreach ( [ '-10 days', '-9 days', '-8 days', '-1 day' ] as $date ) {
			$this->create_log( $date );
		}

		$this->cli->cleanup( [], [ 'dry-run' => true ] );

		$this->assertSame( [ [ 'success', 'Dry run: 3 expired logs would be deleted.' ] ], WP_CLI::$output );
		$this->assertSame( 4, $this->count_logs() );

		$this->cli->cleanup( [], [] );

		$this->assertSame( [ 'success', 'Cleanup complete. Deleted: 3. Skipped: 0.' ], end( WP_CLI::$output ) );
	}

	/**
	 * A log that can't be deleted used to make the command repeat the same batch forever.
	 */
	#[DataProvider( 'data_batch_sizes' )]
	public function test_cleanup_skips_logs_that_cannot_be_deleted( int $batch_size ): void {
		$logs = array_map( $this->create_log( ... ), [ '-14 days', '-13 days', '-12 days', '-11 days', '-10 days' ] );
		$kept = [ $logs[0], $logs[2] ];

		add_filter( 'pre_delete_post', fn ( $delete, $post ) => in_array( $post->ID, $kept, true ) ? false : $delete, 10, 2 );

		$this->cli->cleanup( [], [ 'batch-size' => (string) $batch_size ] );

		$this->assertSame( $kept, array_values( array_filter( $logs, 'get_post' ) ) );
		$this->assertContains( [ 'warning', "2 logs couldn't be deleted: {$kept[0]}, {$kept[1]}" ], WP_CLI::$output );
		$this->assertSame( [ 'success', 'Cleanup complete. Deleted: 3. Skipped: 2.' ], end( WP_CLI::$output ) );
	}

	public static function data_batch_sizes(): array {
		return [ [ 1 ], [ 2 ], [ 5 ], [ 1000 ] ];
	}

	public function test_fast_cleanup_deletes_the_same_logs(): void {
		$other   = static::factory()->post->create( [ 'post_date' => '2020-01-01 00:00:00' ] );
		$tag     = static::factory()->tag->create();
		$logs    = array_map( $this->create_log( ... ), [ '-10 days', '-9 days', '-8 days' ] );
		$draft   = $this->create_log( '-8 days', [ 'post_status' => 'draft' ] );
		$recent  = $this->create_log( '-1 day' );
		$context = get_term_by( 'slug', 'import', Data_Structures::TAXONOMY_CONTEXT );
		$level   = get_term_by( 'slug', 'info', Data_Structures::TAXONOMY_LEVEL );

		add_post_meta( $other, 'key', 'value' );
		wp_set_object_terms( $other, $tag, 'post_tag' );
		// Another kind of object that has the ID of a log.
		$GLOBALS['wpdb']->insert( $GLOBALS['wpdb']->term_relationships, [ 'object_id' => $logs[0], 'term_taxonomy_id' => $tag ] );

		// Fill the caches.
		array_map( 'get_post', $logs );
		get_post_meta( $logs[0], '_logger_record', true );
		wp_count_posts( 'ai_log' );

		$hooks = 0;
		add_action( 'before_delete_post', function () use ( &$hooks ): void {
			$hooks++;
		} );

		$this->cli->cleanup( [], [ 'fast' => true, 'batch-size' => '2' ] );

		$this->assertSame( [ 'success', 'Cleanup complete. Deleted: 4. Skipped: 0.' ], end( WP_CLI::$output ) );
		$this->assertSame( 0, $hooks );

		foreach ( [ ...$logs, $draft ] as $log_id ) {
			$this->assertNull( get_post( $log_id ) );
			$this->assertSame( [], get_post_meta( $log_id ) );
		}

		// Nothing else changed, and the counts are right.
		$this->assertNotNull( get_post( $recent ) );
		$this->assertNotSame( [], get_post_meta( $recent ) );
		$this->assertSame( 'value', get_post_meta( $other, 'key', true ) );
		$this->assertCount( 1, get_the_terms( $other, 'post_tag' ) );
		$this->assertSame( '1', $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->term_relationships} WHERE object_id = {$logs[0]}" ) );
		$this->assertSame( '1', $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->term_relationships} WHERE term_taxonomy_id = {$context->term_taxonomy_id}" ) );
		$this->assertSame( 1, get_term( $context->term_id )->count );
		$this->assertSame( 1, get_term( $level->term_id )->count );
		$this->assertSame( 1, (int) wp_count_posts( 'ai_log' )->publish );
	}

	public function test_cleanup_stops_when_a_plugin_only_pretends_to_delete(): void {
		$logs = array_map( $this->create_log( ... ), [ '-10 days', '-9 days', '-8 days' ] );

		add_filter( 'pre_delete_post', '__return_true' );

		$this->cli->cleanup( [], [ 'batch-size' => '2' ] );

		$this->assertCount( 3, array_filter( $logs, 'get_post' ) );
		$this->assertSame( [ 'success', 'Cleanup complete. Deleted: 0. Skipped: 3.' ], end( WP_CLI::$output ) );
	}

	public function test_cleanup_continues_when_another_process_deletes_logs(): void {
		$logs = [];

		for ( $i = 0; $i < 10; $i++ ) {
			$logs[] = $this->create_log( '-' . ( 20 - $i ) . ' days' );
		}

		add_action(
			'before_delete_post',
			function ( int $log_id ) use ( $logs ): void {
				global $wpdb;

				if ( $log_id === $logs[0] ) {
					$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE ID IN ({$logs[1]},{$logs[2]})" );
				}
			}
		);

		$this->cli->cleanup( [], [ 'batch-size' => '4' ] );

		wp_cache_flush();

		$this->assertSame( [], array_filter( array_map( 'get_post', $logs ) ) );
		$this->assertSame( [ 'success', 'Cleanup complete. Deleted: 8. Skipped: 0.' ], end( WP_CLI::$output ) );
	}

	public function test_cleanup_limit_and_skipped_logs_with_several_statuses(): void {
		$published = array_map( fn ( string $date ) => $this->create_log( $date ), [ '-12 days', '-11 days', '-10 days' ] );
		$drafts    = array_map( fn ( string $date ) => $this->create_log( $date, [ 'post_status' => 'draft' ] ), [ '-12 days', '-11 days', '-10 days' ] );
		$kept      = [ $published[0], $drafts[0] ];

		add_filter( 'pre_delete_post', fn ( $delete, $post ) => in_array( $post->ID, $kept, true ) ? false : $delete, 10, 2 );

		$this->cli->cleanup( [], [ 'limit' => '3', 'batch-size' => '1' ] );
		$this->assertSame( 'Cleanup complete. Deleted: 3. Skipped: 2.', end( WP_CLI::$output )[1] );
		$this->assertCount( 3, array_filter( [ ...$published, ...$drafts ], 'get_post' ) );

		$this->cli->cleanup( [], [ 'batch-size' => '1' ] );
		$this->assertSame( 'Cleanup complete. Deleted: 1. Skipped: 2.', end( WP_CLI::$output )[1] );
		$this->assertEqualsCanonicalizing( $kept, array_values( array_filter( [ ...$published, ...$drafts ], 'get_post' ) ) );
	}

	public function test_cleanup_limit_deletes_the_oldest_logs_of_every_status(): void {
		$oldest = $this->create_log( '-100 days' );
		$newer  = $this->create_log( '-8 days', [ 'post_status' => 'draft' ] );

		$this->cli->cleanup( [], [ 'limit' => '1' ] );

		$this->assertNull( get_post( $oldest ) );
		$this->assertNotNull( get_post( $newer ) );
	}

	/**
	 * WordPress ignores a status it doesn't know, and would find the logs of every status.
	 */
	public function test_cleanup_with_a_status_from_a_removed_plugin(): void {
		global $wpdb;

		$kept    = $this->create_log( '-10 days' );
		$draft   = $this->create_log( '-9 days', [ 'post_status' => 'draft' ] );
		$unknown = $this->create_log( '-8 days' );

		$wpdb->update( $wpdb->posts, [ 'post_status' => 'gone_status' ], [ 'ID' => $unknown ] );
		clean_post_cache( $unknown );

		add_filter( 'pre_delete_post', fn ( $delete, $post ) => $kept === $post->ID ? false : $delete, 10, 2 );

		$this->cli->cleanup( [], [] );

		$this->assertSame( 'Cleanup complete. Deleted: 1. Skipped: 1.', end( WP_CLI::$output )[1] );
		$this->assertNull( get_post( $draft ) );
	}

	/**
	 * A plugin can change the query. Other posts must still be left alone.
	 */
	public function test_fast_cleanup_only_touches_logs(): void {
		$other = static::factory()->post->create( [ 'post_date' => '2020-01-01 00:00:00' ] );
		$log   = $this->create_log( '-8 days' );

		add_post_meta( $other, 'key', 'value' );
		add_action( 'pre_get_posts', fn ( $query ) => $query->set( 'post_type', [ 'post', 'ai_log' ] ) );

		$this->cli->cleanup( [], [ 'fast' => true ] );

		$this->assertNull( get_post( $log ) );
		$this->assertNotNull( get_post( $other ) );
		$this->assertSame( 'value', get_post_meta( $other, 'key', true ) );
	}

	public function test_delete_counts_a_repeated_id_once(): void {
		$log = $this->create_log( '-1 day' );

		$this->cli->delete( [ (string) $log, (string) $log ] );

		$this->assertSame( [ 'success', 'Deleted: 1.' ], end( WP_CLI::$output ) );
	}

	public function test_cleanup_only_uses_the_statuses_logs_have(): void {
		$this->create_log( '-10 days' );
		$this->assertSame( [ 'publish' ], \AI_Logger\AI_Logger_Garbage_Collector::statuses() );
	}

	public function test_cleanup_limit_deletes_the_oldest_logs(): void {
		$newest = $this->create_log( '-8 days' );
		$oldest = $this->create_log( '-10 days' );
		$middle = $this->create_log( '-9 days' );

		$this->cli->cleanup( [], [ 'dry-run' => true, 'limit' => '2' ] );
		$this->assertSame( 'Dry run: 2 expired logs would be deleted.', end( WP_CLI::$output )[1] );

		$this->cli->cleanup( [], [ 'limit' => '2', 'batch-size' => '1' ] );

		$this->assertNull( get_post( $oldest ) );
		$this->assertNull( get_post( $middle ) );
		$this->assertNotNull( get_post( $newest ) );
	}

	public function test_cleanup_filters_by_age_context_and_level(): void {
		$match         = $this->create_log( '-3 days', [], 'import', 'debug' );
		$other_context = $this->create_log( '-3 days', [], 'api', 'debug' );
		$other_level   = $this->create_log( '-3 days', [], 'import', 'error' );
		$too_recent    = $this->create_log( '-1 day', [], 'import', 'debug' );

		$this->cli->cleanup( [], [ 'max-age' => '2', 'log-context' => 'import', 'level' => 'debug,info' ] );

		$this->assertNull( get_post( $match ) );
		$this->assertNotNull( get_post( $other_context ) );
		$this->assertNotNull( get_post( $other_level ) );
		$this->assertNotNull( get_post( $too_recent ) );
	}

	/**
	 * A typo must never delete more than was asked for.
	 */
	#[DataProvider( 'data_invalid_cleanup_flags' )]
	public function test_cleanup_refuses_invalid_flags( array $flags ): void {
		$log_id = $this->create_log( '-1 month' );

		try {
			$this->cli->cleanup( [], $flags );
			$this->fail( 'The command should have stopped.' );
		} catch ( ExitException $e ) {
			$this->assertNotNull( get_post( $log_id ) );
		}
	}

	public static function data_invalid_cleanup_flags(): array {
		return [
			'text age'         => [ [ 'max-age' => '1d' ] ],
			'negative age'     => [ [ 'max-age' => '-1' ] ],
			'empty age'        => [ [ 'max-age' => '' ] ],
			'zero limit'       => [ [ 'limit' => '0' ] ],
			'zero batch size'  => [ [ 'batch-size' => '0' ] ],
			'empty context'    => [ [ 'log-context' => '' ] ],
			'only a separator' => [ [ 'level' => ',' ] ],
			'level, no value'  => [ [ 'level' => true ] ],
			'limit, no value'  => [ [ 'limit' => true ] ],
			'age, no value'    => [ [ 'max-age' => true ] ],
		];
	}

	public function test_list_reads_every_log_in_order(): void {
		// More than one batch.
		for ( $i = 1; $i <= 105; $i++ ) {
			$this->create_log( "-{$i} minutes", [], 'import', 'info', "Log $i" );
		}

		$this->cli->list_logs( [], [ 'count' => '103', 'offset' => '1', 'format' => 'json', 'fields' => 'message' ] );

		[ $format, $logs ] = end( WP_CLI::$output );

		$this->assertSame( 'json', $format );
		$this->assertSame( array_map( fn ( int $i ) => "Log $i", range( 2, 104 ) ), array_column( $logs, 'message' ) );
	}

	public function test_list_filters_and_fields(): void {
		$this->create_log( '-5 hours', [], 'import', 'error', 'Too old' );
		$this->create_log( '-2 hours', [], 'import', 'info', 'Other level' );
		$log_id = $this->create_log( '-2 hours', [ 'post_status' => 'draft' ], 'import', 'error', 'Match' );
		$this->create_log( '-1 minute', [], 'import', 'error', 'Too recent' );

		$this->cli->display(
			[],
			[
				'after'  => '3 hours ago',
				'before' => '1 hour ago',
				'level'  => 'error',
				'format' => 'json',
				'fields' => 'id,level,message,context,url,user,data',
			]
		);

		$this->assertSame(
			[
				'id'      => $log_id,
				'level'   => 'ERROR',
				'message' => 'Match',
				'context' => 'import',
				'url'     => '/example',
				'user'    => 'editor',
				'data'    => [ 'key' => 'value' ],
			],
			end( WP_CLI::$output )[1][0]
		);
		$this->assertCount( 1, end( WP_CLI::$output )[1] );
	}

	public function test_list_all_logs_with_an_offset(): void {
		foreach ( [ '-1 hour', '-2 hours', '-3 hours' ] as $date ) {
			$this->create_log( $date, message: $date );
		}

		$this->cli->list_logs( [], [ 'count' => '-1', 'offset' => '1', 'format' => 'json', 'fields' => 'message' ] );

		$this->assertSame( [ '-2 hours', '-3 hours' ], array_column( end( WP_CLI::$output )[1], 'message' ) );
	}

	public function test_list_without_logs_keeps_json_valid(): void {
		$this->cli->list_logs( [], [ 'format' => 'json' ] );
		$this->assertSame( [ [ 'json', [] ] ], WP_CLI::$output );
	}

	public function test_list_refuses_unknown_fields_and_dates(): void {
		foreach ( [ [ 'fields' => 'message,nope' ], [ 'after' => 'not a date' ] ] as $flags ) {
			try {
				$this->cli->list_logs( [], $flags );
				$this->fail( 'The command should have stopped.' );
			} catch ( ExitException ) {
				$this->assertSame( 'error', end( WP_CLI::$output )[0] );
			}
		}
	}

	public function test_generate_and_list_for_a_post_or_term(): void {
		$post_id = static::factory()->post->create();
		$term_id = static::factory()->term->create();

		$this->cli->generate( [], [ 'post' => (string) $post_id, 'count' => '3', 'meta-key' => 'my_log' ] );
		$this->cli->generate( [], [ 'term' => (string) $term_id, 'count' => '2' ] );

		$this->assertCount( 3, get_post_meta( $post_id, 'my_log' ) );
		$this->assertCount( 2, get_term_meta( $term_id, 'log' ) );

		$this->cli->list_logs( [], [ 'post' => (string) $post_id, 'meta-key' => 'my_log', 'format' => 'json', 'count' => '2' ] );

		$logs = end( WP_CLI::$output )[1];

		$this->assertSame( [ 'Example log message: 3', 'Example log message: 2' ], array_column( $logs, 'message' ) );
		$this->assertSame( 'wp-cli generator', $logs[0]['context'] );
		$this->assertNotEmpty( $logs[0]['level'] );
		$this->assertStringStartsWith( wp_date( 'm/d/Y' ), $logs[0]['timestamp'] );
	}

	public function test_list_filters_the_logs_of_a_post(): void {
		$post_id = static::factory()->post->create();

		foreach ( [ [ '-3 hours', 'ERROR', 'api' ], [ '-2 hours', 'ERROR', 'api' ], [ '-2 hours', 'INFO', 'api' ], [ '-2 hours', 'ERROR', 'import' ], [ '-1 minute', 'ERROR', 'api' ] ] as $i => [ $date, $level, $context ] ) {
			add_post_meta( $post_id, 'log', [ 'message' => "Log $i", 'level_name' => $level, 'context' => [ 'context' => $context ], 'datetime' => new \DateTimeImmutable( $date ) ] );
		}

		$this->cli->list_logs( [], [ 'post' => (string) $post_id, 'level' => 'error', 'log-context' => 'api', 'after' => '150 minutes ago', 'before' => '1 hour ago', 'format' => 'json' ] );

		$this->assertSame( [ 'Log 1' ], array_column( end( WP_CLI::$output )[1], 'message' ) );
	}

	/**
	 * The names from before 3.0 keep working.
	 */
	public function test_deprecated_commands(): void {
		$post_id = static::factory()->post->create();

		$this->cli->generate_for_object( [ 'post', (string) $post_id ], [ 'count' => '60', 'meta_key' => 'my_log' ] );
		$this->assertCount( 60, get_post_meta( $post_id, 'my_log' ) );

		$this->cli->display_object( [ 'post', (string) $post_id ], [ 'meta_key' => 'my_log' ] );
		$this->assertCount( 60, end( WP_CLI::$output )[1] );

		$this->create_log( '-1 hour' );
		WP_CLI::$output = [];
		$this->cli->display( [], [] );

		$this->assertSame( 'warning', WP_CLI::$output[0][0] );
		$this->assertSame( [ 'level', 'message', 'context', 'timestamp' ], array_keys( WP_CLI::$output[1][1][0] ) );
	}

	public function test_get(): void {
		$log_id = $this->create_log( '-1 hour', message: 'One log' );

		$this->cli->get( [ (string) $log_id ], [ 'format' => 'json' ] );

		[ $format, $log ] = end( WP_CLI::$output );

		$this->assertSame( 'json', $format );
		$this->assertSame( $log_id, $log['id'] );
		$this->assertSame( 'One log', $log['message'] );
		$this->assertSame( [ 'key' => 'value' ], $log['data'] );
		$this->assertSame( [], $log['backtrace'] );

		$this->cli->get( [ (string) $log_id ], [ 'format' => 'markdown' ] );

		[ $method, $markdown ] = end( WP_CLI::$output );

		$this->assertSame( 'line', $method );
		$this->assertStringStartsWith( '## One log', $markdown );
		$this->assertStringContainsString( "post.php?post={$log_id}&action=edit", $markdown );
	}

	public function test_delete(): void {
		$first  = $this->create_log( '-1 hour' );
		$second = $this->create_log( '-1 hour' );
		$kept   = $this->create_log( '-1 hour' );

		$this->cli->delete( [ (string) $first, (string) $second ] );

		$this->assertNull( get_post( $first ) );
		$this->assertNull( get_post( $second ) );
		$this->assertNotNull( get_post( $kept ) );
		$this->assertSame( [ [ 'success', 'Deleted: 2.' ] ], WP_CLI::$output );
	}

	/**
	 * These commands must never touch anything but logs.
	 */
	public function test_get_and_delete_refuse_other_posts(): void {
		$log_id  = $this->create_log( '-1 hour' );
		$post_id = static::factory()->post->create();

		foreach ( [ (string) $post_id, '999999', 'abc', '1.5' ] as $id ) {
			foreach ( [ fn () => $this->cli->get( [ $id ], [] ), fn () => $this->cli->delete( [ (string) $log_id, $id ] ) ] as $command ) {
				try {
					$command();
					$this->fail( 'The command should have stopped.' );
				} catch ( ExitException ) {
					$this->assertSame( "There is no log with ID {$id}.", end( WP_CLI::$output )[1] );
				}
			}
		}

		$this->assertNotNull( get_post( $post_id ) );
		$this->assertNotNull( get_post( $log_id ) );
	}

	/**
	 * Errors are printed without stopping the script, whatever their level.
	 */
	#[DataProvider( 'data_levels' )]
	public function test_handler_uses_the_method_for_the_level( string $level, string $method ): void {
		( new Logger( 'test', [ new CLI_Handler() ] ) )->log( $level, 'A 100% message' );

		$this->assertSame( [ [ $method, 'Logger [' . strtoupper( $level ) . ']: A 100% message' ] ], WP_CLI::$output );
	}

	public static function data_levels(): array {
		return [
			[ 'debug', 'debug' ],
			[ 'info', 'log' ],
			[ 'notice', 'log' ],
			[ 'warning', 'warning' ],
			[ 'error', 'error' ],
			[ 'critical', 'error' ],
			[ 'alert', 'error' ],
			[ 'emergency', 'error' ],
		];
	}

	private function count_logs(): int {
		return count( get_posts( [ 'post_type' => 'ai_log', 'posts_per_page' => -1, 'fields' => 'ids' ] ) );
	}

	private function create_log( string $date, array $post = [], string $context = 'import', string $level = 'info', string $message = 'Example' ): int {
		$log_id = static::factory()->post->for( 'ai_log' )->create( [
			'post_date' => wp_date( 'Y-m-d H:i:s', strtotime( $date ) ),
			...$post,
		] );

		wp_set_object_terms( $log_id, $context, Data_Structures::TAXONOMY_CONTEXT );
		wp_set_object_terms( $log_id, $level, Data_Structures::TAXONOMY_LEVEL );

		update_post_meta(
			$log_id,
			'_logger_record',
			[
				'message'    => $message,
				'context'    => [ 'context' => $context, 'key' => 'value' ],
				'level'      => 200,
				'level_name' => strtoupper( $level ),
				'channel'    => 'test',
				'datetime'   => new \DateTimeImmutable( $date ),
				'extra'      => [ 'url' => '/example', 'user' => [ 'user_login' => 'editor' ] ],
			]
		);

		return $log_id;
	}
}
