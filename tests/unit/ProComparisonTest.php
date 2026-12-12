<?php
/**
 * Tests for the free vs Pro card on the Connections screen.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Admin\Pro_Comparison;

/**
 * Pro_Comparison test class.
 */
class ProComparisonTest extends TestCase {

	/**
	 * Clear filter stubs.
	 */
	protected function setUp(): void {
		parent::setUp();
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_show_pro_promos'] );
	}

	/**
	 * Clear filter stubs.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_show_pro_promos'] );
		parent::tearDown();
	}

	/**
	 * Capture the card markup.
	 *
	 * @return string
	 */
	private function render(): string {
		ob_start();
		Pro_Comparison::render();
		return (string) ob_get_clean();
	}

	/**
	 * The card is shown when no add-on has switched promos off.
	 */
	public function test_shown_without_pro(): void {
		$html = $this->render();
		$this->assertStringContainsString( 'smac-pro-compare', $html );
		$this->assertStringContainsString( 'href="https://specflux.com/pro/"', $html );
		$this->assertSame( 1, substr_count( $html, '<a ' ), 'Exactly one link.' );
	}

	/**
	 * The list names the Beta additions and labels them as Beta.
	 */
	public function test_lists_youtube_and_hubspot_as_beta(): void {
		$all = implode( ' ', Pro_Comparison::items() );
		$this->assertStringContainsString( 'YouTube Analytics (Beta)', $all );
		$this->assertStringContainsString( 'HubSpot CRM deals (Beta)', $all );
		$this->assertStringContainsString( 'Ahrefs', $all );
	}

	/**
	 * The card prints nothing when the promos filter returns false.
	 */
	public function test_hidden_with_pro(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_show_pro_promos'] = static function () {
			return false;
		};
		$this->assertFalse( Pro_Comparison::should_show() );
		$this->assertSame( '', $this->render() );
	}

	/**
	 * Output is escaped, and the card never uses the short product name.
	 */
	public function test_output_escaped_and_named_in_full(): void {
		$html = $this->render();
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'Specflux Pro', $html );
		$this->assertStringContainsString( 'Specflux Marketing Analytics Chat Pro', $html );
		foreach ( Pro_Comparison::items() as $item ) {
			$this->assertStringContainsString( esc_html( $item ), $html );
		}
		$this->assertStringNotContainsString( 'notice', $html );
	}

	/**
	 * The Connections view prints the card outside the platform panels.
	 */
	public function test_connections_view_calls_card(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/admin/views/connections.php' );
		$this->assertSame( 1, substr_count( $src, 'Pro_Comparison::render()' ) );
	}
}
