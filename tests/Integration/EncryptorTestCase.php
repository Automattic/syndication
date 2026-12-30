<?php
namespace Automattic\Syndication\Tests;

use Yoast\WPTestUtils\WPIntegration\TestCase as WPIntegrationTestCase;

/**
 * Shared tests for each encryptor.
 */
abstract class EncryptorTestCase extends WPIntegrationTestCase {
	protected $simple_string;
	protected $complex_array;
	protected $encryptor;

	/**
	 * Runs before the test, set-up.
	 */
	public function set_up() {
		$this->simple_string = 'this is a simple string!';
		$this->complex_array = array(
			'element' => 'this is a element',
			'group'   => array(
				'another',
				'sub',
				'array',
				'info' => 'test',
			),
			'',
			145,
			1 => 20.04,
			3 => true,
		);
	}

	/**
	 * Asserts that an encrypted value is base64-encoded, allowing for a
	 * version prefix such as the OpenSSL encryptor's `v2:` marker.
	 *
	 * @param string $encrypted Encrypted value.
	 */
	private static function assert_base64_encoded( $encrypted ) {
		$encoded = 0 === strpos( $encrypted, 'v2:' ) ? substr( $encrypted, 3 ) : $encrypted;

		self::assertEquals( base64_encode( base64_decode( $encoded ) ), $encoded, 'Encrypted data should be base64-encoded.' );
	}

	/**
	 * Test a simple string encryption
	 */
	public function test_encrypt_decrypt_string() {
		$encrypted = $this->encryptor->encrypt( $this->simple_string );
		self::assertIsString( $encrypted, 'Encrypt should return a string.' );
		self::assertNotEquals( $this->simple_string, $encrypted, 'Encrypted data should not equal the original.' );
		self::assert_base64_encoded( $encrypted );
		self::assertEquals( $this->simple_string, $this->encryptor->decrypt( $encrypted ), 'Decrypted string should match the original.' );
	}

	/**
	 * Test a complex array encryption
	 */
	public function test_encrypt_decrypt_array() {
		$encrypted = $this->encryptor->encrypt( $this->complex_array );
		self::assertIsString( $encrypted, 'Encrypt should return a string.' );
		self::assert_base64_encoded( $encrypted );
		self::assertEquals( $this->complex_array, $this->encryptor->decrypt( $encrypted ), 'Decrypted array should match the original.' );
	}

	public function test_decrypt_invalid_data() {
		self::assertFalse( $this->encryptor->decrypt( 'not-valid-encrypted-data!!!' ), 'Decrypting invalid data should return false.' );
		self::assertFalse( $this->encryptor->decrypt( '' ), 'Decrypting empty string should return false.' );
	}
}
