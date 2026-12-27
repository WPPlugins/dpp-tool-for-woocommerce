<?php
/**
 * Storage of the DPP-Tool API key.
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the API key out of plain sight.
 *
 * Order of precedence:
 * 1. the DPPTOOL_API_KEY constant (wp-config.php), never stored in the database;
 * 2. the option, encrypted with libsodium using a key derived from the site's
 *    authentication salts (which live in wp-config.php, not in the database), so a
 *    leaked database dump alone does not reveal the key.
 *
 * The key is never sent back to the browser: the settings screen only shows its
 * last four characters.
 */
class Key_Store {

	const OPTION = 'dpptool_wc_api_key';

	/**
	 * Whether the key comes from wp-config.php.
	 *
	 * @return bool
	 */
	public static function is_constant() {
		return defined( 'DPPTOOL_API_KEY' ) && '' !== (string) constant( 'DPPTOOL_API_KEY' );
	}

	/**
	 * The API key in clear, or an empty string.
	 *
	 * @return string
	 */
	public static function get() {
		if ( self::is_constant() ) {
			return (string) constant( 'DPPTOOL_API_KEY' );
		}
		$stored = get_option( self::OPTION, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		return self::decrypt( $stored );
	}

	/**
	 * Whether a key is available.
	 *
	 * @return bool
	 */
	public static function has_key() {
		return '' !== self::get();
	}

	/**
	 * Store a new key (or delete it with an empty string).
	 *
	 * @param string $key Key in clear.
	 * @return void
	 */
	public static function set( $key ) {
		$key = trim( (string) $key );
		if ( '' === $key ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, self::encrypt( $key ), false );
	}

	/**
	 * A masked hint such as "••••a1b2", never the key itself.
	 *
	 * @return string
	 */
	public static function hint() {
		$key = self::get();
		if ( '' === $key ) {
			return '';
		}
		return str_repeat( '•', 4 ) . substr( $key, -4 );
	}

	/**
	 * Encryption key derived from the salts in wp-config.php.
	 *
	 * @return string 32 raw bytes.
	 */
	private static function secret() {
		$material = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) . wp_salt( 'secure_auth' ) : 'dpptool';
		return hash( 'sha256', 'dpptool-wc|' . $material, true );
	}

	/**
	 * Encrypt a value. Falls back to a marked plain value when libsodium is missing
	 * (it is bundled with PHP since 7.2 and polyfilled by WordPress).
	 *
	 * @param string $plain Value in clear.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			return 'p:' . base64_encode( $plain ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage encoding, not obfuscation.
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $plain, $nonce, self::secret() );
		return 's:' . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storage encoding, not obfuscation.
	}

	/**
	 * Decrypt a stored value; an empty string when it cannot be read (for example
	 * after the salts were changed, in which case the merchant enters the key again).
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		$kind = substr( $stored, 0, 2 );
		$raw  = base64_decode( substr( $stored, 2 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- storage encoding, not obfuscation.
		if ( false === $raw ) {
			return '';
		}
		if ( 'p:' === $kind ) {
			return $raw;
		}
		if ( 's:' !== $kind || ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			return '';
		}
		if ( strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( $box, $nonce, self::secret() );
		return false === $plain ? '' : $plain;
	}
}
