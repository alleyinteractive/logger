<?php
namespace AI_Logger\Tests;

use Mantle\Testkit\Test_Case;
use Monolog\Logger;

use function Mantle\Support\Helpers\capture;

class ObjectLogDisplayTest extends Test_Case {
	public function test_context_and_extra_are_escaped(): void {
		$post = static::factory()->post->create_and_get();

		add_post_meta(
			$post->ID,
			'test_log',
			[
				'message'    => 'Message',
				'channel'    => 'test',
				'level'      => Logger::INFO,
				'level_name' => 'INFO',
				'datetime'   => new \DateTimeImmutable(),
				'context'    => [ 'key' => '<b>context' ],
				'extra'      => [ 'key' => '<b>extra' ],
			]
		);

		$output = capture( fn () => ai_logger_post_meta_box( 'test_log', 'Test Log' )->render_meta_box( $post ) );

		$this->assertStringNotContainsString( '<b>', $output );
		$this->assertStringContainsString( '&lt;b&gt;context', $output );
		$this->assertStringContainsString( '&lt;b&gt;extra', $output );
	}
}
