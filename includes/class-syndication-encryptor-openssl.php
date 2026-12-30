<?php
/**
 * OpenSSL encryption implementation for syndication data.
 *
 * @package Syndication
 */

/**
 * Class Syndication_Encryptor_OpenSSL
 *
 * Provides encryption and decryption using the OpenSSL extension.
 * This is the recommended encryption implementation for PHP 7.2+.
 *
 * New values use AES-256-GCM with a random IV per message and are stored
 * with a `v2:` prefix followed by base64( IV | tag | ciphertext ). The key
 * is derived from a site-specific `PUSH_SYNDICATE_KEY` constant when one is
 * defined, and from the site's WordPress salts otherwise. Values written by
 * earlier versions (AES-256-CBC, fixed IV, no prefix) are still decrypted so
 * existing credentials keep working and are upgraded on their next save.
 */
class Syndication_Encryptor_OpenSSL implements Syndication_Encryptor {

	/**
	 * Prefix marking the current (v2) ciphertext format.
	 */
	private const FORMAT_PREFIX = 'v2:';

	/**
	 * The public placeholder key earlier versions defined by default.
	 *
	 * It is never used to encrypt new values; it is only tried when
	 * decrypting legacy values that were written before a site-specific
	 * key or the site salts were used.
	 */
	private const LEGACY_DEFAULT_KEY = 'PUSH_SYNDICATE_KEY';

	/**
	 * The cipher used for new values.
	 *
	 * @var string
	 */
	private $cipher = 'aes-256-gcm';

	/**
	 * The cipher used by the legacy format, for decryption only.
	 *
	 * @var string
	 */
	private $legacy_cipher = 'aes-256-cbc';

	/**
	 * Encrypts data using OpenSSL.
	 *
	 * Fails closed: when no cipher or no site-specific key material is
	 * available this returns false instead of the plaintext, so callers
	 * never persist a credential unencrypted by accident.
	 *
	 * @param mixed $data Data to encrypt.
	 * @return string|false Encrypted data, or false on failure.
	 */
	public function encrypt( $data ) {
		if ( ! $this->is_available() ) {
			return false;
		}

		$key = $this->encryption_key();
		if ( false === $key ) {
			return false;
		}

		$json = wp_json_encode( $data );
		if ( false === $json ) {
			return false;
		}

		try {
			$iv = random_bytes( 12 );
		} catch ( Exception $e ) {
			return false;
		}

		$tag       = '';
		$encrypted = openssl_encrypt( $json, $this->cipher, $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
		if ( false === $encrypted ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding ciphertext for storage, not obfuscation.
		return self::FORMAT_PREFIX . base64_encode( $iv . $tag . $encrypted );
	}

	/**
	 * Decrypts data using OpenSSL.
	 *
	 * @param string $data        Encrypted data.
	 * @param bool   $associative Whether to return associative arrays.
	 * @return mixed Decrypted data, or false on failure.
	 */
	public function decrypt( $data, $associative = true ) {
		if ( ! is_string( $data ) || '' === $data || ! $this->is_available() ) {
			return false;
		}

		if ( 0 === strpos( $data, self::FORMAT_PREFIX ) ) {
			$decrypted = $this->decrypt_current( substr( $data, strlen( self::FORMAT_PREFIX ) ) );
		} else {
			$decrypted = $this->decrypt_legacy( $data );
		}

		if ( false === $decrypted ) {
			return false;
		}

		return json_decode( $decrypted, $associative );
	}

	/**
	 * Decrypts a value in the current (v2) format.
	 *
	 * @param string $encoded Base64-encoded IV, tag, and ciphertext.
	 * @return string|false Decrypted JSON, or false on failure.
	 */
	private function decrypt_current( $encoded ) {
		$key = $this->encryption_key();
		if ( false === $key ) {
			return false;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding stored ciphertext, not obfuscation.
		$raw = base64_decode( $encoded, true );
		if ( false === $raw || strlen( $raw ) < 28 ) {
			return false;
		}

		$iv         = substr( $raw, 0, 12 );
		$tag        = substr( $raw, 12, 16 );
		$ciphertext = substr( $raw, 28 );

		return openssl_decrypt( $ciphertext, $this->cipher, $key, OPENSSL_RAW_DATA, $iv, $tag );
	}

	/**
	 * Decrypts a value written in the legacy format.
	 *
	 * Legacy values used AES-256-CBC with an IV derived from the key, so
	 * identical plaintexts produced identical ciphertexts. They are only
	 * ever read here; new values are always written in the current format.
	 *
	 * @param string $data Base64-encoded legacy ciphertext.
	 * @return string|false Decrypted JSON, or false on failure.
	 */
	private function decrypt_legacy( $data ) {
		// Legacy values were base64-encoded twice: once by openssl_encrypt()
		// with default options, and once explicitly before storage.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding stored ciphertext, not obfuscation.
		$decoded = base64_decode( $data, true );
		if ( false === $decoded ) {
			return false;
		}

		foreach ( $this->legacy_keys() as $key_material ) {
			$key = md5( $key_material );
			$iv  = substr( md5( $key ), 0, 16 );

			$decrypted = openssl_decrypt( $decoded, $this->legacy_cipher, $key, 0, $iv );
			if ( false === $decrypted ) {
				continue;
			}

			// The legacy plaintext is JSON; a wrong key can occasionally
			// produce valid padding, so verify before accepting it. This
			// lets values written with the old public default key still
			// decrypt after a site-specific key has been configured.
			json_decode( $decrypted );
			if ( JSON_ERROR_NONE === json_last_error() ) {
				return $decrypted;
			}
		}

		return false;
	}

	/**
	 * Derives the 256-bit key used for new values.
	 *
	 * @return string|false Raw key bytes, or false when no site-specific
	 *                      key material is available.
	 */
	private function encryption_key() {
		$material = $this->key_material();
		if ( '' === $material ) {
			return false;
		}

		return hash( 'sha256', 'syndication-credential-encryption:' . $material, true );
	}

	/**
	 * Returns the site-specific secret new values are keyed with.
	 *
	 * A `PUSH_SYNDICATE_KEY` constant defined by the site wins, unless it
	 * still holds the public placeholder earlier versions defined by
	 * default. Otherwise the site's WordPress salts are used, so a fresh
	 * install is protected without any extra configuration. Rotating the
	 * constant or the salts makes previously stored credentials
	 * undecryptable, and they must be re-entered.
	 *
	 * @return string Secret material, or an empty string if none is available.
	 */
	private function key_material() {
		if ( defined( 'PUSH_SYNDICATE_KEY' ) && is_string( PUSH_SYNDICATE_KEY ) ) {
			$key = trim( PUSH_SYNDICATE_KEY );
			if ( '' !== $key && self::LEGACY_DEFAULT_KEY !== $key ) {
				return $key;
			}
		}

		if ( function_exists( 'wp_salt' ) ) {
			$salt = wp_salt();
			if ( is_string( $salt ) && '' !== $salt ) {
				return $salt;
			}
		}

		return '';
	}

	/**
	 * Returns the key material legacy values may have been written with,
	 * most specific first.
	 *
	 * @return string[] Candidate legacy key material.
	 */
	private function legacy_keys() {
		$keys = array();

		if ( defined( 'PUSH_SYNDICATE_KEY' ) && is_string( PUSH_SYNDICATE_KEY ) && '' !== PUSH_SYNDICATE_KEY ) {
			$keys[] = PUSH_SYNDICATE_KEY;
		}

		if ( ! in_array( self::LEGACY_DEFAULT_KEY, $keys, true ) ) {
			$keys[] = self::LEGACY_DEFAULT_KEY;
		}

		return $keys;
	}

	/**
	 * Returns the cipher in use.
	 *
	 * Only the cipher name is exposed. Earlier versions also returned the
	 * key and IV, which handed the secret to any caller.
	 *
	 * @return array|false Cipher information, or false if unavailable.
	 */
	public function get_cipher() {
		if ( ! $this->is_available() ) {
			return false;
		}

		return array( 'cipher' => $this->cipher );
	}

	/**
	 * Whether OpenSSL can encrypt and decrypt with the current cipher.
	 *
	 * @return bool
	 */
	public function is_available() {
		return extension_loaded( 'openssl' )
			&& in_array( $this->cipher, openssl_get_cipher_methods(), true );
	}
}
