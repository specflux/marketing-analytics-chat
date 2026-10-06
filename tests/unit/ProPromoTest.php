<?php
/**
 * Tests for the Pro promo surfaces.
 *
 * @package Specflux_Marketing_Analytics
 */

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Admin\Pro_Promo;

/**
 * Pro promo gating, dismissal, URL and copy tests.
 */
class ProPromoTest extends TestCase {

	/**
	 * Reset mocks.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->reset_state();
	}

	/**
	 * Reset mocks so other test classes are unaffected.
	 */
	protected function tearDown(): void {
		$this->reset_state();
		parent::tearDown();
	}

	/**
	 * Clear all globals this suite touches.
	 */
	private function reset_state(): void {
		global $mock_user_can, $mock_nonce_valid, $mock_json_responses;
		$mock_user_can                 = true;
		$mock_nonce_valid              = true;
		$mock_json_responses           = array();
		$GLOBALS['mock_user_meta']     = array();
		$GLOBALS['mock_filter_overrides'] = array();
		unset( $_POST['nonce'] );
	}

	/**
	 * Render a view template to a string.
	 *
	 * @param string $file View file relative to admin/views.
	 * @return string
	 */
	private function view_source( string $file ): string {
		return (string) file_get_contents( SPECFLUX_MAC_PATH . 'admin/views/' . $file );
	}

	public function test_promos_shown_by_default(): void {
		$this->assertTrue( Pro_Promo::should_show_promos() );
		$this->assertTrue( Pro_Promo::should_show_dashboard_line() );
	}

	public function test_filter_false_hides_all_gated_surfaces(): void {
		$GLOBALS['mock_filter_overrides']['specflux_mac_show_pro_promos'] = false;

		$this->assertFalse( Pro_Promo::should_show_promos() );
		$this->assertFalse( Pro_Promo::should_show_dashboard_line() );
	}

	public function test_views_gate_every_surface_on_the_helper(): void {
		$this->assertStringContainsString( 'Pro_Promo::should_show_promos()', $this->view_source( 'connections.php' ) );
		$this->assertStringContainsString( 'Pro_Promo::should_show_promos()', $this->view_source( 'abilities-catalog.php' ) );
		$this->assertStringContainsString( 'Pro_Promo::should_show_dashboard_line()', $this->view_source( 'dashboard.php' ) );
		$this->assertSame( 1, substr_count( file_get_contents( SPECFLUX_MAC_PATH . 'includes/admin/class-pro-promo.php' ), "apply_filters( 'specflux_mac_show_pro_promos'" ) );
	}

	public function test_dismiss_persists_in_user_meta_and_never_returns(): void {
		global $mock_json_responses;
		$_POST['nonce'] = 'test-nonce';

		( new Pro_Promo() )->handle_dismiss();

		$this->assertTrue( $mock_json_responses[0]['success'] );
		$this->assertTrue( Pro_Promo::is_dashboard_line_dismissed( 1 ) );
		$this->assertSame( 1, (int) get_user_meta( 1, Pro_Promo::META_DISMISSED, true ) );
		$this->assertFalse( Pro_Promo::should_show_dashboard_line() );
	}

	public function test_dismiss_is_per_user(): void {
		update_user_meta( 2, Pro_Promo::META_DISMISSED, 1 );

		$this->assertTrue( Pro_Promo::is_dashboard_line_dismissed( 2 ) );
		$this->assertFalse( Pro_Promo::is_dashboard_line_dismissed( 1 ) );
	}

	public function test_dismiss_rejects_bad_nonce(): void {
		global $mock_nonce_valid, $mock_json_responses;
		$mock_nonce_valid = false;
		$_POST['nonce']   = 'bad';

		( new Pro_Promo() )->handle_dismiss();

		$this->assertFalse( $mock_json_responses[0]['success'] );
		$this->assertFalse( Pro_Promo::is_dashboard_line_dismissed( 1 ) );
	}

	public function test_dismiss_rejects_missing_nonce(): void {
		global $mock_json_responses;

		( new Pro_Promo() )->handle_dismiss();

		$this->assertFalse( $mock_json_responses[0]['success'] );
		$this->assertFalse( Pro_Promo::is_dashboard_line_dismissed( 1 ) );
	}

	public function test_dismiss_rejects_without_capability(): void {
		global $mock_user_can, $mock_json_responses;
		$mock_user_can  = false;
		$_POST['nonce'] = 'test-nonce';

		( new Pro_Promo() )->handle_dismiss();

		$this->assertFalse( $mock_json_responses[0]['success'] );
		$this->assertFalse( Pro_Promo::is_dashboard_line_dismissed( 1 ) );
	}

	public function test_url_builder_uses_pro_page_and_utm(): void {
		foreach ( array( 'connections-tab', 'abilities-catalog', 'dashboard', 'readme' ) as $surface ) {
			$this->assertSame(
				'https://www.specflux.com/pro/?utm_source=plugin&utm_medium=' . $surface,
				Pro_Promo::get_url( $surface )
			);
		}
	}

	public function test_curated_content_has_no_price_tier_or_banned_wording(): void {
		$text = wp_json_encode( array( Pro_Promo::get_curated_abilities(), Pro_Promo::get_platform_cards() ) );

		$this->assertDoesNotMatchRegularExpression( '/[$€£]|\d+\s*(usd|eur|\/\s*(mo|yr|year|month))|price|pricing|\bsingle\b|\bagency\b|unlock|upgrade|google ads/i', $text );
	}

	public function test_curated_abilities_are_pro_category_with_real_shape(): void {
		$abilities = Pro_Promo::get_curated_abilities();

		$this->assertCount( 8, $abilities );
		foreach ( $abilities as $ability ) {
			$this->assertSame( 'pro', $ability['category'] );
			$this->assertStringStartsWith( 'marketing-analytics/', $ability['slug'] );
			$this->assertNotSame( '', $ability['description'] );
		}
	}

	public function test_init_registers_dismiss_hook(): void {
		global $mock_actions;
		$mock_actions = array();

		( new Pro_Promo() )->init();

		$hooks = array_map(
			static function ( $a ) {
				return $a['hook'] ?? ( $a[0] ?? '' );
			},
			(array) $mock_actions
		);
		$this->assertContains( 'wp_ajax_specflux_mac_dismiss_pro_promo', $hooks );
	}

	public function test_seo_note_only_for_title_or_description_issues(): void {
		$this->assertSame( '', Pro_Promo::get_seo_issues_note( array() ) );
		$this->assertSame( '', Pro_Promo::get_seo_issues_note( array( 'missing_focus_keyword' => 3, 'noindex_with_traffic' => 1 ) ) );

		foreach ( Pro_Promo::SEO_TEXT_ISSUES as $type ) {
			$note = Pro_Promo::get_seo_issues_note( array( $type => 1 ) );
			$this->assertStringContainsString( 'rewrite SEO titles and descriptions', $note, $type );
			$this->assertStringContainsString( 'https://www.specflux.com/pro/?utm_source=plugin&utm_medium=chat', $note );
		}
	}

	public function test_seo_note_hidden_when_filter_false(): void {
		$GLOBALS['mock_filter_overrides']['specflux_mac_show_pro_promos'] = false;

		$this->assertSame( '', Pro_Promo::get_seo_issues_note( array( 'missing_seo_title' => 2 ) ) );
	}

	public function test_system_prompt_rule_follows_the_filter(): void {
		$prompt = ( new \Specflux_Marketing_Analytics\Chat\System_Prompt() )->build();
		$this->assertStringContainsString( 'pro_note', $prompt );
		$this->assertStringContainsString( 'once per conversation', $prompt );

		$GLOBALS['mock_filter_overrides']['specflux_mac_show_pro_promos'] = false;
		$prompt = ( new \Specflux_Marketing_Analytics\Chat\System_Prompt() )->build();
		$this->assertStringNotContainsString( 'pro_note', $prompt );
	}

	public function test_content_seo_panel_line_is_gated(): void {
		$this->assertStringContainsString( 'Pro_Promo::should_show_promos()', $this->view_source( 'connections/generic.php' ) );
	}
}
