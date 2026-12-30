<?php
namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Class EncryptorOpenSSLTest
 */
class EncryptorOpenSSLTest extends EncryptorTestCase {

	/**
	 * Runs before the test, set-up.
	 */
	public function set_up() {
		parent::set_up();

		$this->encryptor = new \Syndication_Encryptor_OpenSSL();
	}

	/**
	 * Test the expected cipher for openssl, and that no key material is exposed.
	 */
	public function test_cipher() {
		$cipher_data = $this->encryptor->get_cipher();

		self::assertIsArray( $cipher_data, 'assert if the cipher data is array' );
		self::assertSame( 'aes-256-gcm', $cipher_data['cipher'], 'assert the cipher is AES-256-GCM' );
		self::assertArrayNotHasKey( 'key', $cipher_data, 'get_cipher() must not expose the encryption key' );
		self::assertArrayNotHasKey( 'iv', $cipher_data, 'get_cipher() must not expose an IV' );
	}

	/**
	 * New values use the versioned format and a random IV, so encrypting the
	 * same plaintext twice must not produce the same ciphertext.
	 */
	public function test_encrypt_is_not_deterministic() {
		$first  = $this->encryptor->encrypt( $this->simple_string );
		$second = $this->encryptor->encrypt( $this->simple_string );

		self::assertStringStartsWith( 'v2:', $first, 'New values should use the v2 format.' );
		self::assertNotSame( $first, $second, 'Encrypting the same value twice should not produce identical ciphertext.' );
		self::assertSame( $this->simple_string, $this->encryptor->decrypt( $first ) );
		self::assertSame( $this->simple_string, $this->encryptor->decrypt( $second ) );
	}

	/**
	 * Values written by earlier versions (AES-256-CBC, fixed IV, and the
	 * public default key) must still decrypt so existing credentials keep
	 * working until they are next saved.
	 */
	public function test_decrypt_legacy_value() {
		$key = md5( 'PUSH_SYNDICATE_KEY' );
		$iv  = substr( md5( $key ), 0, 16 );

		// The legacy format base64-encoded the openssl_encrypt() output,
		// which was itself base64-encoded with default options.
		$legacy = base64_encode( openssl_encrypt( wp_json_encode( $this->simple_string ), 'aes-256-cbc', $key, 0, $iv ) );

		self::assertSame( $this->simple_string, $this->encryptor->decrypt( $legacy ), 'Legacy values should still decrypt.' );
	}

	/**
	 * Authenticated encryption must reject tampered ciphertext instead of
	 * returning altered plaintext.
	 */
	public function test_decrypt_tampered_value_fails() {
		$encrypted = $this->encryptor->encrypt( $this->simple_string );
		$raw       = base64_decode( substr( $encrypted, 3 ), true );

		// Flip a bit in the ciphertext, past the IV and authentication tag.
		$raw[30]  = chr( ord( $raw[30] ) ^ 1 );
		$tampered = 'v2:' . base64_encode( $raw );

		self::assertFalse( $this->encryptor->decrypt( $tampered ), 'Tampered ciphertext should not decrypt.' );
	}
}
