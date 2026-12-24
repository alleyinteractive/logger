<?php
namespace AI_Logger\Tests;

use AI_Logger\Data_Structures;
use AI_Logger\Log_List;
use Mantle\Testkit\Test_Case;

class LogListTest extends Test_Case {
	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/admin.php';

		$this->acting_as( 'administrator' );
		set_current_screen( 'edit-ai_log' );
	}

	protected function tearDown(): void {
		unset( $_GET['ai_log_same'] );
		set_current_screen( 'front' );

		parent::tearDown();
	}

	public function test_repeats_need_the_same_message_level_and_context(): void {
		$first   = $this->create_log( 'Failed', 'error', 'api' );
		$repeat  = $this->create_log( 'Failed', 'error', 'api' );
		$level   = $this->create_log( 'Failed', 'info', 'api' );
		$context = $this->create_log( 'Failed', 'error', 'import' );
		$message = $this->create_log( 'Passed', 'error', 'api' );
		$again   = $this->create_log( 'Failed', 'error', 'api' );

		$this->assertSame(
			[ $first => [ $repeat, $again ] ],
			Log_List::group_repeats( array_map( 'get_post', [ $first, $repeat, $level, $context, $message, $again ] ) )
		);
	}

	public function test_columns_are_escaped(): void {
		$log_id = $this->create_log( 'A &lt;log&gt;', 'error', '<b>api</b>' );
		update_post_meta( $log_id, '_logger_record', [ 'extra' => [ 'url' => '/<b>url</b>', 'http_method' => 'GET', 'user' => [ 'user_login' => '<b>me</b>' ] ] ] );

		ob_start();
		foreach ( [ 'ai_log_level', 'ai_log_message', 'ai_log_context', 'ai_log_time' ] as $column ) {
			( new Log_List() )->render_column( $column, $log_id );
		}
		$output = ob_get_clean();

		$this->assertStringNotContainsString( '<b>', $output );
		$this->assertStringContainsString( 'GET /&lt;b&gt;url', $output );
		$this->assertStringContainsString( 'ai-log-level--error', $output );
		$this->assertStringContainsString( 'A &amp;lt;log&amp;gt;', $output );
	}

	public function test_filter_lists_the_most_used_contexts_with_logs(): void {
		foreach ( range( 1, Log_List::MAX_CONTEXTS + 5 ) as $i ) {
			$term_id = static::factory()->term->create( [ 'taxonomy' => Data_Structures::TAXONOMY_CONTEXT, 'name' => "context-{$i}" ] );
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->term_taxonomy, [ 'count' => $i ], [ 'term_id' => $term_id ] );
		}
		static::factory()->term->create( [ 'taxonomy' => Data_Structures::TAXONOMY_CONTEXT, 'name' => 'unused' ] );
		clean_taxonomy_cache( Data_Structures::TAXONOMY_CONTEXT );

		$output = $this->render_filters();

		$this->assertSame( Log_List::MAX_CONTEXTS, substr_count( $output, 'value="context-' ) );
		$this->assertStringNotContainsString( 'value="context-5"', $output );
		$this->assertStringNotContainsString( 'unused', $output );

		// The current choice stays, even if it isn't one of the most used.
		set_query_var( Data_Structures::TAXONOMY_CONTEXT, 'context-5' );
		$this->assertMatchesRegularExpression( "/value=\"context-5\"\s+selected='selected'/", $this->render_filters() );
	}

	public function test_drafts_count_for_the_filter(): void {
		$this->create_log( 'A draft', 'critical', 'draft-context', [ 'post_status' => 'draft' ] );

		$this->assertStringContainsString( 'value="draft-context"', $this->render_filters() );
		$this->assertStringContainsString( 'value="critical"', $this->render_filters() );

		// Counts from before 3.0 are zero for drafts.
		$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->term_taxonomy} SET count = 0" );
		clean_taxonomy_cache( Data_Structures::TAXONOMY_CONTEXT );

		$this->assertStringContainsString( 'value="draft-context"', $this->render_filters() );
	}

	public function test_filter_by_message(): void {
		$log_id = $this->create_log( "It's 100% \"broken\"", 'error', 'api' );
		$same   = $this->create_log( "It's 100% \"broken\"", 'error', 'api' );
		$this->create_log( 'Other', 'error', 'api' );

		$_GET['ai_log_same'] = (string) $log_id;
		$this->assertEqualsCanonicalizing( [ $log_id, $same ], $this->main_query() );

		$class = $this->create_log( 'Class Foo\Bar missing', 'error', 'api' );
		$this->assertSame( 'Class Foo\Bar missing', get_post( $class )->post_title );
		$_GET['ai_log_same'] = (string) $class;
		$this->assertSame( [ $class ], $this->main_query() );

		$_GET['ai_log_same'] = '999999';
		$this->assertSame( [], $this->main_query() );
	}

	public function test_editing_is_removed(): void {
		$list = new Log_List();
		$log  = get_post( $this->create_log( 'A log', 'error', 'api' ) );

		$actions = $list->row_actions( [ 'edit' => '', 'inline hide-if-no-js' => '', 'trash' => '' ], $log );
		$this->assertSame( [ 'ai_log_same', 'trash' ], array_keys( $actions ) );
		$this->assertSame( [ 'trash' => '' ], $list->bulk_actions( [ 'edit' => '', 'trash' => '' ] ) );

		// Other post types aren't changed.
		$post = static::factory()->post->create_and_get();
		$this->assertSame( [ 'edit' => '' ], $list->row_actions( [ 'edit' => '' ], $post ) );
	}

	private function main_query(): array {
		global $wp_query, $wp_the_query;

		$wp_the_query = $wp_query = new \WP_Query();
		$wp_query->query( [ 'post_type' => 'ai_log', 'post_status' => 'any', 'fields' => 'ids' ] );

		return $wp_query->posts;
	}

	private function render_filters(): string {
		ob_start();
		( new Log_List() )->render_filters( 'ai_log' );

		return ob_get_clean();
	}

	private function create_log( string $title, string $level, string $context, array $post = [] ): int {
		$log_id = static::factory()->post->for( 'ai_log' )->create( [ 'post_title' => wp_slash( $title ), ...$post ] );

		wp_set_object_terms( $log_id, $level, Data_Structures::TAXONOMY_LEVEL );
		wp_set_object_terms( $log_id, $context, Data_Structures::TAXONOMY_CONTEXT );

		return $log_id;
	}
}
