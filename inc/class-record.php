<?php
/**
 * Record class file.
 *
 * @package AI_Logger
 */

namespace AI_Logger;

use Monolog\LogRecord;

/**
 * Converts log records to the array the plugin saves.
 */
final class Record {
	/**
	 * Get a log record as an array.
	 *
	 * Monolog 2 passes an array and Monolog 3 a `LogRecord`. The array is the
	 * same for both, since saved logs outlive the version that wrote them.
	 *
	 * @param array|LogRecord $record Log record.
	 * @return array
	 */
	public static function to_array( array|LogRecord $record ): array {
		if ( is_array( $record ) ) {
			return $record;
		}

		$data = $record->toArray();

		// Monolog 3 has its own date class, which Monolog 2 can't read back.
		$data['datetime']  = \DateTimeImmutable::createFromInterface( $record->datetime );
		$data['formatted'] = $record->formatted;

		return $data;
	}

	/**
	 * Save a record to the meta of an object, as it is. Only values the database
	 * can't store are replaced.
	 *
	 * WordPress removes slashes from metadata before saving it, also inside
	 * objects. That would change the logged values and the caller's own objects,
	 * and fail for enums and read-only objects. So this gives WordPress a
	 * placeholder, and replaces it with the record after that step.
	 *
	 * @param string $type      Meta type, such as "post" or "term".
	 * @param int    $object_id Object ID.
	 * @param string $meta_key  Meta key.
	 * @param array  $record    Log record.
	 */
	public static function save( string $type, int $object_id, string $meta_key, array $record ): void {
		$record = self::make_storable( $record );
		// WordPress also removes slashes from the key, before it runs the filters.
		$saved_key   = \wp_unslash( $meta_key );
		$placeholder = uniqid( 'ai-logger-', true );
		$replace     = fn ( $value ) => $placeholder === $value ? $record : $value;
		$hooks       = [
			"sanitize_{$type}_meta_{$saved_key}",
			// WordPress uses this one instead, if it has any filters.
			"sanitize_{$type}_meta_{$saved_key}_for_" . \get_object_subtype( $type, $object_id ),
		];
		$hooks       = array_filter( $hooks, fn ( string $hook, int $i ) => 0 === $i || \has_filter( $hook ), ARRAY_FILTER_USE_BOTH );

		foreach ( $hooks as $hook ) {
			// Run first, so that other filters get the record.
			\add_filter( $hook, $replace, PHP_INT_MIN ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound
		}

		try {
			\add_metadata( $type, $object_id, $meta_key, $placeholder );
		} finally {
			foreach ( $hooks as $hook ) {
				\remove_filter( $hook, $replace, PHP_INT_MIN );
			}
		}
	}

	/**
	 * Replace what the database can't store: invalid characters, and objects that
	 * have them or can't be serialized.
	 *
	 * One such value would lose the whole log. Returns a copy, since the values
	 * belong to the code that logged them.
	 *
	 * @param mixed $value Logged value.
	 * @return mixed
	 */
	private static function make_storable( mixed $value ): mixed {
		if ( is_string( $value ) && ! preg_match( '//u', $value ) ) {
			return function_exists( 'mb_scrub' ) ? mb_scrub( $value, 'UTF-8' ) : wp_check_invalid_utf8( $value, true );
		}

		if ( is_array( $value ) ) {
			$copy = [];

			foreach ( $value as $key => $item ) {
				$copy[ self::make_storable( $key ) ] = self::make_storable( $item );
			}

			return $copy;
		}

		if ( is_object( $value ) ) {
			try {
				if ( preg_match( '//u', serialize( $value ) ) ) { // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
					return $value;
				}
			} catch ( \Throwable ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
				// Closures, for example, can't be serialized.
			}

			try {
				return json_decode( (string) json_encode( $value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			} catch ( \Throwable ) {
				return $value::class;
			}
		}

		return $value;
	}
}
