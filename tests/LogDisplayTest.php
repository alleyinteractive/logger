<?php
namespace AI_Logger\Tests;

use AI_Logger\Data_Structures;
use AI_Logger\Meta_Box\Post_Meta_Box;
use Mantle\Testkit\Test_Case;

class LogDisplayTest extends Test_Case {
	public function test_nested_values_are_escaped(): void {
		$output = $this->render( [
			'message' => '<b>message</b>',
			'context' => [ 'nested' => [ 'key' => '<b>context</b></textarea>' ], '<b>key</b>' => '<b>text</b>' ],
			'extra'   => [ 'nested' => [ 'key' => '<b>extra</b>' ], 'url' => '/<b>url</b>', 'user' => [ 'user_login' => '<b>user</b>' ] ],
		] );

		$this->assertStringNotContainsString( '<b>', $output );

		foreach ( [ 'message', 'context', 'extra', 'key', 'text' ] as $value ) {
			$this->assertStringContainsString( "&lt;b&gt;{$value}", $output );
		}
	}

	public function test_the_post_is_linked(): void {
		$this->acting_as( 'administrator' );
		grant_super_admin( get_current_user_id() );

		$post_id = static::factory()->post->create();

		$this->assertMatchesRegularExpression( "~<dd>\s*<a href=\"[^\"]*post\.php\?post={$post_id}&#038;action=edit\">{$post_id}</a>\s*</dd>~", $this->render( [ 'context' => [ 'post_id' => $post_id ] ] ) );
		$this->assertMatchesRegularExpression( '~<dd>\s*999999\s*</dd>~', $this->render( [ 'context' => [ 'post_id' => 999999 ] ] ) );
	}

	public function test_the_source_is_open(): void {
		$frame = function ( string $file, int $line ): \AI_Logger\Backtrace\Frame {
			$frame          = new \AI_Logger\Backtrace\Frame( $file, $line, null, 'run' );
			$frame->snippet = [ $line - 1 => 'before();', $line => 'current();' ];

			return $frame;
		};

		$output = $this->render( [ 'extra' => [ 'backtrace' => [ $frame( '/srv/wp-content/plugins/log.php', 20 ), $frame( '/srv/wp-content/plugins/rest.php', 10 ), $frame( '/srv/wp-includes/plugin.php', 5 ) ] ] ] );

		$this->assertSame( 1, substr_count( $output, 'ai-log-step" open' ) );
		$this->assertMatchesRegularExpression( '~open>\s*<summary><code[^>]*>run</code> <span[^>]*>wp-content/plugins/rest\.php:10</span>[^\n]*First site code~', $output );
		// The request started in WordPress, before the site's code.
		$this->assertMatchesRegularExpression( '~<strong>WordPress</strong>\s*<span class="ai-log-muted">· 1 step</span>\s*<span class="ai-log-note">Started here~', $output );
		$this->assertSame( 2, substr_count( $output, 'Started here' ) );
		$this->assertStringContainsString( 'data-ai-log-expand-all hidden', $output );
		$this->assertMatchesRegularExpression( '~log\.php:20</span>[^\n]*Logged here~', $output );
		$this->assertStringContainsString( 'data-line="10" aria-current="true">current();', $output );
		$this->assertStringContainsString( '<pre class="ai-log-code"><code><span', $output );
	}

	public function test_a_single_step_has_every_label(): void {
		$output = $this->render( [ 'extra' => [ 'backtrace' => [ new \AI_Logger\Backtrace\Frame( '/srv/wp-content/plugins/a.php', 3, null, 'run' ) ] ] ] );

		$this->assertMatchesRegularExpression( '~Started here</span> <span[^>]*>First site code</span> <span[^>]*>Logged here~', $output );
	}

	public function test_the_hook_between_two_plugins_is_named(): void {
		$hook       = new \AI_Logger\Backtrace\Frame( '/srv/wp-includes/plugin.php', 205, null, 'apply_filters' );
		$hook->hook = 'a_<b>filter</b>';
		$output     = $this->render( [
			'extra' => [
				'backtrace' => [
					new \AI_Logger\Backtrace\Frame( '/srv/wp-content/plugins/one/inc/a.php', 3, null, 'log', 'Example/One' ),
					$hook,
					new \AI_Logger\Backtrace\Frame( '/srv/wp-content/themes/two/functions.php', 9, null, '{closure:Two\run():5}' ),
				],
			],
		] );

		$this->assertMatchesRegularExpression( '~ai-log-owner">theme: two</h4>.*<code title="{closure[^>]*>functions\.php:9</code> <span[^>]*>closure</span>~s', $output );
		$this->assertStringContainsString( '<strong>WordPress</strong> ran the <code>a_&lt;b&gt;filter&lt;/b&gt;</code> filter', $output );
		$this->assertMatchesRegularExpression( '~ai-log-owner">plugin: one</h4>.*<code title="Example\\\\One::log">One::log</code> <span[^>]*>inc/a\.php:3</span>~s', $output );
	}

	public function test_entities_in_values_are_kept(): void {
		$output = $this->render( [
			'message' => 'A &lt;b&gt; message',
			'context' => [ 'url' => 'https://example.com/?a=1&amp;b=2', 'list' => [ '&lt;p&gt;' ] ],
		] );

		$this->assertStringContainsString( 'A &amp;lt;b&amp;gt; message', $output );
		$this->assertStringContainsString( 'a=1&amp;amp;b=2', $output );
		$this->assertStringContainsString( '&amp;lt;p&amp;gt;', $output );
	}

	public function test_empty_values_are_shown_as_words(): void {
		$output = $this->render( [ 'context' => [ 'no' => false, 'nothing' => null, 'blank' => '' ] ] );

		foreach ( [ 'false', 'null', '(empty string)' ] as $word ) {
			$this->assertStringContainsString( "<em class=\"ai-log-word\">{$word}</em>", $output );
		}
	}

	public function test_can_be_rendered_twice(): void {
		$this->assertNotSame( '', $this->render( [] ) );
		$this->assertNotSame( '', $this->render( [] ) );
	}

	public function test_displaying_a_log_does_not_change_it(): void {
		$post = static::factory()->post->create_and_get( [ 'post_type' => Data_Structures::POST_TYPE ] );

		update_post_meta( $post->ID, '_logger_record', $this->record( [ 'context' => [ 'a' => "b\nc" ] ] ) );

		$before = maybe_serialize( get_post_meta( $post->ID, '_logger_record', true ) );

		ob_start();
		( new Data_Structures() )->render_meta_box( $post );
		ob_end_clean();

		wp_cache_flush();

		$this->assertSame( $before, maybe_serialize( get_post_meta( $post->ID, '_logger_record', true ) ) );
	}

	public function test_logs_of_a_post_are_escaped(): void {
		$post = static::factory()->post->create_and_get();

		add_post_meta( $post->ID, 'my_log', $this->record( [ 'message' => '<b>message</b>', 'context' => [ 'key' => '<b>data</b>' ] ] ) );

		ob_start();
		( new Post_Meta_Box( 'my_log', 'My log' ) )->render_meta_box( $post );
		$output = ob_get_clean();

		$this->assertStringNotContainsString( '<b>', $output );
		$this->assertStringContainsString( '&lt;b&gt;data', $output );
	}

	public function test_only_logs_link_back_to_the_list(): void {
		$render = function ( string $post_type ): string {
			ob_start();
			( new Data_Structures() )->render_back_link( static::factory()->post->create_and_get( [ 'post_type' => $post_type ] ) );

			return ob_get_clean();
		};

		$this->assertStringContainsString( 'edit.php?post_type=ai_log"', $render( Data_Structures::POST_TYPE ) );
		$this->assertSame( '', $render( 'post' ) );
	}

	public function test_logs_are_read_only(): void {
		$this->acting_as( 'administrator' );

		$this->assertFalse( current_user_can( get_post_type_object( Data_Structures::POST_TYPE )->cap->create_posts ) );
		$this->assertFalse( post_type_supports( Data_Structures::POST_TYPE, 'title' ) );
		$this->assertFalse( get_taxonomy( Data_Structures::TAXONOMY_CONTEXT )->meta_box_cb );
		$this->assertFalse( get_taxonomy( Data_Structures::TAXONOMY_LEVEL )->meta_box_cb );
	}

	private function record( array $record ): array {
		return array_merge(
			[
				'message'    => 'Message',
				'level_name' => 'ERROR',
				'channel'    => 'test',
				'datetime'   => new \DateTimeImmutable(),
				'context'    => [],
				'extra'      => [],
			],
			$record
		);
	}

	private function render( array $record ): string {
		$post = static::factory()->post->create_and_get( [ 'post_type' => Data_Structures::POST_TYPE ] );

		update_post_meta( $post->ID, '_logger_record', $this->record( $record ) );

		ob_start();
		( new Data_Structures() )->render_meta_box( $post );

		return ob_get_clean();
	}
}
