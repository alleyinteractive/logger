<?php
/**
 * Display details about a specific log record (viewing a single log in the admin).
 *
 * phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
 *
 * @var array    $log  Log record.
 * @var \WP_Post $post Log post.
 *
 * @package AI_Logger
 */

namespace AI_Logger;

if ( empty( $log ) || ! is_array( $log ) ) {
	return;
}

$view     = new Log_View( $log );
$datetime = $view->datetime();

$contexts = get_the_terms( $post, Data_Structures::TAXONOMY_CONTEXT );
$context  = is_array( $contexts ) ? $contexts[0] : null;

/**
 * Render a value, with buttons to copy and expand it.
 *
 * @param string $label    Name of the value, for screen readers.
 * @param string $text     Text to show.
 * @param string $raw      Original to copy.
 * @param int    $height   Height in pixels after which the value is collapsed.
 * @param string $element  Element for the text.
 * @param bool   $can_copy Whether to add a copy button.
 */
$render_value = function ( string $label, string $text, string $raw, int $height = 300, string $element = 'pre', bool $can_copy = true ): void {
	?>
	<div class="ai-log-value ai-log-value--<?php echo esc_attr( $element ); ?>" style="--ai-log-height: <?php echo (int) $height; ?>px" data-ai-log-height="<?php echo (int) $height; ?>">
		<?php
		printf( '<%1$s data-ai-log-text>%2$s</%1$s>', tag_escape( $element ), Log_View::escape( $text ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		if ( $raw !== $text ) {
			printf( '<textarea data-ai-log-raw hidden readonly>%s</textarea>', Log_View::escape( "\n" . $raw ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		?>
		<div class="ai-log-value__actions">
			<?php if ( $can_copy ) : ?>
				<button type="button" class="button button-small ai-log-value__copy" data-ai-log-copy title="<?php esc_attr_e( 'Copy', 'ai-logger' ); ?>">
					<svg class="ai-log-icon-copy" width="15" height="15" fill="currentColor" aria-hidden="true"><use href="#ai-log-icon-copy"/></svg>
					<svg class="ai-log-icon-copied" width="15" height="15" fill="currentColor" aria-hidden="true"><use href="#ai-log-icon-copied"/></svg>
					<span class="ai-log-icon-failed dashicons dashicons-warning" aria-hidden="true"></span>
					<span class="screen-reader-text"><?php echo esc_html( __( 'Copy', 'ai-logger' ) . ' ' . $label ); ?></span>
				</button>
			<?php endif; ?>
			<button type="button" class="button button-small ai-log-value__expand" data-ai-log-expand hidden aria-expanded="false"><span><?php esc_html_e( 'Expand', 'ai-logger' ); ?></span><span class="screen-reader-text"> <?php echo esc_html( $label ); ?></span></button>
		</div>
	</div>
	<?php
};

/**
 * Render rows of data.
 *
 * @param array $data Data to render.
 */
$render_data = function ( array $data ) use ( $render_value ): void {
	foreach ( $data as $key => $value ) {
		$formatted = Log_View::format_value( $value );
		?>
		<tr>
			<th scope="row"><code><?php echo Log_View::escape( (string) $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></code></th>
			<td>
				<?php if ( $formatted['is_word'] ) : ?>
					<em class="ai-log-word"><?php echo esc_html( $formatted['text'] ); ?></em>
				<?php else : ?>
					<?php $render_value( (string) $key, $formatted['text'], $formatted['raw'] ); ?>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}
};

$steps  = $view->backtrace();
$source = $view->source();

/**
 * Render labels for the steps to look at first.
 *
 * @param array[] $labeled Steps to get the labels of.
 */
$get_notes = function ( array $labeled ) use ( $steps, $source ): string {
	$notes = array_filter(
		[
			__( 'Started here', 'ai-logger' )    => $steps[0] ?? null,
			__( 'First site code', 'ai-logger' ) => $source,
			__( 'Logged here', 'ai-logger' )     => end( $steps ),
		],
		fn ( $step ) => in_array( $step, $labeled, true )
	);

	return implode( '', array_map( fn ( string $note ) => ' <span class="ai-log-note">' . esc_html( $note ) . '</span>', array_keys( $notes ) ) );
};

/**
 * Render a step of the backtrace.
 *
 * @param array $step Step to render.
 */
$render_step = function ( array $step ) use ( $source, $get_notes ): void {
	$code       = $step['snippet'];
	$is_current = false;

	if ( empty( $code ) && $step['is_site_code'] ) {
		$code       = Log_View::current_code( $step );
		$is_current = ! empty( $code );
	}

	// The heading above has the plugin's name already.
	$path    = $step['is_site_code'] ? preg_replace( '~^wp-content/(?:[\w-]*plugins|themes)/[^/]+/~', '', $step['path'] ) : $step['path'];
	$path    = ( $path ?: 'PHP' ) . ( $step['line'] ? ":{$step['line']}" : '' );
	$summary = sprintf(
		'<code title="%s">%s</code> <span class="ai-log-muted" title="%s">%s</span>%s',
		esc_attr( $step['call'] ),
		esc_html( $step['name'] ?: $path ),
		esc_attr( $step['file'] ),
		esc_html( $step['name'] ? $path : ( str_contains( $step['call'], '{closure' ) ? __( 'closure', 'ai-logger' ) : '' ) ),
		$get_notes( [ $step ] )
	);

	if ( empty( $code ) ) {
		printf( '<div class="ai-log-step">%s</div>', $summary ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		return;
	}
	?>
	<details class="ai-log-step" <?php echo $step === $source ? 'open' : ''; ?>>
		<summary><?php echo $summary; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></summary>
		<?php if ( $is_current ) : ?>
			<p class="ai-log-muted"><?php esc_html_e( "The log doesn't include this code. This is the file as it is now, which can differ from when the log was written.", 'ai-logger' ); ?></p>
		<?php endif; ?>
		<?php
		$lines = Log_View::highlight( $code );
		$lines = array_map(
			fn ( int $number, string $line ) => sprintf(
				'<span class="ai-log-code__line" data-line="%d"%s>%s</span>',
				$number,
				$number === $step['line'] ? ' aria-current="true"' : '',
				$line
			),
			array_keys( $lines ),
			$lines
		);

		printf( '<pre class="ai-log-code"><code>%s</code></pre>', implode( "\n", $lines ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		?>
	</details>
	<?php
};
?>
<div class="ai-log-display">
	<!-- Icons by Font Awesome Free (https://fontawesome.com), license: CC BY 4.0. Also used by Meta Inspector. -->
	<?php // Browsers ignore the "hidden" attribute on SVG. ?>
	<svg style="display: none" aria-hidden="true">
		<symbol id="ai-log-icon-copy" viewBox="0 0 512 512"><path d="M448 384H256c-35.3 0-64-28.7-64-64V64c0-35.3 28.7-64 64-64H396.1c12.7 0 24.9 5.1 33.9 14.1l67.9 67.9c9 9 14.1 21.2 14.1 33.9V320c0 35.3-28.7 64-64 64zM64 128h96v48H64c-8.8 0-16 7.2-16 16V448c0 8.8 7.2 16 16 16H256c8.8 0 16-7.2 16-16V416h48v32c0 35.3-28.7 64-64 64H64c-35.3 0-64-28.7-64-64V192c0-35.3 28.7-64 64-64z"/></symbol>
		<symbol id="ai-log-icon-copied" viewBox="0 0 512 512"><path d="M256 8C119.033 8 8 119.033 8 256s111.033 248 248 248 248-111.033 248-248S392.967 8 256 8zm0 48c110.532 0 200 89.451 200 200 0 110.532-89.451 200-200 200-110.532 0-200-89.451-200-200 0-110.532 89.451-200 200-200m140.204 130.267l-22.536-22.718c-4.667-4.705-12.265-4.736-16.97-.068L215.346 303.697l-59.792-60.277c-4.667-4.705-12.265-4.736-16.97-.069l-22.719 22.536c-4.705 4.667-4.736 12.265-.068 16.971l90.781 91.516c4.667 4.705 12.265 4.736 16.97.068l172.589-171.204c4.704-4.668 4.734-12.266.067-16.971z"/></symbol>
	</svg>
	<div class="ai-log-header">
		<div class="ai-log-header__title">
			<?php echo Log_View::level_label( $view->level() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php $render_value( __( 'Message', 'ai-logger' ), $view->message(), $view->message(), 120, 'h2', false ); ?>
		</div>
		<div class="ai-log-header__copy">
			<button type="button" class="button" data-ai-log-copy><span><?php esc_html_e( 'Copy log as Markdown', 'ai-logger' ); ?></span></button>
			<textarea data-ai-log-raw hidden readonly><?php echo Log_View::escape( "\n" . $view->to_markdown( (string) get_edit_post_link( $post, 'raw' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></textarea>
		</div>
	</div>

	<dl class="ai-log-summary">
		<?php if ( $context ) : ?>
			<div>
				<dt><?php esc_html_e( 'Context', 'ai-logger' ); ?></dt>
				<dd>
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=' . Data_Structures::POST_TYPE . '&' . Data_Structures::TAXONOMY_CONTEXT . '=' . $context->slug ) ); ?>"><?php echo esc_html( $context->name ); ?></a>
				</dd>
			</div>
		<?php endif; ?>

		<?php if ( $view->post_id() ) : ?>
			<div>
				<dt><?php esc_html_e( 'Post', 'ai-logger' ); ?></dt>
				<dd>
					<?php
					// There is no link for a deleted post, or one from another site.
					$post_link = get_edit_post_link( $view->post_id() );

					if ( $post_link ) {
						printf( '<a href="%s">%d</a>', esc_url( $post_link ), (int) $view->post_id() );
					} else {
						echo (int) $view->post_id();
					}
					?>
				</dd>
			</div>
		<?php endif; ?>

		<?php if ( $datetime ) : ?>
			<div>
				<dt><?php esc_html_e( 'Time', 'ai-logger' ); ?></dt>
				<dd>
					<time datetime="<?php echo esc_attr( $datetime->format( DATE_ATOM ) ); ?>">
						<?php
						printf(
							/* translators: 1: Date and time, 2: Human readable time difference */
							esc_html__( '%1$s (%2$s ago)', 'ai-logger' ),
							esc_html( wp_date( get_option( 'date_format' ) . ' H:i:s T', $datetime->getTimestamp() ) ),
							esc_html( human_time_diff( $datetime->getTimestamp() ) )
						);
						?>
					</time>
					<span class="ai-log-muted"><?php echo esc_html( gmdate( 'Y-m-d H:i:s', $datetime->getTimestamp() ) . ' UTC' ); ?></span>
				</dd>
			</div>
		<?php endif; ?>

		<?php
		foreach (
			[
				__( 'User', 'ai-logger' )    => $view->user(),
				__( 'Channel', 'ai-logger' ) => $view->channel(),
			] as $label => $value
		) :
			if ( '' === $value ) {
				continue;
			}
			?>
			<div>
				<dt><?php echo esc_html( $label ); ?></dt>
				<dd><?php echo Log_View::escape( $value ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></dd>
			</div>
		<?php endforeach; ?>

		<?php if ( '' !== $view->request() ) : ?>
			<div class="ai-log-summary__wide">
				<dt><?php esc_html_e( 'Request', 'ai-logger' ); ?></dt>
				<dd><?php $render_value( __( 'Request', 'ai-logger' ), $view->request(), $view->request(), 100 ); ?></dd>
			</div>
		<?php endif; ?>
	</dl>

	<?php if ( ! empty( $view->data() ) ) : ?>
		<h3><?php esc_html_e( 'Data', 'ai-logger' ); ?></h3>
		<table class="ai-log-data">
			<tbody><?php $render_data( $view->data() ); ?></tbody>
		</table>
	<?php endif; ?>

	<?php if ( ! empty( $steps ) ) : ?>
		<div class="ai-log-backtrace-header">
			<h3><?php esc_html_e( 'Backtrace', 'ai-logger' ); ?> <span class="ai-log-muted"><?php esc_html_e( 'from the request to the log', 'ai-logger' ); ?></span></h3>
			<button type="button" class="button button-small" data-ai-log-expand-all hidden><?php esc_html_e( 'Expand all', 'ai-logger' ); ?></button>
		</div>
		<div class="ai-log-backtrace">
			<?php
			foreach ( $view->backtrace_groups() as $group ) {
				$owners = $group['owners'];

				if ( $group['is_site_code'] ) {
					printf( '<h4 class="ai-log-owner">%s</h4>', esc_html( implode( '', $owners ) ) );
					array_map( $render_step, $group['steps'] );
					continue;
				}

				?>
				<details class="ai-log-steps">
					<summary>
						<?php
						$count = count( $group['steps'] );

						if ( count( $owners ) > 3 ) {
							$owners = [ $owners[0], '…', end( $owners ) ];
						}

						printf( '<strong>%s</strong> ', esc_html( implode( ' → ', $owners ) ) );

						if ( '' !== $group['hook'] ) {
							printf(
								/* translators: %s: Name of a WordPress hook. Follows the word "WordPress". */
								$group['is_filter'] ? esc_html__( 'ran the %s filter', 'ai-logger' ) : esc_html__( 'ran the %s action', 'ai-logger' ),
								'<code>' . esc_html( $group['hook'] ) . '</code>'
							);
						}

						printf(
							' <span class="ai-log-muted">· %s</span>',
							/* translators: %d: Number of steps. */
							esc_html( sprintf( _n( '%d step', '%d steps', $count, 'ai-logger' ), $count ) )
						);

						// The steps are hidden until this is opened, so show their labels here too.
						echo $get_notes( $group['steps'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
						?>
					</summary>
					<?php array_map( $render_step, $group['steps'] ); ?>
				</details>
				<?php
			}
			?>
		</div>
	<?php endif; ?>

	<?php if ( ! empty( $view->server_details() ) ) : ?>
		<details class="ai-log-server">
			<summary><?php esc_html_e( 'Server and request details', 'ai-logger' ); ?></summary>
			<table class="ai-log-data">
				<tbody><?php $render_data( $view->server_details() ); ?></tbody>
			</table>
		</details>
	<?php endif; ?>

	<div class="screen-reader-text" role="status" data-ai-log-status></div>
</div>
