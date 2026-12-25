<?php
namespace AI_Logger\Tests;

use AI_Logger\Handler\Post_Handler;
use AI_Logger\Handler\Post_Meta_Handler;
use Mantle\Testkit\Test_Case;
use Monolog\Handler\TestHandler;

enum Example_Enum: string {
	case Example = 'example';
}

final class Example_Read_Only {
	public function __construct( public readonly string $path ) {}
}

final class Example_Object {
	public string $path = 'C:\new';
}

/**
 * Logs must be saved in the right place, with the values that were logged.
 */
class SavedLogsTest extends Test_Case {
	public function test_context_does_not_leak_to_other_loggers(): void {
		$first  = ai_logger( 'first' );
		$second = ai_logger( 'second' );
		$post   = static::factory()->post->create();

		$first->to_post( 'log', $post )->info( 'One' );
		$second->to_post( 'log', $post )->info( 'Two' );
		ai_logger()->to_post( 'log', $post )->info( 'Three' );

		$logs = get_post_meta( $post, 'log' );

		$this->assertSame( 'first', $logs[0]['context']['context'] );
		$this->assertSame( 'second', $logs[1]['context']['context'] );
		$this->assertArrayNotHasKey( 'context', $logs[2]['context'] );
	}

	public function test_handlers_and_processors_do_not_change_the_shared_logger(): void {
		$handlers   = ai_logger()->logger()->getHandlers();
		$processors = ai_logger()->logger()->getProcessors();

		ai_logger()->to_post( 'log', static::factory()->post->create() );
		ai_logger()->with_handlers( [ new TestHandler() ] );
		ai_logger()->with_processors( [] );
		ai_logger( 'example' );

		$this->assertSame( $handlers, ai_logger()->logger()->getHandlers() );
		$this->assertSame( $processors, ai_logger()->logger()->getProcessors() );
	}

	public function test_values_are_saved_as_logged(): void {
		$object = new Example_Object();
		$values = [
			'path'      => 'C:\new\table',
			'json'      => '{"a":"say \"hi\""}',
			'nested'    => [ 'class' => 'Foo\Bar' ],
			'enum'      => Example_Enum::Example,
			'read_only' => new Example_Read_Only( 'C:\new' ),
			'object'    => $object,
		];

		$post_id = static::factory()->post->create();
		ai_logger()->to_post( 'my_log', $post_id )->error( 'Class Foo\Bar', $values );

		$handler = new Post_Handler();
		ai_logger()->with_handlers( [ $handler ] )->error( 'Class Foo\Bar', $values );
		$handler->process_queue_shutdown();

		$log = get_posts( [ 'post_type' => 'ai_log', 'posts_per_page' => 1 ] )[0];

		wp_cache_flush();

		$this->assertSame( 'Class Foo\Bar', $log->post_title );
		$this->assertStringContainsString( 'C:\\\\new\\\\table', $log->post_content );

		foreach ( [ get_post_meta( $post_id, 'my_log', true ), get_post_meta( $log->ID, '_logger_record', true ) ] as $record ) {
			$this->assertSame( 'Class Foo\Bar', $record['message'] );
			$this->assertEquals( $values, $record['context'] );
		}

		$this->assertSame( 'C:\new', $object->path, "Logging must not change the caller's object." );
	}

	public function test_binary_data_is_made_readable(): void {
		$post_id = static::factory()->post->create();
		$object  = new Example_Object();

		ai_logger()->to_post( 'log', $post_id )->info( 'Binary', [ 'nested' => [ 'body' => "before \xB1\xFF after é" ], 'object' => $object ] );

		$context = get_post_meta( $post_id, 'log', true )['context'];

		$this->assertMatchesRegularExpression( '/^before \S* ?after é$/u', $context['nested']['body'] );
		$this->assertEquals( $object, $context['object'] );
	}

	public function test_binary_data_in_keys_and_objects_is_saved(): void {
		$post_id       = static::factory()->post->create();
		$object        = new Example_Object();
		$object->path  = "x\xB1";
		$body          = "raw \xB1 body";
		$context       = [
			"k\xB1"   => 'v',
			'object'  => $object,
			'closure' => fn () => 1,
		];
		$context['ref'] = &$body;

		ai_logger()->to_post( 'log', $post_id )->info( 'Binary', $context );
		wp_cache_flush();

		$record = get_post_meta( $post_id, 'log', true );

		$this->assertSame( 'Binary', $record['message'] );
		$this->assertContains( 'v', $record['context'] );
		$this->assertStringStartsWith( 'x', $record['context']['object']->path );

		// The caller's values stay the same.
		$this->assertSame( "x\xB1", $object->path );
		$this->assertSame( "raw \xB1 body", $body );
	}

	public function test_meta_key_with_a_backslash(): void {
		$post_id = static::factory()->post->create();

		ai_logger()->to_post( 'My\Plugin_log', $post_id )->error( 'Important' );

		$this->assertSame( 'Important', get_post_meta( $post_id, 'MyPlugin_log', true )['message'] );
	}

	public function test_sanitize_filters_get_the_record(): void {
		$post_id  = static::factory()->post->create();
		$received = [];
		$callback = function ( $value ) use ( &$received ) {
			$received[] = $value['message'] ?? $value;

			return $value;
		};

		add_filter( 'sanitize_post_meta_plain', $callback );
		add_filter( 'sanitize_post_meta_typed_for_post', $callback );

		ai_logger()->to_post( 'plain', $post_id )->info( 'One' );
		ai_logger()->to_post( 'typed', $post_id )->info( 'Two' );

		$this->assertSame( [ 'One', 'Two' ], $received );
		$this->assertSame( 'One', get_post_meta( $post_id, 'plain', true )['message'] );
		$this->assertSame( 'Two', get_post_meta( $post_id, 'typed', true )['message'] );

		// The filter that saves the record must not stay behind.
		add_post_meta( $post_id, 'plain', 'text' );
		$this->assertSame( 'text', get_post_meta( $post_id, 'plain' )[1] );
	}

	public function test_rotate_only_deletes_old_logs(): void {
		$post_id = static::factory()->post->create();
		$log     = fn ( string $date ) => [ 'message' => $date, 'datetime' => new \DateTimeImmutable( $date ) ];

		foreach ( [ $log( '-10 days' ), $log( '-10 days' ), $log( '-6 days' ), $log( 'now' ), [ 'error', 'Old format', [], time() - 10 * DAY_IN_SECONDS ], [ 'error', 'Old format', [], time() ], [ 'message' => 'No date' ] ] as $record ) {
			add_post_meta( $post_id, 'log', $record );
		}

		add_post_meta( $post_id, 'other', $log( '-10 days' ) );

		( new Post_Meta_Handler( $post_id, 'log' ) )->rotate( 7 );

		$this->assertSame( [ '-6 days', 'now', 'Old format', 'No date' ], array_map( fn ( array $record ) => $record['message'] ?? $record[1], get_post_meta( $post_id, 'log' ) ) );
		$this->assertCount( 1, get_post_meta( $post_id, 'other' ) );
	}
}
