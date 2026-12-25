<?php
namespace AI_Logger\Tests;

use AI_Logger\Log_View;
use Mantle\Testkit\Test_Case;
use PHPUnit\Framework\Attributes\DataProvider;

class LogViewTest extends Test_Case {
	#[DataProvider( 'data_values' )]
	public function test_format_value( mixed $value, string $text, ?string $raw = null ): void {
		$formatted = Log_View::format_value( $value );

		$this->assertSame( $text, $formatted['text'] );
		$this->assertSame( $raw ?? $text, $formatted['raw'] );
	}

	public static function data_values(): array {
		return [
			'true'                     => [ true, 'true' ],
			'false'                    => [ false, 'false' ],
			'null'                     => [ null, 'null' ],
			'empty string'             => [ '', '(empty string)', '' ],
			'zero'                     => [ 0, '0' ],
			'text zero'                => [ '0', '0' ],
			'text'                     => [ "Two\nlines", "Two\nlines" ],
			'the word null'            => [ 'null', 'null' ],
			'slashes and accents'      => [ [ 'https://example.com/é' ], "[\n    \"https://example.com/é\"\n]" ],
			'line breaks in an array'  => [ [ "a\r\n\tb" ], "[\n    \"a\n\tb\"\n]", "[\n    \"a\\r\\n\\tb\"\n]" ],
			'a backslash before an n'  => [ [ 'C:\new' ], "[\n    \"C:\\\\new\"\n]" ],
			'JSON text'                => [ '{"a":"b\/c"}', "{\n    \"a\": \"b/c\"\n}", '{"a":"b\/c"}' ],
			'text that looks like JSON' => [ '[error] failed', '[error] failed' ],
			'invalid number'           => [ [ 'a' => INF ], "{\n    \"a\": 0\n}" ],
			'empty array'              => [ [], '[]' ],
		];
	}

	public function test_backtrace_goes_from_the_request_to_the_log(): void {
		$view = new Log_View( [
			'extra' => [
				'backtrace' => [
					$this->frame( '/srv/www/wp-content/plugins/example/logging.php' ),
					$this->frame( '/srv/www/wp-content/plugins/example/vendor/package/file.php' ),
					$this->frame( '/srv/www/wp-content/plugins/example/rest.php', 'Example/Rest' ),
					$this->frame( '/srv/www/wp-includes/class-wp-hook.php', 'WP_Hook' ),
					$this->frame( '/srv/www/wp-settings.php' ),
				],
			],
		] );

		$groups = $view->backtrace_groups();

		$this->assertSame( [ false, true, false, true ], array_column( $groups, 'is_site_code' ) );
		$this->assertSame( 'wp-settings.php', basename( $groups[0]['steps'][0]['path'] ) );
		$this->assertSame( 'wp-content/plugins/example/logging.php', $groups[3]['steps'][0]['path'] );

		// The first file of the site is where to look, not the helper that wrote the log.
		$this->assertSame( 'wp-content/plugins/example/rest.php', $view->source()['path'] );
		$this->assertSame( 'Example\Rest::method', $view->source()['call'] );
	}

	public function test_site_code_can_be_filtered(): void {
		$view = new Log_View( [ 'extra' => [ 'backtrace' => [ $this->frame( '/srv/wp-content/plugins/a.php' ), $this->frame( '/srv/wp-content/mu-plugins/host.php' ) ] ] ] );

		$this->assertSame( 'wp-content/mu-plugins/host.php', $view->source()['path'] );

		add_filter( 'ai_logger_is_site_code', fn ( bool $is_site_code, string $file ) => $is_site_code && ! str_contains( $file, 'host.php' ), 10, 2 );

		$this->assertSame( 'wp-content/plugins/a.php', $view->source()['path'] );
	}

	public function test_a_repeated_step_is_only_the_source_once(): void {
		$frame = $this->frame( '/srv/wp-content/plugins/a.php' );
		$view  = new Log_View( [ 'extra' => [ 'backtrace' => [ $frame, $frame ] ] ] );

		$this->assertCount( 1, array_filter( $view->backtrace(), fn ( array $step ) => $step === $view->source() ) );
	}

	#[DataProvider( 'data_post_ids' )]
	public function test_post_id( mixed $value, int $expected ): void {
		$this->assertSame( $expected, ( new Log_View( [ 'context' => [ 'post_id' => $value ] ] ) )->post_id() );
	}

	public static function data_post_ids(): array {
		return [ [ 12, 12 ], [ '12', 12 ], [ 0, 0 ], [ -5, 0 ], [ '12abc', 0 ], [ null, 0 ], [ [ 12 ], 0 ], [ 1.5, 0 ] ];
	}

	#[DataProvider( 'data_code' )]
	public function test_highlight_keeps_every_line( string $code ): void {
		$lines  = explode( "\n", $code );
		$lines  = array_combine( range( 10, 9 + count( $lines ) ), $lines );
		$result = Log_View::highlight( $lines );

		$this->assertSame( $lines, array_map( fn ( string $line ) => html_entity_decode( strip_tags( $line ), ENT_QUOTES ), $result ) );
	}

	public static function data_code(): array {
		return [
			'function'            => [ "function a( \$b ) {\n\treturn \"x {\$b}\" . 'y';\n}" ],
			'inside a comment'    => [ " * A comment, if you will.\n */\npublic function a() {" ],
			'inside HTML'         => [ "<p class=\"a\">\n<?php echo \$a; ?>\n</p>" ],
			'open comment'        => [ "/**\n * Never closed" ],
			'open string'         => [ "\$a = 'never closed;\n\$b" ],
			'heredoc'             => [ "\$a = <<<EOT\n<b>{\$c}</b>\nEOT;" ],
			'blank lines'         => [ "\n\n\$a;\n" ],
			'entities'            => [ "echo '&amp; <script>';" ],
		];
	}

	public function test_highlight_accepts_a_line_with_a_line_break(): void {
		$this->assertSame( [ 1, 2 ], array_keys( Log_View::highlight( [ 1 => "a\nb", 2 => 'c' ] ) ) );
	}

	public function test_highlight_colors(): void {
		$this->assertSame(
			[ 5 => '<span class="ai-log-code__keyword">return</span> <span class="ai-log-code__variable">$a</span>; <span class="ai-log-code__comment">// &lt;b&gt;</span>' ],
			Log_View::highlight( [ 5 => 'return $a; // <b>' ] )
		);
	}

	/**
	 * A saved log must not be able to show any file of the server.
	 */
	public function test_current_code_only_reads_php_in_wp_content(): void {
		$file = WP_CONTENT_DIR . '/logger-example.php';
		file_put_contents( $file, implode( "\n", array_map( fn ( int $i ) => "line {$i}", range( 1, 50 ) ) ) );
		file_put_contents( WP_CONTENT_DIR . '/logger-example.txt', 'secret' );

		$code = fn ( string $path, int $line ) => Log_View::current_code( [ 'path' => $path, 'line' => $line ] );

		$this->assertSame( 'line 30', $code( 'wp-content/logger-example.php', 30 )[30] );
		$this->assertCount( 20, $code( 'wp-content/logger-example.php', 30 ) );
		$this->assertSame( 'line 1', $code( 'wp-content/logger-example.php', 1 )[1] );

		foreach ( [ [ 'wp-content/logger-example.php', 0 ], [ 'wp-content/logger-example.php', 51 ], [ 'wp-content/logger-example.txt', 1 ], [ 'wp-content/../wp-load.php', 1 ], [ 'wp-content/missing.php', 1 ], [ "wp-content/a\0.php", 1 ], [ 'wp-config.php', 1 ], [ '/etc/passwd', 1 ], [ 'wp-content/php://filter/x.php', 1 ] ] as [ $path, $line ] ) {
			$this->assertSame( [], $code( $path, $line ), $path );
		}

		unlink( $file );
		unlink( WP_CONTENT_DIR . '/logger-example.txt' );
	}

	#[DataProvider( 'data_files' )]
	public function test_site_code( string $file, bool $is_site_code ): void {
		$view = new Log_View( [ 'extra' => [ 'backtrace' => [ $this->frame( $file ) ] ] ] );

		$this->assertSame( $is_site_code, $view->backtrace()[0]['is_site_code'] );
	}

	public static function data_files(): array {
		return [
			[ '/srv/wp-content/plugins/wp-example/wp-example.php', true ],
			[ '/srv/wp-content/themes/example/index.php', true ],
			[ "/srv/wp-content/plugins/a.php(12) : eval()'d code", true ],
			[ '/srv/app/plugins/example.php', true ],
			[ '/srv/index.php', false ],
			[ '/srv/wp-load.php', false ],
			[ '/srv/wp-content/mu-plugins/a/vendor/b.php', false ],
			[ '/srv/wp-content/plugins/a/third-party/b.php', false ],
			[ 'phar:///usr/local/bin/wp/php/boot-phar.php', false ],
			[ '/usr/local/bin/wp', false ],
			[ 'unknown', false ],
		];
	}

	public function test_old_backtraces_are_supported(): void {
		$view = new Log_View( [
			'extra' => [
				'backtrace' => [
					[ 'file' => '/srv/wp-content/plugins/a.php', 'line' => 12, 'function' => 'run', 'class' => 'A' ],
					[ 'function' => 'no_file' ],
				],
			],
		] );

		$steps = $view->backtrace();

		$this->assertSame( 'no_file', $steps[0]['call'] );
		$this->assertSame( 'A::run', $steps[1]['call'] );
		$this->assertSame( 12, $steps[1]['line'] );
	}

	public function test_markdown(): void {
		$view = new Log_View( [
			'message'    => "Request\nfailed",
			'level_name' => 'ERROR',
			'datetime'   => new \DateTimeImmutable( '2026-01-02 03:04:05', new \DateTimeZone( 'America/New_York' ) ),
			'context'    => [ 'context' => 'api', 'body' => '```js```', 'post_id' => 12 ],
			'extra'      => [
				'url'         => '/example',
				'http_method' => 'POST',
				'user'        => [ 'user_login' => 'editor', 'user_email' => 'editor@example.com' ],
				'backtrace'   => [ $this->frame( '/srv/wp-content/plugins/a.php' ) ],
			],
		] );

		$this->assertSame(
			<<<'MD'
			## Request failed

			- **Level:** ERROR
			- **Context:** api
			- **Time:** 2026-01-02 08:04:05 UTC
			- **Request:** POST /example
			- **Post:** 12
			- **User:** editor
			- **Source:** wp-content/plugins/a.php:7 method

			### Data

			````json
			{
			    "body": "```js```",
			    "post_id": 12
			}
			````

			### Backtrace, from the request to the log

			```
			wp-content/plugins/a.php:7 method
			```

			MD,
			$view->to_markdown()
		);
	}

	public function test_incomplete_records(): void {
		foreach ( [ [], [ 'context' => 'front-end', 'extra' => null, 'datetime' => 'nope' ], [ 'context' => [ 'context' => [ 'array' ] ] ] ] as $record ) {
			$view = new Log_View( $record );

			$this->assertNull( $view->datetime() );
			$this->assertSame( '', $view->context() );
			$this->assertSame( [], $view->backtrace_groups() );
			$this->assertSame( [], $view->server_details() );
			$this->assertStringStartsWith( '## ', $view->to_markdown() );
		}
	}

	private function frame( string $file, ?string $class = null ): \AI_Logger\Backtrace\Frame {
		return new \AI_Logger\Backtrace\Frame( $file, 7, null, 'method', $class );
	}
}
