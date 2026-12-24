<?php
namespace AI_Logger\Tests;

use AI_Logger\AI_Logger_Garbage_Collector;
use AI_Logger\Data_Structures;
use Mantle\Testkit\Test_Case;

/**
 * Test for the Garbage Collector.
 */
class GarbageCollectorTest extends Test_Case {
	public function test_it_schedules_the_cron_event() {
		$this->assertInCronQueue( AI_Logger_Garbage_Collector::CRON_HOOK );
	}

	public function test_the_cron_interval_can_be_changed() {
		add_filter( 'ai_logger_garbage_collector_cron_interval', fn () => 'daily' );
		AI_Logger_Garbage_Collector::schedule();
		$this->assertSame( 'daily', wp_get_schedule( AI_Logger_Garbage_Collector::CRON_HOOK ) );

		// Running again must not move the next run.
		$next = wp_next_scheduled( AI_Logger_Garbage_Collector::CRON_HOOK );
		AI_Logger_Garbage_Collector::schedule();
		$this->assertSame( $next, wp_next_scheduled( AI_Logger_Garbage_Collector::CRON_HOOK ) );

		// An interval that doesn't exist falls back to the default instead of stopping the cleanup.
		add_filter( 'ai_logger_garbage_collector_cron_interval', fn () => 'nope', 20 );
		AI_Logger_Garbage_Collector::schedule();
		$this->assertSame( 'every_three_hours', wp_get_schedule( AI_Logger_Garbage_Collector::CRON_HOOK ) );
	}

	public function test_scheduled_run_deletes_drafts() {
		$log_id = static::factory()->post->for( 'ai_log' )->create( [
			'post_date'   => date( 'Y-m-d H:i:s', strtotime( '-1 month' ) ),
			'post_status' => 'draft',
		] );

		AI_Logger_Garbage_Collector::run_cleanup();

		$this->assertNull( get_post( $log_id ) );
	}

	public function test_it_runs_cleanup() {
		$this->expectApplied( 'ai_logger_garbage_collector_max_age' )->andReturnInteger();

		$old_log_id = static::factory()->post->for( 'ai_log' )->create( [
			'post_date' => date( 'Y-m-d H:i:s', strtotime( '-1 month' ) ),
		] );

		$recent_log_id = static::factory()->post->for( 'ai_log' )->create();

		AI_Logger_Garbage_Collector::run_cleanup( false );

		$this->assertInstanceOf( \WP_Post::class, get_post( $recent_log_id ) );
		$this->assertNull( get_post( $old_log_id ) );
	}

	public function test_throttled_run_deletes_the_batch_size_oldest_first() {
		add_filter( 'ai_logger_garbage_collector_batch_size', fn () => 2 );

		$oldest = static::factory()->post->for( 'ai_log' )->create( [
			'post_date' => date( 'Y-m-d H:i:s', strtotime( '-10 days' ) ),
		] );
		$middle = static::factory()->post->for( 'ai_log' )->create( [
			'post_date' => date( 'Y-m-d H:i:s', strtotime( '-9 days' ) ),
		] );
		$newest = static::factory()->post->for( 'ai_log' )->create( [
			'post_date' => date( 'Y-m-d H:i:s', strtotime( '-8 days' ) ),
		] );

		AI_Logger_Garbage_Collector::run_cleanup( true );

		// A single throttled run deletes only the batch size, oldest first.
		$this->assertNull( get_post( $oldest ) );
		$this->assertNull( get_post( $middle ) );
		$this->assertInstanceOf( \WP_Post::class, get_post( $newest ) );
	}

	public function test_cleanup_recounts_terms_once() {
		$term_id = static::factory()->term->create( [ 'taxonomy' => Data_Structures::TAXONOMY_LEVEL ] );

		$old_logs = static::factory()->post->for( 'ai_log' )->create_many( 3, [
			'post_date' => date( 'Y-m-d H:i:s', strtotime( '-1 month' ) ),
		] );
		$recent_log = static::factory()->post->for( 'ai_log' )->create();

		foreach ( [ ...$old_logs, $recent_log ] as $log_id ) {
			wp_set_object_terms( $log_id, $term_id, Data_Structures::TAXONOMY_LEVEL );
		}

		$recounts = 0;
		add_action(
			'edited_term_taxonomy',
			function () use ( &$recounts ) {
				$recounts++;
			}
		);

		AI_Logger_Garbage_Collector::run_cleanup( false );

		$this->assertSame( 1, $recounts );
		$this->assertSame( 1, get_term( $term_id )->count );
		$this->assertFalse( wp_defer_term_counting() );
	}
}
