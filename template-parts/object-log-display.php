<?php
/**
 * Meta Box display for logs stored against a post/term.
 *
 * phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
 *
 * @package AI_Logger
 */

namespace AI_Logger;

// $logs comes from the parent function.
if ( empty( $logs ) ) {
	return;
}

Settings::enqueue_styles();
?>

<table class="widefat fixed meta-box-logs">
	<thead>
		<tr>
			<th><?php esc_html_e( 'Level', 'ai-logger' ); ?></th>
			<th><?php esc_html_e( 'Channel', 'ai-logger' ); ?></th>
			<th><?php esc_html_e( 'Message', 'ai-logger' ); ?></th>
			<th><?php esc_html_e( 'Data', 'ai-logger' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $logs as $log ) : ?>
			<?php $view = new Log_View( (array) $log ); ?>
			<tr>
				<td>
					<?php echo Log_View::level_label( $view->level() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<br />
					<?php echo esc_html( $view->datetime() ? wp_date( 'm/d/Y H:i:s', $view->datetime()->getTimestamp() ) : '' ); ?>
				</td>
				<td><?php echo esc_html( $view->channel() ); ?></td>
				<td><?php echo Log_View::escape( $view->message() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
				<td>
					<?php foreach ( [ $log['context'] ?? [], $log['extra'] ?? [] ] as $data ) : ?>
						<?php if ( ! empty( $data ) ) : ?>
							<details>
								<summary><?php echo esc_html( implode( ', ', array_slice( array_keys( (array) $data ), 0, 3 ) ) ); ?>…</summary>
								<pre class="ai-log-pre"><?php echo Log_View::escape( Log_View::format_value( $data )['text'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></pre>
							</details>
						<?php endif; ?>
					<?php endforeach; ?>
				</td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>
