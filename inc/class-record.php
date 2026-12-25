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
}
