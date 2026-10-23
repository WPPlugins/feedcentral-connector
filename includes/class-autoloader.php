<?php
/**
 * A minimal PSR-4-ish autoloader for the NewsCentralConnector\ namespace,
 * mapping onto WordPress's own class-file naming convention
 * (class-central-client.php for Central_Client) rather than Composer's —
 * this plugin has no Composer dependency (§26: minimum tooling needed).
 */

namespace NewsCentralConnector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Autoloader {

	const ROOT_NAMESPACE = __NAMESPACE__ . '\\';

	public static function register() {
		spl_autoload_register( array( __CLASS__, 'autoload' ) );
	}

	public static function autoload( $class ) {
		if ( 0 !== strpos( $class, self::ROOT_NAMESPACE ) ) {
			return;
		}

		$relative = substr( $class, strlen( self::ROOT_NAMESPACE ) );
		$segments = explode( '\\', $relative );
		$class_name = array_pop( $segments );

		$dir = __DIR__;
		foreach ( $segments as $segment ) {
			$dir .= '/' . strtolower( $segment );
		}

		$file_slug = strtolower( str_replace( '_', '-', $class_name ) );

		foreach ( array( 'class', 'interface', 'trait' ) as $kind ) {
			$path = $dir . '/' . $kind . '-' . $file_slug . '.php';
			if ( is_file( $path ) ) {
				require $path;
				return;
			}
		}
	}
}
