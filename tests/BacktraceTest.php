<?php
namespace AI_Logger\Tests;

use AI_Logger\Backtrace\Frame;
use AI_Logger\Log_View;
use Mantle\Testkit\Test_Case;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use WP_REST_Request;

/**
 * Writes logs from real requests with an example plugin, and checks the story that
 * their backtraces tell.
 */
class BacktraceTest extends Test_Case {
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		// The files must be in the plugins folder, like on a site.
		foreach ( [ 'logger-example/third-party/acme/importer/importer.php', 'logger-example/class-service.php', 'logger-example/logger-example.php', 'logger-example-listener/logger-example-listener.php' ] as $file ) {
			wp_mkdir_p( dirname( WP_PLUGIN_DIR . "/{$file}" ) );
			copy( __DIR__ . "/fixtures/{$file}", WP_PLUGIN_DIR . "/{$file}" );
		}
	}

	protected function setUp(): void {
		parent::setUp();

		add_filter( 'ai_logger_should_write_on_shutdown', '__return_false' );

		// Hooks are reset after each test, so add them again.
		if ( ! function_exists( 'Logger_Example\write_log' ) ) {
			require_once WP_PLUGIN_DIR . '/logger-example/logger-example.php';
			require_once WP_PLUGIN_DIR . '/logger-example-listener/logger-example-listener.php';
		} else {
			add_action( 'rest_api_init', 'Logger_Example\register_routes' );
			add_filter( 'pre_http_request', 'Logger_Example\log_http_request', 10, 3 );
			add_action( 'save_post', 'Logger_Example\log_saved_post', 10, 2 );
			add_action( 'logger_example_cron', 'Logger_Example\run_cron' );
			add_action( 'wp_ajax_logger_example', 'Logger_Example\run_ajax' );
			add_action( 'logger_example_imported', 'Logger_Example_Listener\log_import' );
			add_filter( 'logger_example_title', 'Logger_Example_Listener\filter_title' );
			add_action( 'logger_example_title_changed', 'Logger_Example_Listener\log_title' );
		}
	}

	#[DataProvider( 'data_requests' )]
	public function test_the_story_of_a_rest_request( string $route, array $story ): void {
		$this->acting_as( 'administrator' );

		unset( $GLOBALS['wp_rest_server'] );
		$response = rest_do_request( new WP_REST_Request( 'GET', "/logger-example/v1/{$route}" ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assert_story( $story );
	}

	public static function data_requests(): array {
		return [
			'REST'                  => [
				'rest',
				[ 'logger-example: Service::rest, Service::import, Logger_Example\write_log' ],
			],
			'through WordPress'     => [
				'http',
				[
					'logger-example: Service::http',
					'(WordPress ran pre_http_request)',
					'logger-example: Logger_Example\log_http_request, Logger_Example\write_log',
				],
			],
			'another plugin'        => [
				'hook',
				[
					'logger-example: Service::hook',
					'(WordPress ran logger_example_imported)',
					'logger-example-listener: Logger_Example_Listener\log_import',
					'logger-example: Logger_Example\write_log',
				],
			],
			'nested hooks'          => [
				'nested',
				[
					'logger-example: Service::nested',
					'(WordPress ran logger_example_title)',
					'logger-example-listener: Logger_Example_Listener\filter_title',
					'(WordPress ran logger_example_title_changed)',
					'logger-example-listener: Logger_Example_Listener\log_title',
					'logger-example: Logger_Example\write_log',
				],
			],
			'saved post'            => [
				'save',
				[
					'logger-example: Service::save',
					'(WordPress ran save_post)',
					'logger-example: Logger_Example\log_saved_post, Logger_Example\write_log',
				],
			],
			'closure'               => [
				'closure',
				[ 'logger-example: Service::closure, array_map, -, Logger_Example\write_log' ],
			],
			'package with callback' => [
				'package',
				[ 'logger-example: Service::package', '(acme/importer)', 'logger-example: -, Logger_Example\write_log' ],
			],
			'exception'             => [
				'exception',
				[ 'logger-example: Service::exception, Logger_Example\write_log' ],
			],
		];
	}

	public function test_the_story_of_a_cron_event(): void {
		wp_schedule_single_event( time() - 1, 'logger_example_cron' );

		// What wp-cron.php does for each event.
		do_action_ref_array( 'logger_example_cron', [] );

		$this->assert_story( [ '(WordPress ran logger_example_cron)', 'logger-example: Logger_Example\run_cron, Service::import, Logger_Example\write_log' ] );
	}

	public function test_the_story_of_an_ajax_request(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', fn () => fn () => throw new RuntimeException( 'Stop' ) );

		ob_start();

		try {
			do_action( 'wp_ajax_logger_example' );
		} catch ( RuntimeException ) {
			// WordPress stops here on a site.
			array_pop( $GLOBALS['wp_current_filter'] );
		} finally {
			ob_end_clean();
		}

		$this->assert_story( [ '(WordPress ran wp_ajax_logger_example)', 'logger-example: Logger_Example\run_ajax, Service::import, Logger_Example\write_log' ] );
	}

	public function test_the_story_of_a_command(): void {
		\Logger_Example\run_command();

		$this->assert_story( [ 'logger-example: Logger_Example\run_command, Service::import, Logger_Example\write_log' ] );
	}

	/**
	 * WordPress keeps a hook in its list when an exception stopped it.
	 */
	public function test_hooks_are_left_out_when_they_do_not_match(): void {
		add_action( 'logger_example_broken', fn () => throw new RuntimeException( 'Broken' ) );

		try {
			do_action( 'logger_example_broken' );
		} catch ( RuntimeException ) {
			$this->assertSame( [ 'logger_example_broken' ], $GLOBALS['wp_current_filter'] );
		}

		// Without the name in the code, which is the other place to find it.
		$hook = 'logger_example_cron';
		do_action( $hook );
		$GLOBALS['wp_current_filter'] = [];

		$this->assertSame( [], array_filter( array_column( $this->get_view()->backtrace(), 'hook' ) ) );
	}

	public function test_hook_values_are_not_saved(): void {
		// Not written out, because the code of this test is saved with the log.
		$value = str_repeat( 'secret', 3 );
		apply_filters( 'logger_example_title', $value );

		$log = get_posts( [ 'post_type' => 'ai_log', 'posts_per_page' => 1 ] )[0];

		$this->assertStringNotContainsString( $value, serialize( get_post_meta( $log->ID, '_logger_record', true )['extra'] ) );
		$this->assertContains( "apply_filters( 'logger_example_title' )", array_column( $this->get_view()->backtrace(), 'call' ) );
	}

	/**
	 * Logs from before 3.0.0 only have the code that ran the hook.
	 */
	#[DataProvider( 'data_old_logs' )]
	public function test_hooks_of_old_logs( string $code, string $hook ): void {
		$caller          = new Frame( '/srv/wp-includes/http.php', 20, null, 'request', 'WP_Http' );
		$caller->snippet = [ 19 => "do_action( 'other' );", 20 => $code ];

		$view = new Log_View( [
			'extra' => [
				'backtrace' => [
					new Frame( '/srv/wp-content/plugins/a/a.php', 5, null, 'log' ),
					new Frame( '/srv/wp-includes/class-wp-hook.php', 341, null, 'apply_filters', 'WP_Hook' ),
					new Frame( '/srv/wp-includes/plugin.php', 205, null, 'apply_filters' ),
					$caller,
				],
			],
		] );

		$this->assertSame( $hook, $view->backtrace_groups()[0]['hook'] );
		$this->assertTrue( $view->backtrace_groups()[0]['is_filter'] );
	}

	public static function data_old_logs(): array {
		return [
			'name'          => [ "\$args = apply_filters( 'http_request_args', \$args, \$url );", 'http_request_args' ],
			'double quotes' => [ '$args = apply_filters("http_request_args", $args);', 'http_request_args' ],
			'variable name' => [ 'apply_filters( "save_{$type}", $args );', '' ],
			'two hooks'     => [ "apply_filters( 'a', apply_filters( 'b', 1 ) );", '' ],
			'other hook'    => [ "do_action( 'a' );", '' ],
		];
	}

	#[DataProvider( 'data_owners' )]
	public function test_owner( string $file, string $owner ): void {
		$this->assertSame( $owner, Log_View::owner( $file ) );
	}

	public static function data_owners(): array {
		return [
			[ '/srv/wp-content/plugins/example/inc/plugins/a.php', 'plugin: example' ],
			[ '/srv/wp-content/plugins/hello.php', 'plugin: hello' ],
			[ '/srv/wp-content/mu-plugins/loader.php', 'mu-plugin: loader' ],
			[ '/srv/wp-content/client-mu-plugins/example/a.php', 'mu-plugin: example' ],
			[ '/srv/wp-content/themes/example/functions.php', 'theme: example' ],
			[ '/srv/web/app/plugins/example/a.php', 'plugin: example' ],
			[ '/home/plugins/site/wp-content/themes/example/a.php', 'theme: example' ],
			[ '/srv/wp-content/plugins/example/vendor/acme/importer/src/a.php', 'package: acme/importer' ],
			[ '/srv/vendor/a/b/vendor/acme/importer/a.php', 'package: acme/importer' ],
			[ '/srv/wp-content/plugins/example/vendor/autoload.php', 'plugin: example' ],
			[ "/srv/wp-content/plugins/example/a.php(12) : eval()'d code", 'plugin: example' ],
			[ '/srv/wp-content/object-cache.php', 'Site code' ],
			[ '/srv/wp-includes/plugin.php', 'WordPress' ],
			[ '/srv/index.php', 'WordPress' ],
			[ 'phar:///usr/local/bin/wp/php/boot-phar.php', 'WP-CLI' ],
			[ 'phar:///usr/local/bin/wp-cli.phar/vendor/wp-cli/wp-cli/php/a.php', 'WP-CLI' ],
			[ 'phar:///usr/local/bin/tool.phar/a.php', 'tool' ],
			[ '/usr/local/bin/wp', 'WP-CLI' ],
			[ '', '' ],
		];
	}

	/**
	 * The folder of WordPress can have a short name, such as "/wp/".
	 */
	public function test_only_the_start_of_a_path_is_shortened(): void {
		$path = fn ( string $file ) => ( new Log_View( [ 'extra' => [ 'backtrace' => [ new Frame( $file, 1, null, 'run' ) ] ] ] ) )->backtrace()[0]['path'];

		$this->assertSame( 'index.php', $path( ABSPATH . 'index.php' ) );
		$this->assertSame( 'phar:///bin' . ABSPATH . 'a.php', $path( 'phar:///bin' . ABSPATH . 'a.php' ) );
	}

	/**
	 * Check the part of the story that comes after the tests started the request.
	 *
	 * @param string[] $expected One line per group.
	 */
	private function assert_story( array $expected ): void {
		$story = [];

		foreach ( $this->get_view()->backtrace_groups() as $group ) {
			$owners = preg_replace( '~\b(?:plugin|package): ~', '', implode( ' → ', $group['owners'] ) );

			$story[] = $group['is_site_code']
				? "{$owners}: " . implode( ', ', array_map( fn ( array $step ) => $step['name'] ?: '-', $group['steps'] ) )
				: '(' . $owners . ( $group['hook'] ? " ran {$group['hook']}" : '' ) . ')';
		}

		// The steps before that are from PHPUnit, in the same group as WordPress.
		$story = array_slice( $story, -count( $expected ) );

		if ( str_starts_with( $expected[0], '(WordPress ran' ) ) {
			$story[0] = preg_replace( '~^\(.*(?=WordPress ran)~', '(', $story[0] );
		}

		$this->assertSame( $expected, $story );
	}

	private function get_view(): Log_View {
		wp_cache_flush();

		$log = get_posts( [ 'post_type' => 'ai_log', 'posts_per_page' => 1, 'orderby' => 'ID' ] )[0];

		return new Log_View( get_post_meta( $log->ID, '_logger_record', true ) );
	}
}
