<?php
/**
 * Class autoloader for the DppTool\Woo namespace.
 *
 * DppTool\Woo\Api_Client is loaded from includes/class-api-client.php.
 *
 * @package DppTool\Woo
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( $class_name ) {
		$prefix = 'DppTool\\Woo\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( $prefix ) );
		if ( false !== strpos( $relative, '\\' ) ) {
			return;
		}
		$file = __DIR__ . '/class-' . str_replace( '_', '-', strtolower( $relative ) ) . '.php';
		if ( is_readable( $file ) ) {
			require_once $file;
		}
	}
);
