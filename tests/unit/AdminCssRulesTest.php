<?php
/**
 * Guards for CSS rules that have no other test coverage.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;

/**
 * Admin CSS rule test class.
 */
class AdminCssRulesTest extends TestCase {

	/**
	 * Read an admin stylesheet.
	 *
	 * @param string $name File name.
	 * @return string
	 */
	private function css( string $name ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/admin/css/' . $name );
	}

	/**
	 * Add-on setup steps in the Connections slot keep their numbers.
	 */
	public function test_add_on_ordered_lists_are_numbered(): void {
		$css = $this->css( 'aui-forms.css' );
		$this->assertMatchesRegularExpression( '/\.aui \.smac-pro-slot ol\s*\{[^}]*list-style: decimal/', $css );
		$this->assertMatchesRegularExpression( '/\.aui \.smac-pro-slot ol > li\s*\{[^}]*display: list-item/', $css );
	}

	/**
	 * A lone small tile fills the row on narrow screens, and only there.
	 */
	public function test_lone_small_tile_fills_row_on_narrow_screens(): void {
		$css = $this->css( 'aui-dashboard.css' );
		preg_match_all( '/@media \(max-width: 782px\) \{.*?\n\}/s', $css, $m );
		$block = implode( "\n", $m[0] );
		$this->assertStringContainsString( ':not(:has(+ .smac-tile[data-size="S"]))', $block );
		$this->assertStringContainsString( '{ grid-column: span 12; }', $block );
		$outside = str_replace( $m[0], '', $css );
		$this->assertStringNotContainsString( ':has(+ .smac-tile', $outside );
	}
}
