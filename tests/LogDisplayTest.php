<?php
namespace AI_Logger\Tests;

use AI_Logger\Data_Structures;
use Mantle\Testkit\Test_Case;

class LogDisplayTest extends Test_Case {
	public function test_nested_values_are_escaped(): void {
		$post = static::factory()->post->create_and_get( [ 'post_type' => Data_Structures::POST_TYPE ] );

		update_post_meta(
			$post->ID,
			'_logger_record',
			[
				'message'  => 'Message',
				'channel'  => 'test',
				'datetime' => new \DateTimeImmutable(),
				'context'  => [ 'nested' => [ 'key' => '<b>context</b>' ] ],
				'extra'    => [ 'nested' => [ 'key' => '<b>extra</b>' ] ],
			]
		);

		ob_start();
		( new Data_Structures() )->render_meta_box( $post );
		$output = ob_get_clean();

		$this->assertStringNotContainsString( '<b>', $output );
		$this->assertStringContainsString( '&lt;b&gt;context', $output );
		$this->assertStringContainsString( '&lt;b&gt;extra', $output );
	}
}
