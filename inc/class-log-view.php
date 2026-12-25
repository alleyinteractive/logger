<?php
/**
 * Log_View class file.
 *
 * @package AI_Logger
 */

namespace AI_Logger;

use AI_Logger\Backtrace\Frame;
use DateTimeInterface;
use DateTimeZone;

/**
 * Prepares a saved log record for display. Never changes the saved data.
 */
final class Log_View {
	/**
	 * JSON flags that keep slashes and accented characters readable.
	 *
	 * @var int
	 */
	private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;

	/**
	 * Values from 'extra' that are displayed outside of the server details.
	 *
	 * @var string[]
	 */
	private const SUMMARY_EXTRA = [ 'backtrace', 'url', 'http_method', 'user' ];

	/**
	 * Constructor.
	 *
	 * @param array $record Saved log record.
	 */
	public function __construct( private readonly array $record ) {}

	/**
	 * Log message.
	 *
	 * @return string
	 */
	public function message(): string {
		return (string) ( $this->record['message'] ?? '' );
	}

	/**
	 * Log level, in lower case.
	 *
	 * @return string
	 */
	public function level(): string {
		return strtolower( (string) ( $this->record['level_name'] ?? '' ) );
	}

	/**
	 * Name of the context the log belongs to.
	 *
	 * @return string
	 */
	public function context(): string {
		$context = is_array( $this->record['context'] ?? null ) ? ( $this->record['context']['context'] ?? '' ) : '';

		return is_scalar( $context ) ? (string) $context : '';
	}

	/**
	 * Log channel.
	 *
	 * @return string
	 */
	public function channel(): string {
		return (string) ( $this->record['channel'] ?? '' );
	}

	/**
	 * Date the log was written.
	 *
	 * @return DateTimeInterface|null
	 */
	public function datetime(): ?DateTimeInterface {
		$datetime = $this->record['datetime'] ?? null;

		return $datetime instanceof DateTimeInterface ? $datetime : null;
	}

	/**
	 * Request the log was written in, such as "POST /wp-admin/admin-ajax.php".
	 *
	 * @return string
	 */
	public function request(): string {
		$url = $this->record['extra']['url'] ?? '';

		// WP-CLI and cron logs can have a method without a URL.
		return $url ? trim( ( $this->record['extra']['http_method'] ?? '' ) . ' ' . $url ) : '';
	}

	/**
	 * Login name of the user the log was written for.
	 *
	 * @return string
	 */
	public function user(): string {
		return (string) ( $this->record['extra']['user']['user_login'] ?? '' );
	}

	/**
	 * ID of the post the log is about, if its data has a `post_id`.
	 *
	 * @return int
	 */
	public function post_id(): int {
		$data    = $this->data();
		$post_id = $data['post_id'] ?? 0;

		return is_int( $post_id ) || ( is_string( $post_id ) && ctype_digit( $post_id ) ) ? max( 0, (int) $post_id ) : 0;
	}

	/**
	 * Data passed with the log, without the context's name.
	 *
	 * @return array
	 */
	public function data(): array {
		$data = $this->record['context'] ?? [];

		if ( ! is_array( $data ) ) {
			return [ 'context' => $data ];
		}

		if ( '' !== $this->context() ) {
			unset( $data['context'] );
		}

		return $data;
	}

	/**
	 * Details about the server and request.
	 *
	 * @return array
	 */
	public function server_details(): array {
		$extra = is_array( $this->record['extra'] ?? null ) ? $this->record['extra'] : [];

		return array_diff_key( $extra, array_flip( self::SUMMARY_EXTRA ) )
			+ array_intersect_key( $extra, [ 'user' => true ] );
	}

	/**
	 * Steps that led to the log, from the start of the request to the log.
	 *
	 * @return array<int, array{index: int, file: string, path: string, line: int, name: string, call: string, hook: string, snippet: array, is_site_code: bool, owner: string}>
	 */
	public function backtrace(): array {
		$steps = [];

		foreach ( (array) ( $this->record['extra']['backtrace'] ?? [] ) as $frame ) {
			// Logs from before 2.4.0 have the result of debug_backtrace().
			$frame  = is_object( $frame ) ? get_object_vars( $frame ) : (array) $frame;
			$file   = (string) ( $frame['file'] ?? '' );
			$file   = 'unknown' === $file ? '' : $file;
			$method = (string) ( $frame['method'] ?? $frame['function'] ?? '' );
			// Classes are saved with forward slashes, see Frame::from_base().
			$class = str_replace( '/', '\\', (string) ( $frame['class'] ?? '' ) );
			$call  = '' !== $class ? "{$class}::{$method}" : $method;
			$name  = '' !== $class ? substr( strrchr( "\\{$class}", '\\' ), 1 ) . "::{$method}" : $method;

			// Code outside of a function, or in one without a name.
			if ( in_array( $method, [ '[top]', 'require', 'require_once', 'include', 'include_once' ], true ) || str_contains( $method, '{closure' ) ) {
				$name = '';
			}

			$steps[] = [
				// Tells apart steps that are otherwise the same, such as in recursive code.
				'index'        => count( $steps ),
				'file'         => $file,
				'path'         => self::shorten_path( $file ),
				'line'         => (int) ( $frame['lineNumber'] ?? $frame['line'] ?? 0 ),
				'name'         => $name,
				'call'         => $call,
				'hook'         => (string) ( $frame['hook'] ?? '' ),
				'snippet'      => '' !== $file && is_array( $frame['snippet'] ?? null ) ? $frame['snippet'] : [],
				'is_site_code' => self::is_site_code( $file ),
				'owner'        => self::owner( $file ),
			];
		}

		foreach ( $steps as $i => $step ) {
			if ( ! in_array( $step['call'], Frame::HOOK_METHODS, true ) ) {
				continue;
			}

			// Logs from before 3.0.0 don't have the hook's name, but can have the code that ran it.
			$hook = $step['hook'] ?: self::find_hook( $step['call'], $steps[ $i + 1 ] ?? [] );

			if ( '' !== $hook ) {
				$steps[ $i ]['hook'] = $hook;
				$steps[ $i ]['name'] = "{$step['call']}( '{$hook}' )";
				$steps[ $i ]['call'] = $steps[ $i ]['name'];
			}
		}

		// Backtraces are saved the other way around, starting from the log.
		return array_reverse( $steps );
	}

	/**
	 * Find the step where the site's own code took over from WordPress.
	 *
	 * That's usually the file to look at first. The code that wrote the log is
	 * often a shared helper.
	 *
	 * @return array|null
	 */
	public function source(): ?array {
		foreach ( $this->backtrace() as $step ) {
			if ( $step['is_site_code'] ) {
				return $step;
			}
		}

		return null;
	}

	/**
	 * Steps grouped by the plugin or theme they belong to. Steps in WordPress and
	 * packages are one group between them, so that it can be collapsed.
	 *
	 * @return array<int, array{is_site_code: bool, owners: string[], hook: string, is_filter: bool, steps: array}>
	 *         The hook is the one that ran the code after the group.
	 */
	public function backtrace_groups(): array {
		$groups = [];

		foreach ( $this->backtrace() as $step ) {
			$last    = array_key_last( $groups );
			$is_same = null !== $last && (
				// PHP doesn't know the file of a function that it calls itself.
				'' === $step['file']
				|| ( $groups[ $last ]['is_site_code'] === $step['is_site_code'] && ( ! $step['is_site_code'] || [ $step['owner'] ] === $groups[ $last ]['owners'] ) )
			);

			if ( ! $is_same ) {
				$groups[] = [
					'is_site_code' => $step['is_site_code'],
					'owners'       => [],
					'hook'         => '',
					'is_filter'    => false,
					'steps'        => [],
				];
				$last     = array_key_last( $groups );
			}

			if ( '' !== $step['owner'] && end( $groups[ $last ]['owners'] ) !== $step['owner'] ) {
				$groups[ $last ]['owners'][] = $step['owner'];
			}

			$groups[ $last ]['steps'][] = $step;
		}

		foreach ( array_slice( $groups, 0, -1 ) as $i => $group ) {
			// Only WordPress's own hook code can be between a hook and the code that it runs.
			$steps = array_filter( $group['steps'], fn ( array $step ) => '' !== $step['file'] && ! str_starts_with( $step['call'], 'WP_Hook::' ) );
			$last  = end( $steps );

			if ( ! $group['is_site_code'] && $last ) {
				$groups[ $i ]['hook']      = $last['hook'];
				$groups[ $i ]['is_filter'] = str_starts_with( $last['call'], 'apply_filters' );
			}
		}

		return $groups;
	}

	/**
	 * Find the name of a hook in the code that ran it.
	 *
	 * @param string $method Function that ran the hook.
	 * @param array  $caller Step that called the function.
	 * @return string
	 */
	private static function find_hook( string $method, array $caller ): string {
		$code  = (string) ( $caller['snippet'][ $caller['line'] ?? 0 ] ?? '' );
		$count = preg_match_all( '~\b' . $method . '\s*\(\s*([\'"])([^\'"$]+)\1~', $code, $matches );

		return 1 === $count ? $matches[2][0] : '';
	}

	/**
	 * Find what a file belongs to, such as "plugin: example" or "WordPress".
	 *
	 * @param string $file Path to the file.
	 * @return string
	 */
	public static function owner( string $file ): string {
		$path = '/' . self::shorten_path( $file );

		if ( '' === $file ) {
			return '';
		}

		if ( preg_match( '~^.*/(?:vendor|vendor[-_]prefixed|third-party)/([^/]+/[^/]+)/~', $path, $matches ) ) {
			return str_starts_with( $matches[1], 'wp-cli/' ) ? 'WP-CLI' : sprintf(
				/* translators: %s: Name of a Composer package. */
				__( 'package: %s', 'ai-logger' ),
				$matches[1]
			);
		}

		if ( preg_match( '~^/?phar://|/bin/wp$~', $path ) ) {
			return preg_match( '~/wp(?:-cli)?(?:\.phar)?(?:/|$)~', $path ) ? 'WP-CLI' : basename( strstr( "{$path}.phar", '.phar', true ) );
		}

		if ( preg_match( '~/(plugins|(?:[\w-]+-)?mu-plugins|themes)/([^/]+?)(?:\.php.*)?(?:/|$)~', $path, $matches ) ) {
			$label = match ( $matches[1] ) {
				/* translators: %s: Name of a plugin. */
				'plugins' => __( 'plugin: %s', 'ai-logger' ),
				/* translators: %s: Name of a theme. */
				'themes'  => __( 'theme: %s', 'ai-logger' ),
				/* translators: %s: Name of a must-use plugin. */
				default   => __( 'mu-plugin: %s', 'ai-logger' ),
			};

			return sprintf( $label, $matches[2] );
		}

		return self::is_site_code( $file ) ? __( 'Site code', 'ai-logger' ) : 'WordPress';
	}

	/**
	 * Format a value for display.
	 *
	 * @param mixed $value Value to format.
	 * @return array{text: string, raw: string, is_word: bool} Text to show, original to copy, and
	 *                                                         whether the text names a value instead of being one.
	 */
	public static function format_value( mixed $value ): array {
		if ( null === $value || is_bool( $value ) || '' === $value ) {
			$text = match ( $value ) {
				null    => 'null',
				true    => 'true',
				false   => 'false',
				default => __( '(empty string)', 'ai-logger' ),
			};

			return [
				'text'    => $text,
				'raw'     => '' === $value ? '' : $text,
				'is_word' => true,
			];
		}

		if ( is_string( $value ) ) {
			// Make JSON that was logged as text readable too.
			if ( in_array( ltrim( $value )[0] ?? '', [ '{', '[' ], true ) ) {
				$decoded = json_decode( $value );

				if ( is_array( $decoded ) || is_object( $decoded ) ) {
					return [
						'text'    => self::unescape_whitespace( self::to_json( $decoded ) ),
						'raw'     => $value,
						'is_word' => false,
					];
				}
			}

			return [
				'text'    => $value,
				'raw'     => $value,
				'is_word' => false,
			];
		}

		$json = self::to_json( $value );

		return [
			'text'    => self::unescape_whitespace( $json ),
			'raw'     => $json,
			'is_word' => false,
		];
	}

	/**
	 * Get the log as Markdown, for a ticket or a coding agent.
	 *
	 * @param string $url Link to the log.
	 * @return string
	 */
	public function to_markdown( string $url = '' ): string {
		$datetime = $this->datetime();
		$source   = $this->source();
		$summary  = array_filter( [
			__( 'Level', 'ai-logger' )   => strtoupper( $this->level() ),
			__( 'Context', 'ai-logger' ) => $this->context(),
			__( 'Time', 'ai-logger' )    => $datetime ? wp_date( 'Y-m-d H:i:s T', $datetime->getTimestamp(), new DateTimeZone( 'UTC' ) ) : '',
			__( 'Request', 'ai-logger' ) => $this->request(),
			__( 'Post', 'ai-logger' )    => $this->post_id() ?: '',
			__( 'User', 'ai-logger' )    => $this->user(),
			__( 'Source', 'ai-logger' )  => $source ? self::describe_step( $source ) : '',
			__( 'Log', 'ai-logger' )     => $url,
		] );

		$markdown = '## ' . trim( preg_replace( '/\s+/', ' ', $this->message() ) ) . "\n\n";

		foreach ( $summary as $label => $value ) {
			$markdown .= "- **{$label}:** {$value}\n";
		}

		if ( ! empty( $this->data() ) ) {
			$markdown .= "\n### " . __( 'Data', 'ai-logger' ) . "\n\n" . self::code_block( self::to_json( $this->data() ), 'json' );
		}

		$steps = $this->backtrace();

		if ( ! empty( $steps ) ) {
			$markdown .= "\n### " . __( 'Backtrace, from the request to the log', 'ai-logger' ) . "\n\n"
				. self::code_block( implode( "\n", array_map( self::describe_step( ... ), $steps ) ) );
		}

		return $markdown;
	}

	/**
	 * Describe a step in one line.
	 *
	 * @param array $step Step from the backtrace.
	 * @return string
	 */
	public static function describe_step( array $step ): string {
		return ( $step['path'] ?: '?' ) . ( $step['line'] ? ":{$step['line']}" : '' ) . " {$step['call']}";
	}

	/**
	 * Read the code around a step from the site's files.
	 *
	 * For steps whose code wasn't saved with the log. The file can have changed
	 * since, so this must be labeled when displayed.
	 *
	 * @param array $step Step from the backtrace.
	 * @return array<int, string> Lines of code, keyed by line number.
	 */
	public static function current_code( array $step ): array {
		// The log can come from another server, so look for the file inside this site's
		// wp-content. Saved logs must not be able to point to any other file.
		if ( ! $step['line'] || ! preg_match( '~^wp-content/([^\0]+\.php)$~D', $step['path'], $matches ) ) {
			return [];
		}

		$root = realpath( WP_CONTENT_DIR );
		$file = realpath( WP_CONTENT_DIR . '/' . $matches[1] );

		if ( ! $root || ! $file || ! str_starts_with( $file, $root . DIRECTORY_SEPARATOR ) || ! is_readable( $file ) ) {
			return [];
		}

		$lines = file( $file, FILE_IGNORE_NEW_LINES ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown
		$first = max( 0, $step['line'] - 11 );

		if ( ! $lines || $step['line'] > count( $lines ) ) {
			return [];
		}

		$code = array_slice( $lines, $first, 20 );

		return array_combine( range( $first + 1, $first + count( $code ) ), $code );
	}

	/**
	 * Color PHP code, line by line.
	 *
	 * @param array<int, string> $lines Lines of code, keyed by line number.
	 * @return array<int, string> Escaped HTML, keyed by line number.
	 */
	public static function highlight( array $lines ): array {
		if ( ! class_exists( \PhpToken::class ) ) {
			return array_map( self::escape( ... ), $lines );
		}

		// One entry must stay one line, or the line numbers won't match.
		$lines  = str_replace( "\n", ' ', $lines );
		$code   = implode( "\n", $lines );
		$prefix = '<?php ';

		// The code is a part of a file, which can start inside a comment or HTML.
		if ( preg_match( '~\A\s*\*[ /]~', $code ) ) {
			$prefix .= '/*';
		} elseif ( preg_match( '~\A(?:(?!\?>).)*?<\?(?:php|=)~s', $code ) ) {
			$prefix = '';
		}

		$html = '';

		foreach ( \PhpToken::tokenize( $prefix . $code ) as $token ) {
			$type = match ( true ) {
				$token->is( [ T_COMMENT, T_DOC_COMMENT ] ) => 'comment',
				$token->is( [ T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE ] ) => 'string',
				$token->is( T_VARIABLE ) => 'variable',
				! $token->is( [ T_STRING, T_INLINE_HTML ] ) && ctype_alpha( str_replace( '_', '', $token->text ) ) => 'keyword',
				default => '',
			};
			$text = $token->text;

			// Remove what was added to the start.
			if ( '' !== $prefix ) {
				$length = min( strlen( $prefix ), strlen( $text ) );
				$text   = substr( $text, $length );
				$prefix = substr( $prefix, $length );
			}

			// Close each tag at the end of its line, so that lines can be split.
			$html .= implode(
				"\n",
				array_map(
					fn ( string $part ) => '' === $type || '' === $part ? self::escape( $part ) : "<span class=\"ai-log-code__{$type}\">" . self::escape( $part ) . '</span>',
					explode( "\n", $text )
				)
			);
		}

		return array_combine( array_keys( $lines ), explode( "\n", $html ) );
	}

	/**
	 * Escape a logged value for HTML.
	 *
	 * Unlike esc_html(), this also escapes the entities in a value. A log with
	 * "&amp;" must display and copy as "&amp;", not as "&".
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function escape( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Get the HTML for a level: a colored label that also has text.
	 *
	 * @param string $level Level name.
	 * @return string Escaped HTML.
	 */
	public static function level_label( string $level ): string {
		return sprintf(
			'<span class="ai-log-level ai-log-level--%s">%s</span>',
			esc_attr( sanitize_html_class( strtolower( $level ) ) ),
			esc_html( ucfirst( strtolower( $level ) ) )
		);
	}

	/**
	 * Encode a value as readable JSON.
	 *
	 * @param mixed $value Value to encode.
	 * @return string
	 */
	private static function to_json( mixed $value ): string {
		return (string) wp_json_encode( $value, self::JSON_FLAGS );
	}

	/**
	 * Show line breaks and tabs inside JSON text as they are.
	 *
	 * @param string $json JSON.
	 * @return string
	 */
	private static function unescape_whitespace( string $json ): string {
		// Matching every escape sequence keeps an escaped backslash followed by an "n" as it is.
		return (string) preg_replace_callback(
			'/\\\\(.)/',
			fn ( array $matches ) => [
				'n' => "\n",
				'r' => '',
				't' => "\t",
			][ $matches[1] ] ?? $matches[0],
			$json
		);
	}

	/**
	 * Wrap code in a Markdown block, even if it contains one.
	 *
	 * @param string $code     Code.
	 * @param string $language Language of the code.
	 * @return string
	 */
	private static function code_block( string $code, string $language = '' ): string {
		preg_match_all( '/`{3,}/', $code, $fences );

		$fence = str_repeat( '`', max( [ 3, ...array_map( fn ( string $fence ) => strlen( $fence ) + 1, $fences[0] ) ] ) );

		return "{$fence}{$language}\n{$code}\n{$fence}\n";
	}

	/**
	 * Shorten a file's path to the part inside the WordPress folder.
	 *
	 * Goes by folder names, since a log can come from another server.
	 *
	 * @param string $file Path to the file.
	 * @return string
	 */
	private static function shorten_path( string $file ): string {
		$path = preg_replace( '~^.*?/(?=wp-(?:content|includes|admin)/)~', '', $file );

		return $path === $file && str_starts_with( $file, ABSPATH ) ? substr( $file, strlen( ABSPATH ) ) : $path;
	}

	/**
	 * Check if a file belongs to the site, instead of to WordPress or a package.
	 *
	 * @param string $file Path to the file.
	 * @return bool
	 */
	public static function is_site_code( string $file ): bool {
		$is_site_code = str_contains( $file, '.php' )
			&& ! preg_match( '~^phar://|/(?:wp-includes|wp-admin|vendor|vendor[-_]prefixed|third-party)/~', $file )
			// WordPress also has files such as wp-load.php outside of its folders.
			&& ( str_contains( $file, '/wp-content/' ) || ! preg_match( '~/(?:index|wp-[a-z-]+)\.php$~', $file ) );

		/**
		 * Filter if a file belongs to the site, instead of to WordPress or a package.
		 *
		 * Steps in other files are collapsed in the backtrace, and their code isn't saved.
		 *
		 * @param bool   $is_site_code Whether the file belongs to the site.
		 * @param string $file         Path to the file.
		 */
		return (bool) apply_filters( 'ai_logger_is_site_code', $is_site_code, $file );
	}
}
