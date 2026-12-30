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
	 *
	 * @return string Encrypted string.
	 */
	public function test_simple_encryption() {
		$encrypted = $this->encryptor->encrypt( $this->simple_string );

		self::assertIsString( $encrypted, 'assert the encrypted data is a string' );
		self::assertNotEquals( $this->simple_string, $encrypted, 'assert the encrypted string is not equal to the simple string' );
		self::assert_base64_encoded( $encrypted );

		return $encrypted;
	}

	/**
	 * Test a simple string decryption
	 *
	 * @param string $encrypted Encrypted string.
	 *
	 * @depends test_simple_encryption
	 */
	public function test_simple_decryption( $encrypted ) {
		self::assertEquals( $this->simple_string, $this->encryptor->decrypt( $encrypted ), 'assert the decrypted string equals the simple string' );
	}

	/**
	 * Test a complex array encryption
	 *
	 * @return string Encrypted string.
	 */
	public function test_complex_encryption() {
		$encrypted = $this->encryptor->encrypt( $this->complex_array );

		self::assertIsString( $encrypted, 'assert the encrypted data is a string' );
		self::assert_base64_encoded( $encrypted );

		return $encrypted;
	}

	/**
	 * Test a complex array decryption
	 *
	 * @param string $encrypted Encrypted string.
	 *
	 * @depends test_complex_encryption
	 */
	public function test_complex_decryption( $encrypted ) {
		self::assertEquals( $this->complex_array, $this->encryptor->decrypt( $encrypted ), 'assert the decrypted array equals the complex array' );
	}

	/**
	 * Test a complex array decryption as an object
	 *
	 * @param string $encrypted Encrypted string.
	 *
	 * @depends test_complex_encryption
	 */
	public function test_complex_decryption_object( $encrypted ) {
		$decrypted = $this->encryptor->decrypt( $encrypted, false );

		self::assertIsObject( $decrypted, 'assert the decrypted data is an object' );
		self::assertEquals( $this->complex_array['element'], $decrypted->element, 'assert the decrypted object property equals the complex array value' );
	}

	abstract public function test_cipher();
}
