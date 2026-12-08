<?php
/**
 * Authenticated encryption for secrets stored in the database.
 *
 * Uses libsodium (bundled with WordPress via sodium_compat since WP 5.2),
 * keyed from the site's AUTH salts in wp-config.php. If those salts change,
 * stored secrets become unreadable and the plugin asks the admin to reconnect.
 *
 * @package CalmoraCalendar
 */

namespace CalmoraCalendar;

defined( 'ABSPATH' ) || exit;

final class Crypto {

	private const PREFIX = 'v1:';

	private static function key(): string {
		return sodium_crypto_generichash(
			wp_salt( 'auth' ) . '|calmora-calendar',
			'',
			SODIUM_CRYPTO_SECRETBOX_KEYBYTES
		);
	}

	public static function encrypt( string $plain ): string {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $plain, $nonce, self::key() );

		return self::PREFIX . base64_encode( $nonce . $box ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * @return string|null Null when the value is malformed or the key no longer matches.
	 */
	public static function decrypt( string $stored ): ?string {
		if ( 0 !== strpos( $stored, self::PREFIX ) ) {
			return null;
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$min = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;

		if ( false === $raw || strlen( $raw ) < $min ) {
			return null;
		}

		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( $box, $nonce, self::key() );

		return false === $plain ? null : $plain;
	}
}
