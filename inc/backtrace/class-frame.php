<?php
/**
 * Frame class file
 *
 * @package AI_Logger
 */

namespace AI_Logger\Backtrace;

use Spatie\Backtrace\Frame as SpatieFrame;
use WP_Hook;

/**
 * Frame extension class.
 *
 * Stores the frame's code snippet in the frame itself for serialization and storage.
 */
class Frame extends SpatieFrame {
	/**
	 * WordPress functions that run a hook.
	 *
	 * @var array<string>
	 */
	const HOOK_METHODS = [ 'do_action', 'do_action_ref_array', 'apply_filters', 'apply_filters_ref_array' ];

	/**
	 * Code snippet.
	 *
	 * @var array
	 */
	public array $snippet;

	/**
	 * Name of the hook, if this frame is WordPress running one.
	 *
	 * @var string|null
	 */
	public ?string $hook = null;

	/**
	 * Create a new instance from a SpatieFrame.
	 *
	 * @param SpatieFrame $frame SpatieFrame to create from.
	 * @return Frame
	 */
	public static function from_base( SpatieFrame $frame ): self {
		$instance = new self(
			file: $frame->file,
			lineNumber: $frame->lineNumber,
			arguments: $frame->arguments,
			method: $frame->method,
			class: $frame->class,
			isApplicationFrame: $frame->applicationFrame,
			textSnippet: $frame->textSnippet
		);

		// Escape the class name to prevent issues when storing backslashes.
		if ( ! empty( $instance->class ) ) {
			// Convert backslashes to forward slashes for storage. For an unknown
			// reason, the backslashes are being stripped out when storing the class
			// name. This is a workaround to prevent that.
			$instance->class = str_replace( '\\', '/', $instance->class );
		}

		return $instance;
	}

	/**
	 * Add the names of the hooks that are running to their frames.
	 *
	 * Must be called while the log is written. Only the names are saved: the
	 * arguments of a hook can have private data.
	 *
	 * @param Frame[] $frames Frames, starting from the log.
	 */
	public static function add_hooks( array $frames ): void {
		$frames = array_values( array_filter( $frames, fn ( Frame $frame ) => $frame->runs_hook() ) );
		$hooks  = array_reverse( array_values( (array) ( $GLOBALS['wp_current_filter'] ?? [] ) ) );

		// WordPress doesn't remove a hook that was stopped by an exception, and plugins can
		// change the list. No name is better than a wrong one.
		if ( count( $frames ) !== count( $hooks ) ) {
			return;
		}

		foreach ( $frames as $i => $frame ) {
			$frame->hook = is_string( $hooks[ $i ] ) ? $hooks[ $i ] : null;
		}
	}

	/**
	 * Check if this frame is WordPress running a hook.
	 */
	private function runs_hook(): bool {
		return ! $this->class && in_array( $this->method, self::HOOK_METHODS, true );
	}

	/**
	 * Load the code snippet for this frame.
	 *
	 * @param int $line_count Number of lines to load.
	 */
	public function load_snippet( int $line_count ): void {
		// Prevent snippet from being loaded for specific internal frames which
		// don't make sense to store (such as do_action).
		if ( WP_Hook::class === $this->class ) {
			return;
		}

		if ( $this->runs_hook() ) {
			return;
		}

		$snippet = $this->getSnippet( $line_count );

		// Some files have binary data, such as WP-CLI's phar. The database would cut the
		// log off at that point, and it couldn't be read anymore.
		if ( preg_match( '//u', implode( "\n", $snippet ) ) ) {
			$this->snippet = $snippet;
		}
	}
}
