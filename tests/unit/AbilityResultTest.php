<?php
/**
 * Tests for Ability_Result: the three result envelopes and the errors.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Ability_Result;
use WP_Error;

/**
 * Ability result decoder test class.
 */
class AbilityResultTest extends TestCase {

	/**
	 * Tool envelope: JSON text is decoded.
	 */
	public function test_tool_envelope(): void {
		$decoded = Ability_Result::decode( array( 'content' => array( array( 'type' => 'text', 'text' => '{"a":1,"rows":[{"x":"y"}]}' ) ) ) );

		$this->assertTrue( $decoded['ok'] );
		$this->assertSame( array( 'a' => 1, 'rows' => array( array( 'x' => 'y' ) ) ), $decoded['data'] );
	}

	/**
	 * Tool envelope flagged isError is a failure with the prefix removed.
	 */
	public function test_tool_error_envelope(): void {
		$decoded = Ability_Result::decode( array( 'content' => array( array( 'type' => 'text', 'text' => 'Error: GA4 API error: quota' ) ), 'isError' => true ) );

		$this->assertFalse( $decoded['ok'] );
		$this->assertSame( 'GA4 API error: quota', $decoded['message'] );
		$this->assertSame( 'ability_error', $decoded['code'] );
	}

	/**
	 * Text that is not JSON is a failure rather than a null payload.
	 */
	public function test_text_that_is_not_json_fails(): void {
		$decoded = Ability_Result::decode( array( 'content' => array( array( 'type' => 'text', 'text' => 'Something went wrong' ) ) ) );

		$this->assertFalse( $decoded['ok'] );
		$this->assertSame( 'not_json', $decoded['code'] );
	}

	/**
	 * A JSON false (what Clarity answers on failure) decodes as false, not as a failure the caller cannot see.
	 */
	public function test_json_false_is_passed_through(): void {
		$decoded = Ability_Result::decode( array( 'content' => array( array( 'type' => 'text', 'text' => 'false' ) ) ) );

		$this->assertTrue( $decoded['ok'] );
		$this->assertFalse( $decoded['data'] );
	}

	/**
	 * Resource envelope.
	 */
	public function test_resource_envelope(): void {
		$ok = Ability_Result::decode( array( 'contents' => array( array( 'uri' => 'ga4://overview', 'mimeType' => 'application/json', 'text' => '{"period":"Last 7 days"}' ) ) ) );
		$this->assertTrue( $ok['ok'] );
		$this->assertSame( 'Last 7 days', $ok['data']['period'] );

		$bad = Ability_Result::decode( array( 'contents' => array( array( 'uri' => 'ga4://overview', 'mimeType' => 'text/plain', 'text' => 'Error: no property' ) ) ) );
		$this->assertFalse( $bad['ok'] );
		$this->assertSame( 'no property', $bad['message'] );
	}

	/**
	 * Cross-platform abilities answer with the data array itself, or a lone error key.
	 */
	public function test_plain_array_and_plain_error(): void {
		$plain = Ability_Result::decode( array( 'date_range' => '7daysAgo', 'pages' => array() ) );
		$this->assertTrue( $plain['ok'] );
		$this->assertSame( '7daysAgo', $plain['data']['date_range'] );

		$error = Ability_Result::decode( array( 'error' => 'Insufficient permissions.' ) );
		$this->assertFalse( $error['ok'] );
		$this->assertSame( 'Insufficient permissions.', $error['message'] );
	}

	/**
	 * A WP_Error from core (invalid input, no permission) is a failure with its code.
	 */
	public function test_wp_error(): void {
		$decoded = Ability_Result::decode( new WP_Error( 'ability_invalid_input', 'input is not of type object.' ) );

		$this->assertFalse( $decoded['ok'] );
		$this->assertSame( 'ability_invalid_input', $decoded['code'] );
		$this->assertSame( 'input is not of type object.', $decoded['message'] );
	}
}
