<?php
/**
 * Check that the plugin only uses code that sites install.
 *
 * The unit tests install Mantle and other development packages, so they can't
 * notice when the plugin depends on one. Run this after
 * `composer install --no-dev`.
 */

$root = dirname( __DIR__ );

require_once $root . '/vendor/autoload.php';

if ( \Composer\InstalledVersions::isInstalled( 'mantle-framework/testkit' ) ) {
	fwrite( STDERR, "Run `composer install --no-dev` first.\n" );
	exit( 1 );
}

// Only in one of the supported Monolog versions.
$optional = [ 'Monolog\Level', 'Monolog\LogRecord' ];
$missing  = [];
$checked  = 0;
$files    = [ $root . '/logger.php' ];

foreach ( [ 'inc', 'template-parts' ] as $directory ) {
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$root/$directory", FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( 'php' === $file->getExtension() ) {
			$files[] = $file->getPathname();
		}
	}
}

foreach ( $files as $file ) {
	$code = file_get_contents( $file );
	$path = substr( $file, strlen( $root ) + 1 );

	// Catch fully qualified names too, not only imports.
	if ( preg_match( '/\bMantle\\\\/', $code ) ) {
		$missing[] = "$path: Mantle";
	}

	preg_match_all( '/^use\s+(function\s+)?([\w\\\\]+)(?:\s+as\s+\w+)?;/m', $code, $imports, PREG_SET_ORDER );

	foreach ( $imports as [ , $function, $name ] ) {
		// The plugin's own code needs WordPress to load, which also provides the WP_ classes.
		if ( str_starts_with( $name, 'AI_Logger\\' ) || str_starts_with( $name, 'WP_' ) || in_array( $name, $optional, true ) ) {
			continue;
		}

		$checked++;

		$exists = $function
			? function_exists( $name )
			: class_exists( $name ) || interface_exists( $name );

		if ( ! $exists ) {
			$missing[] = "$path: $name";
		}
	}
}

if ( $missing ) {
	fwrite( STDERR, "Not installed on sites:\n- " . implode( "\n- ", $missing ) . "\n" );
	exit( 1 );
}

echo "Checked $checked imports in " . count( $files ) . " files.\n";
