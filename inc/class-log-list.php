<?php
/**
 * Log_List class file.
 *
 * @package AI_Logger
 */

namespace AI_Logger;

use WP_Post;
use WP_Query;

/**
 * List of logs in the admin.
 */
final class Log_List {
	/**
	 * Number of contexts in the filter. A site can have thousands.
	 *
	 * @var int
	 */
	public const MAX_CONTEXTS = 100;

	/**
	 * Logs on the current page that repeat a newer one, keyed by the newer log's ID.
	 *
	 * @var array<int, int[]>|null
	 */
	private ?array $repeats = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$post_type = Data_Structures::POST_TYPE;

		\add_filter( "manage_{$post_type}_posts_columns", [ $this, 'columns' ] );
		\add_action( "manage_{$post_type}_posts_custom_column", [ $this, 'render_column' ], 10, 2 );
		\add_filter( "manage_edit-{$post_type}_sortable_columns", [ $this, 'sortable_columns' ] );
		\add_filter( "views_edit-{$post_type}", [ $this, 'views' ] );
		\add_filter( "bulk_actions-edit-{$post_type}", [ $this, 'bulk_actions' ] );
		\add_filter( 'list_table_primary_column', [ $this, 'primary_column' ], 10, 2 );
		\add_filter( 'post_row_actions', [ $this, 'row_actions' ], 10, 2 );
		\add_filter( 'post_class', [ $this, 'row_class' ], 10, 3 );
		\add_action( 'restrict_manage_posts', [ $this, 'render_filters' ] );
		\add_action( 'pre_get_posts', [ $this, 'filter_by_message' ] );
	}

	/**
	 * Set the columns.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function columns( $columns ): array {
		$columns = (array) $columns;

		// The date column says "Published" for each log.
		unset(
			$columns['title'],
			$columns['date'],
			$columns[ 'taxonomy-' . Data_Structures::TAXONOMY_CONTEXT ],
			$columns[ 'taxonomy-' . Data_Structures::TAXONOMY_LEVEL ]
		);

		$checkbox = array_intersect_key( $columns, [ 'cb' => true ] );

		return $checkbox + [
			// WordPress's layout for small screens needs the main column first.
			'ai_log_message' => __( 'Message', 'ai-logger' ),
			'ai_log_level'   => __( 'Level', 'ai-logger' ),
			'ai_log_context' => __( 'Context', 'ai-logger' ),
			'ai_log_time'    => __( 'Time', 'ai-logger' ),
		] + $columns;
	}

	/**
	 * Allow sorting by time.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public function sortable_columns( $columns ): array {
		$columns = (array) $columns;

		unset( $columns['title'], $columns['date'] );

		$columns['ai_log_time'] = [ 'date', true ];

		return $columns;
	}

	/**
	 * Show the row actions below the message.
	 *
	 * @param string $column    Name of the primary column.
	 * @param string $screen_id Screen ID.
	 * @return string
	 */
	public function primary_column( $column, $screen_id ) {
		return 'edit-' . Data_Structures::POST_TYPE === $screen_id ? 'ai_log_message' : $column;
	}

	/**
	 * Render a column.
	 *
	 * @param string $column Column name.
	 * @param int    $log_id Log ID.
	 */
	public function render_column( $column, $log_id ): void {
		$record = get_post_meta( $log_id, '_logger_record', true );
		$view   = new Log_View( is_array( $record ) ? $record : [] );

		switch ( $column ) {
			case 'ai_log_level':
				echo $this->level_label( (int) $log_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				break;

			case 'ai_log_message':
				$this->render_message( (int) $log_id, $view );
				break;

			case 'ai_log_context':
				$context = $this->get_term( $log_id, Data_Structures::TAXONOMY_CONTEXT );

				if ( $context ) {
					printf(
						'<a href="%s">%s</a>',
						esc_url( $this->url( [ Data_Structures::TAXONOMY_CONTEXT => $context->slug ] ) ),
						esc_html( $context->name )
					);
				}
				break;

			case 'ai_log_time':
				$timestamp = (int) get_post_timestamp( $log_id );

				printf(
					'<time datetime="%s">%s<br /><span class="ai-log-muted">%s</span></time>',
					esc_attr( gmdate( DATE_ATOM, $timestamp ) ),
					/* translators: %s: Human readable time difference. */
					esc_html( sprintf( __( '%s ago', 'ai-logger' ), human_time_diff( $timestamp ) ) ),
					esc_html( wp_date( 'Y-m-d H:i:s', $timestamp ) )
				);
				break;
		}
	}

	/**
	 * Remove counts that say the same as "All".
	 *
	 * @param array $views Links above the list.
	 * @return array
	 */
	public function views( $views ): array {
		return array_diff_key( (array) $views, array_flip( [ 'mine', 'publish' ] ) );
	}

	/**
	 * Remove bulk editing.
	 *
	 * @param array $actions Bulk actions.
	 * @return array
	 */
	public function bulk_actions( $actions ): array {
		return array_diff_key( (array) $actions, [ 'edit' => true ] );
	}

	/**
	 * Remove editing, and link to every log with the same message.
	 *
	 * @param array   $actions Row actions.
	 * @param WP_Post $post    Log post.
	 * @return array
	 */
	public function row_actions( $actions, $post ) {
		if ( Data_Structures::POST_TYPE !== $post->post_type ) {
			return $actions;
		}

		$actions = array_diff_key( (array) $actions, array_flip( [ 'edit', 'inline hide-if-no-js' ] ) );

		if ( 'trash' === $post->post_status || '' === $post->post_title ) {
			return $actions;
		}

		return [
			'ai_log_same' => sprintf(
				'<a href="%s">%s</a>',
				esc_url( $this->url( [ 'ai_log_same' => $post->ID ] ) ),
				esc_html__( 'All with this message', 'ai-logger' )
			),
		] + $actions;
	}

	/**
	 * Mark rows that repeat a newer log on the page, so they can be collapsed.
	 *
	 * @param string[] $classes   Classes of the row.
	 * @param string[] $css_class Classes passed to the function.
	 * @param int      $post_id   Post ID.
	 * @return string[]
	 */
	public function row_class( $classes, $css_class, $post_id ) {
		if ( ! $this->is_list() || Data_Structures::POST_TYPE !== get_post_type( $post_id ) ) {
			return $classes;
		}

		foreach ( $this->get_repeats() as $first => $repeats ) {
			if ( in_array( (int) $post_id, $repeats, true ) ) {
				$classes[] = 'ai-log-repeat';
				$classes[] = "ai-log-repeat-{$first}";
			}
		}

		return $classes;
	}

	/**
	 * Render the filters by context and level.
	 *
	 * @param string $post_type Current post type.
	 */
	public function render_filters( $post_type = '' ): void {
		if ( Data_Structures::POST_TYPE !== $post_type ) {
			return;
		}

		$this->render_filter( Data_Structures::TAXONOMY_LEVEL, __( 'All levels', 'ai-logger' ), __( 'Filter by level', 'ai-logger' ) );
		$this->render_filter( Data_Structures::TAXONOMY_CONTEXT, __( 'All contexts', 'ai-logger' ), __( 'Filter by context', 'ai-logger' ) );
	}

	/**
	 * Only list the logs with the same message as another log.
	 *
	 * @param WP_Query $query Query.
	 */
	public function filter_by_message( $query ): void {
		$log_id = absint( $_GET['ai_log_same'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $log_id || ! $query->is_main_query() || ! $this->is_list() ) {
			return;
		}

		$log = get_post( $log_id );

		if ( $log && Data_Structures::POST_TYPE === $log->post_type ) {
			// WP_Query removes slashes from the title.
			$query->set( 'title', wp_slash( $log->post_title ) );
		} else {
			// Don't list every log as if they matched.
			$query->set( 'post__in', [ 0 ] );
		}
	}

	/**
	 * Group the logs on a page that have the same message, level and context.
	 *
	 * @param WP_Post[] $logs Logs on the page.
	 * @return array<int, int[]> IDs of the repeats, keyed by the ID of the first log.
	 */
	public static function group_repeats( array $logs ): array {
		$first  = [];
		$groups = [];

		foreach ( $logs as $log ) {
			$terms = [];

			foreach ( [ Data_Structures::TAXONOMY_LEVEL, Data_Structures::TAXONOMY_CONTEXT ] as $taxonomy ) {
				$assigned = get_the_terms( $log, $taxonomy );
				$terms[]  = is_array( $assigned ) ? $assigned[0]->term_id : 0;
			}

			$key = wp_json_encode( [ $log->post_title, $log->post_status, ...$terms ] );

			if ( isset( $first[ $key ] ) ) {
				$groups[ $first[ $key ] ][] = $log->ID;
			} else {
				$first[ $key ] = $log->ID;
			}
		}

		return $groups;
	}

	/**
	 * Render the message, with where it came from.
	 *
	 * @param int      $log_id Log ID.
	 * @param Log_View $view   Log.
	 */
	private function render_message( int $log_id, Log_View $view ): void {
		$title = (string) get_post_field( 'post_title', $log_id, 'raw' );
		$title = '' !== $title ? $title : __( '(no message)', 'ai-logger' );
		$title = Log_View::escape( mb_strimwidth( $title, 0, 300, '…' ) );
		$link  = 'trash' === get_post_status( $log_id ) ? '' : get_edit_post_link( $log_id );

		// The level's own column is hidden on small screens.
		printf( '<span class="ai-log-small-level">%s</span> ', $this->level_label( $log_id ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		if ( $link ) {
			printf( '<strong><a class="row-title" href="%s">%s</a></strong>', esc_url( $link ), $title ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		} else {
			printf( '<strong>%s</strong>', $title ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}

		$count = count( $this->get_repeats()[ $log_id ] ?? [] );

		if ( $count > 0 ) {
			printf(
				' <button type="button" class="button button-small" data-ai-log-repeats="%d" aria-expanded="true" hidden>%s<span class="screen-reader-text"> %s</span></button>',
				(int) $log_id,
				/* translators: %d: Number of logs. */
				esc_html( sprintf( _n( '+%d repeat', '+%d repeats', $count, 'ai-logger' ), $count ) ),
				$title // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			);
		}

		$origin = implode( ' · ', array_filter( [ $view->request(), $view->user() ] ) );

		if ( '' !== $origin ) {
			printf( '<p class="ai-log-origin ai-log-muted">%s</p>', esc_html( mb_strimwidth( $origin, 0, 200, '…' ) ) );
		}
	}

	/**
	 * Render a dropdown to filter by a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $all      Text of the option for all terms.
	 * @param string $label    Label for screen readers.
	 */
	private function render_filter( string $taxonomy, string $all, string $label ): void {
		$selected = (string) get_query_var( $taxonomy );
		$args     = [
			'taxonomy'   => $taxonomy,
			// There are only eight levels. Contexts stay behind after their logs are deleted.
			'hide_empty' => Data_Structures::TAXONOMY_LEVEL !== $taxonomy,
			'number'     => self::MAX_CONTEXTS,
			'orderby'    => 'count',
			'order'      => 'DESC',
		];
		$terms    = get_terms( $args );

		if ( empty( $terms ) ) {
			// Before 3.0, only published logs were counted.
			$terms = get_terms( [ 'hide_empty' => false ] + $args );
		}

		$terms = is_array( $terms ) ? $terms : [];

		// Keep the current choice in the list, even without logs.
		if ( '' !== $selected && ! in_array( $selected, wp_list_pluck( $terms, 'slug' ), true ) ) {
			$term = get_term_by( 'slug', $selected, $taxonomy );

			if ( $term ) {
				$terms[] = $term;
			}
		}

		$is_partial = count( $terms ) >= self::MAX_CONTEXTS;
		$terms      = wp_list_sort( $terms, 'name' );

		printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><select name="%1$s" id="%1$s"><option value="">%3$s</option>', esc_attr( $taxonomy ), esc_html( $label ), esc_html( $all ) );

		if ( $is_partial ) {
			/* translators: %d: Number of contexts. */
			printf( '<optgroup label="%s">', esc_attr( sprintf( __( '%d most used', 'ai-logger' ), self::MAX_CONTEXTS ) ) );
		}

		foreach ( $terms as $term ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $term->slug ), selected( $selected, $term->slug, false ), esc_html( $term->name ) );
		}

		echo $is_partial ? '</optgroup></select>' : '</select>';
	}

	/**
	 * Get the repeats on the current page.
	 *
	 * @return array<int, int[]>
	 */
	private function get_repeats(): array {
		// Someone who asked for every log with a message wants to see them.
		if ( ! empty( $_GET['ai_log_same'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return [];
		}

		if ( null === $this->repeats ) {
			global $wp_query;

			$this->repeats = self::group_repeats( array_filter( (array) $wp_query->posts, fn ( $post ) => $post instanceof WP_Post ) );
		}

		return $this->repeats;
	}

	/**
	 * Get the HTML for the level of a log.
	 *
	 * @param int $log_id Log ID.
	 * @return string Escaped HTML.
	 */
	private function level_label( int $log_id ): string {
		$level = $this->get_term( $log_id, Data_Structures::TAXONOMY_LEVEL );

		return $level ? Log_View::level_label( $level->name ) : '';
	}

	/**
	 * Get the first term of a log.
	 *
	 * @param int    $log_id   Log ID.
	 * @param string $taxonomy Taxonomy.
	 * @return \WP_Term|null
	 */
	private function get_term( $log_id, string $taxonomy ): ?\WP_Term {
		$terms = get_the_terms( $log_id, $taxonomy );

		return is_array( $terms ) ? $terms[0] : null;
	}

	/**
	 * Get the link to a filtered list.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	private function url( array $args ): string {
		return add_query_arg( [ 'post_type' => Data_Structures::POST_TYPE ] + $args, admin_url( 'edit.php' ) );
	}

	/**
	 * Check if the list of logs is being displayed.
	 *
	 * @return bool
	 */
	private function is_list(): bool {
		$screen = is_admin() && function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen && 'edit-' . Data_Structures::POST_TYPE === $screen->id;
	}
}
