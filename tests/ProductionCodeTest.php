<?php
namespace AI_Logger\Tests;

use Mantle\Testkit\Test_Case;

/**
 * The tests install packages that sites don't have. Some define global
 * functions, such as abort_if(), that would only fail on a site.
 */
class ProductionCodeTest extends Test_Case {
	public function test_does_not_call_functions_from_development_packages(): void {
		$root        = dirname( __DIR__ );
		$development = array_filter(
			get_defined_functions()['user'],
			function ( string $name ) use ( $root ): bool {
				$file = (string) ( new \ReflectionFunction( $name ) )->getFileName();

				return ! str_contains( $name, '\\' )
					&& str_starts_with( $file, "$root/vendor/" )
					&& ! preg_match( '~/vendor/(composer|monolog|psr|spatie)/~', $file );
			}
		);

		// Prove that the check knows about these functions.
		$this->assertContains( 'abort_if', $development );

		$files = [ "$root/logger.php" ];

		foreach ( [ 'inc', 'template-parts' ] as $directory ) {
			foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( "$root/$directory", \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				$files[] = $file->getPathname();
			}
		}

		$calls = [];

		foreach ( $files as $file ) {
			$tokens = array_values( array_filter( \PhpToken::tokenize( file_get_contents( $file ) ), fn ( \PhpToken $token ) => ! $token->isIgnorable() ) );

			foreach ( $tokens as $i => $token ) {
				if (
					$token->is( [ T_STRING, T_NAME_FULLY_QUALIFIED ] )
					&& '(' === ( $tokens[ $i + 1 ]->text ?? '' )
					&& ! ( $i > 0 && $tokens[ $i - 1 ]->is( [ T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW ] ) )
					&& in_array( strtolower( ltrim( $token->text, '\\' ) ), $development, true )
				) {
					$calls[] = basename( $file ) . ":{$token->line} {$token->text}()";
				}
			}
		}

		$this->assertSame( [], $calls );
	}
}
