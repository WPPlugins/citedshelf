<?php
/**
 * Settings storage. API keys are encrypted at rest with the site's salts.
 *
 * @package CitedShelf
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around a single option array.
 */
class CitedShelf_Settings {

	const OPTION = 'citedshelf_settings';

	/**
	 * Keys that hold secrets and are stored encrypted.
	 *
	 * @var string[]
	 */
	public static $secret_keys = array( 'openai_key', 'gemini_key', 'perplexity_key' );

	/**
	 * Default values.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'openai_key'       => '',
			'openai_model'     => 'gpt-5-mini',
			'gemini_key'       => '',
			'gemini_model'     => 'gemini-2.5-flash',
			'perplexity_key'   => '',
			'perplexity_model' => 'sonar',
			'consent'          => false, // Explicit opt-in before any data leaves the site.
			'store_name'       => get_bloginfo( 'name' ),
			'store_aliases'    => '',
			'brand_fallback'   => '',
			'country'          => '',
			'language'         => '',
			'weekly_email'     => true,
			'email_to'         => get_option( 'admin_email' ),
			'questions'        => array(),
			'enrich_provider'  => 'auto',
		);
	}

	/**
	 * All settings merged with defaults (secrets decrypted).
	 *
	 * @return array
	 */
	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$saved = get_option( self::OPTION, array() );
		$all   = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		foreach ( self::$secret_keys as $k ) {
			$all[ $k ] = self::decrypt( (string) $all[ $k ] );
		}
		self::$cache = $all;
		return $all;
	}

	/**
	 * Per-request cache of decrypted settings.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Update several settings.
	 *
	 * @param array $values Values (plain text; secrets are encrypted here).
	 */
	public static function update( array $values ) {
		$all = array_merge( self::all(), $values );
		foreach ( self::$secret_keys as $k ) {
			$all[ $k ] = self::encrypt( (string) $all[ $k ] );
		}
		update_option( self::OPTION, $all, false );
		self::$cache = null;
	}

	/**
	 * Which assistants have a key.
	 *
	 * @return string[] provider slugs.
	 */
	public static function active_providers() {
		$out = array();
		foreach ( array( 'openai', 'gemini', 'perplexity' ) as $p ) {
			if ( '' !== (string) self::get( $p . '_key' ) || CitedShelf_AI::core_available( $p ) ) {
				$out[] = $p;
			}
		}
		return $out;
	}

	/**
	 * Whether AI features may run.
	 *
	 * @return bool
	 */
	public static function ai_ready() {
		return (bool) self::get( 'consent' ) && ! empty( self::active_providers() );
	}

	/**
	 * Show a key as ••••abcd.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function mask( $key ) {
		$key = (string) $key;
		if ( '' === $key ) {
			return '';
		}
		return str_repeat( '•', 8 ) . substr( $key, -4 );
	}

	/**
	 * Encryption key derived from wp-config salts.
	 *
	 * @return string 32 bytes.
	 */
	private static function cipher_key() {
		$salt = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' );
		if ( '' === $salt ) {
			$salt = wp_salt( 'auth' );
		}
		return hash( 'sha256', 'citedshelf|' . $salt, true );
	}

	/**
	 * Encrypt a secret.
	 *
	 * @param string $plain Plain text.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::cipher_key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return $plain;
		}
		$mac = hash_hmac( 'sha256', $iv . $cipher, self::cipher_key(), true );
		return 'sc1:' . base64_encode( $iv . $mac . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a secret.
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		if ( 0 !== strpos( $stored, 'sc1:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return $stored;
		}
		$raw = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) < 49 ) {
			return '';
		}
		$iv     = substr( $raw, 0, 16 );
		$mac    = substr( $raw, 16, 32 );
		$cipher = substr( $raw, 48 );
		if ( ! hash_equals( hash_hmac( 'sha256', $iv . $cipher, self::cipher_key(), true ), $mac ) ) {
			return ''; // Salts changed: the user must re-enter keys.
		}
		$plain = openssl_decrypt( $cipher, 'aes-256-cbc', self::cipher_key(), OPENSSL_RAW_DATA, $iv );
		return false === $plain ? '' : $plain;
	}
}
