<?php
/**
 * Stand-ins for the parts of WP-CLI the plugin uses. They record the output.
 */

namespace {
	class WP_CLI_Command {}

	class WP_CLI {
		/** @var array<int, array{0: string, 1: mixed}> */
		public static array $output = [];

		public static function add_command( string $name, callable $command ): void {}

		public static function log( string $message ): void {
			self::$output[] = [ 'log', $message ];
		}

		public static function line( string $message ): void {
			self::$output[] = [ 'line', $message ];
		}

		public static function success( string $message ): void {
			self::$output[] = [ 'success', $message ];
		}

		public static function warning( string $message ): void {
			self::$output[] = [ 'warning', $message ];
		}

		public static function debug( string $message, string|bool $group = false ): void {
			self::$output[] = [ 'debug', $message ];
		}

		public static function error( string $message, bool $exit = true ): void {
			self::$output[] = [ 'error', $message ];

			if ( $exit ) {
				throw new WP_CLI\ExitException( $message );
			}
		}
	}
}

namespace WP_CLI {
	class ExitException extends \Exception {}

	class Formatter {
		public function __construct( private array $assoc_args, private array $fields ) {}

		public function display_item( array $item ): void {
			\WP_CLI::$output[] = [ $this->assoc_args['format'] ?? 'table', array_intersect_key( $item, array_flip( $this->fields ) ) ];
		}
	}
}

namespace WP_CLI\Utils {
	function format_items( string $format, iterable $items, array $fields ): void {
		\WP_CLI::$output[] = [ $format, is_array( $items ) ? $items : iterator_to_array( $items, false ) ];
	}

	function get_flag_value( array $assoc_args, string $flag, mixed $default = null ): mixed {
		return $assoc_args[ $flag ] ?? $default;
	}

	function make_progress_bar( string $message, int $count ): object {
		return new class( $count ) {
			public function __construct( public int $count ) {
				\WP_CLI::$output[] = [ 'progress', $count ];
			}

			public function tick( int $increment = 1 ): void {
				\WP_CLI::$output[] = [ 'tick', $increment ];
			}

			public function finish(): void {}
		};
	}
}
