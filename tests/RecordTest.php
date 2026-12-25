<?php
namespace AI_Logger\Tests;

use AI_Logger\Handler\Post_Handler;
use Mantle\Testkit\Test_Case;

/**
 * Saved logs must look the same with every supported Monolog version.
 */
class RecordTest extends Test_Case {
	public function test_saved_records_have_the_same_structure(): void {
		$post_id = static::factory()->post->create();

		ai_logger()->to_post( 'log_key', $post_id )->warning( 'Post log', [ 'context' => 'example' ] );

		$handler = new Post_Handler();
		ai_logger()->with_handlers( [ $handler ] )->warning( 'Site log', [ 'context' => 'example' ] );
		$handler->process_queue_shutdown();

		$log_id = get_posts( [ 'post_type' => 'ai_log', 'title' => 'Site log', 'fields' => 'ids' ] )[0];

		foreach ( [ get_post_meta( $post_id, 'log_key', true ), get_post_meta( $log_id, '_logger_record', true ) ] as $record ) {
			$this->assertIsArray( $record );
			$this->assertEqualsCanonicalizing(
				[ 'message', 'context', 'level', 'level_name', 'channel', 'datetime', 'extra', 'formatted' ],
				array_keys( $record )
			);
			$this->assertSame( 'example', $record['context']['context'] );
			$this->assertSame( 300, $record['level'] );
			$this->assertSame( 'WARNING', $record['level_name'] );
			$this->assertStringContainsString( 'WARNING', $record['formatted'] );
			$this->assertArrayHasKey( 'php_version', $record['extra'] );
			// Both classes can be read with every supported Monolog version.
			$this->assertContains( $record['datetime']::class, [ \DateTimeImmutable::class, \Monolog\DateTimeImmutable::class ] );
		}
	}
}
