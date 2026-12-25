<?php
namespace AI_Logger\Tests\Handler;

use AI_Logger\Backtrace\Frame;
use AI_Logger\Handler\Post_Handler;
use Mantle\Testkit\Test_Case;
use Monolog\Logger;
use WP_Post;

class PostHandlerTest extends Test_Case {
	protected Logger $logger;

	protected function setUp(): void {
		parent::setUp();

		$this->logger = new Logger( 'test', [
			new Post_Handler(),
		] );

		// Prevent logging on shutdown by default.
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		add_filter( 'ai_logger_should_write_on_shutdown', '__return_false' );
	}

	public function test_generates_a_backtrace(): void {
		$this->logger->info( 'a message to log' );

		$log = $this->get_last_log();

		$this->assertNotNull( $log );

		$record = get_post_meta( $log->ID, '_logger_record', true );

		$this->assertNotEmpty( $record['extra']['backtrace'] );
		$this->assertContainsOnlyInstancesOf( Frame::class, $record['extra']['backtrace'] );
	}

	protected function get_last_log(): ?WP_Post {
		$logs = get_posts( [ 'post_type' => 'ai_log', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'DESC' ] );

		return array_shift( $logs );
	}

	/**
	 * The code of the request must be saved, not only of the helpers around the log.
	 */
	public function test_code_is_saved_for_the_start_of_the_request(): void {
		$handler = new class() extends Post_Handler {
			public function choose( array $files, int $limit ): array {
				return $this->get_code_frames( array_map( fn ( string $file ) => new \AI_Logger\Backtrace\Frame( $file, 1, null, 'run' ), $files ), $limit );
			}
		};

		$site = '/srv/wp-content/plugins/a.php';
		$core = '/srv/wp-includes/plugin.php';

		$this->assertSame( [ 0, 3 ], $handler->choose( [ $site, $core, $core, $site, $core ], 8 ) );
		$this->assertSame( [ 0, 4, 5 ], $handler->choose( array_fill( 0, 6, $site ), 3 ) );
		$this->assertSame( [ 5 ], $handler->choose( array_fill( 0, 6, $site ), 1 ) );
		$this->assertSame( [ 0, 1 ], $handler->choose( array_fill( 0, 4, $core ), 2 ) );
	}

	public function test_code_with_binary_data_is_not_saved(): void {
		$file = get_temp_dir() . 'logger-binary.php';

		file_put_contents( $file, "<?php\nrun();\n\xB1\x31\xFF" );
		$frame = new Frame( $file, 2, null, 'run' );
		$frame->load_snippet( 5 );
		$this->assertFalse( isset( $frame->snippet ) );

		file_put_contents( $file, "<?php\nrun(); // é\n" );
		$frame->load_snippet( 5 );
		$this->assertContains( 'run(); // é', $frame->snippet );

		unlink( $file );
	}
}
