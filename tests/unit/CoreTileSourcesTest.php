<?php
/**
 * Tests for the core tile adapters.
 *
 * Fixtures in tests/fixtures/dashboard/ are real ability output captured on a seeded site (WooCommerce
 * orders, Contact Form 7 with Flamingo, GiveWP, Koko Analytics). Results for abilities that need
 * Google, Clarity, Bing, Matomo or PageSpeed credentials are written by hand from the code that
 * produces them, and the research file marks those shapes "from code, not observed".
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Core_Tile_Sources;
use Specflux_Marketing_Analytics\Dashboard\Tile_Payload;
use Specflux_Marketing_Analytics\Dashboard\Tile_Source_Registry;

/**
 * Core tile sources test class.
 */
class CoreTileSourcesTest extends TestCase {

	/**
	 * Reset registry state.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options;
		$mock_options = array();
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_tile_sources'] );
		Tile_Source_Registry::reset();
	}

	/**
	 * Load a captured fixture.
	 *
	 * @param string $name Ability slug.
	 * @return array
	 */
	private function fixture( string $name ): array {
		return json_decode( file_get_contents( __DIR__ . '/../fixtures/dashboard/' . $name . '.json' ), true );
	}

	/**
	 * Run a source's normalizer on decoded data.
	 *
	 * @param string $id       Source id.
	 * @param string $shape    Shape.
	 * @param mixed  $data     Decoded ability result.
	 * @param mixed  $previous Decoded previous-period result.
	 * @return array
	 */
	private function normalize( string $id, string $shape, $data, $previous = null ): array {
		$source = Tile_Source_Registry::get( $id );
		$this->assertNotNull( $source, $id );
		$this->assertContains( $shape, $source['shapes'], $id . ' offers ' . $shape );

		return call_user_func( $source['normalize'], $data, $shape, $previous );
	}

	/**
	 * Every adapter, in every shape it offers, turns "nothing came back" into a state and never into data.
	 */
	public function test_empty_results_never_become_zero_data(): void {
		foreach ( Tile_Source_Registry::all() as $id => $source ) {
			foreach ( $source['shapes'] as $shape ) {
				foreach ( array( 'empty array' => array(), 'false' => false, 'null' => null ) as $label => $data ) {
					$payload = call_user_func( $source['normalize'], $data, $shape, null );

					$this->assertTrue( Tile_Payload::is_state( $payload ), "$id / $shape / $label gave " . wp_json_encode( $payload ) );
				}
			}
		}
	}

	/**
	 * Every adapter's payload for its own default arguments is well-formed in every shape (smoke test on empty-ish rows).
	 */
	public function test_source_defaults_are_sane(): void {
		foreach ( Tile_Source_Registry::all() as $id => $source ) {
			$this->assertIsArray( $source['default_args'], $id );
			foreach ( array_keys( $source['shape_args'] ) as $shape ) {
				$this->assertContains( $shape, $source['shapes'], "$id has shape_args for a shape it does not offer" );
			}
		}
	}

	// ----- WooCommerce and Easy Digital Downloads (observed) -------------------

	/**
	 * Revenue and orders kpis use the store currency; the previous value comes from a second run.
	 */
	public function test_woo_revenue_and_orders_kpis(): void {
		$data = $this->fixture( 'get-sales-by-source' );

		$revenue = $this->normalize( 'woo_revenue', 'kpi', $data );
		$this->assertSame( 2200, $revenue['value'] );
		$this->assertSame( 'USD', $revenue['unit'] );
		$this->assertNull( $revenue['previous'] );

		$previous = $data;
		$previous['total_revenue'] = 1100;
		$compared = $this->normalize( 'woo_revenue', 'kpi', $data, $previous );
		$this->assertSame( 1100, $compared['previous'] );
		$this->assertSame( 100.0, $compared['delta_pct'] );

		$this->assertSame( 40, $this->normalize( 'woo_orders', 'kpi', $data )['value'] );
	}

	/**
	 * A store with no paid orders in the period is no data, not a revenue of 0, and its previous period is not a fake 0 either.
	 */
	public function test_woo_without_orders_is_no_data(): void {
		$data                  = $this->fixture( 'get-sales-by-source' );
		$data['total_orders']  = 0;
		$data['total_revenue'] = 0;
		$data['rows']          = array();

		$this->assertSame( 'no_data', $this->normalize( 'woo_revenue', 'kpi', $data )['state'] );
		$this->assertSame( 'no_data', $this->normalize( 'woo_sales_by_source', 'bar', $data )['state'] );

		$with = $this->fixture( 'get-sales-by-source' );
		$this->assertNull( $this->normalize( 'woo_revenue', 'kpi', $with, $data )['previous'], 'An empty previous run leaves previous empty.' );
	}

	/**
	 * Sales by source as a bar and a table, with the Not tracked row kept.
	 */
	public function test_woo_sales_by_source(): void {
		$data = $this->fixture( 'get-sales-by-source' );

		$bar = $this->normalize( 'woo_sales_by_source', 'bar', $data );
		$this->assertSame( 'Referral', $bar['labels'][0] );
		$this->assertSame( 720, $bar['values'][0] );
		$this->assertSame( 'USD', $bar['unit'] );
		$this->assertContains( 'Not tracked', $bar['labels'] );

		$table = $this->normalize( 'woo_sales_by_source', 'table', $data );
		$this->assertSame( array( 'label', 'orders', 'revenue', 'share', 'revenue_change' ), array_column( $table['columns'], 'key' ) );
		$this->assertSame( 6, $table['rows'][0]['orders'] );
		$this->assertNull( $table['rows'][1]['revenue_change'], 'No previous revenue means no change, not 0%.' );
		$this->assertStringContainsString( '35 of 40', $table['note'] );
	}

	/**
	 * The attribution note reads right when every order, no order or some orders have a recorded source.
	 */
	public function test_attribution_note_for_all_none_and_some(): void {
		$this->assertSame( 'All 40 orders have a recorded source.', Core_Tile_Sources::attribution_note( 40, 40 ) );
		$this->assertSame( 'None of the 40 orders has a recorded source; they all show as Not tracked.', Core_Tile_Sources::attribution_note( 0, 40 ) );
		$this->assertSame( '35 of 40 orders have a recorded source; the other 5 show as Not tracked.', Core_Tile_Sources::attribution_note( 35, 40 ) );
		$this->assertSame( 'The only order has a recorded source.', Core_Tile_Sources::attribution_note( 1, 1 ) );
		$this->assertSame( '', Core_Tile_Sources::attribution_note( 0, 0 ) );

		// Through the tile, for the shared Woo, Easy Digital Downloads and SureCart source.
		$data                   = $this->fixture( 'get-sales-by-source' );
		$data['tracked_orders'] = $data['total_orders'];
		$this->assertStringNotContainsString( 'Not tracked', $this->normalize( 'woo_sales_by_source', 'table', $data )['note'] );
		$data['tracked_orders'] = 0;
		$this->assertStringStartsWith( 'None of the 40 orders', $this->normalize( 'woo_sales_by_source', 'table', $data )['note'] );
	}

	/**
	 * Easy Digital Downloads shares the sales shape and adds top downloads.
	 */
	public function test_edd_sources(): void {
		$data                  = $this->fixture( 'get-sales-by-source' );
		$data['store']         = 'easy-digital-downloads';
		$data['top_downloads'] = array(
			array( 'name' => 'Plugin A', 'units' => 12, 'revenue' => 600.0 ),
			array( 'name' => 'Plugin B', 'units' => 3, 'revenue' => 90.5 ),
		);

		$this->assertSame( 2200, $this->normalize( 'edd_revenue', 'kpi', $data )['value'] );
		$this->assertSame( 'edd_sales_by_source', Tile_Source_Registry::get( 'edd_sales_by_source' )['id'] );
		$this->assertSame( 'easy-digital-downloads', Tile_Source_Registry::get( 'edd_revenue' )['default_args']['store'] );

		$table = $this->normalize( 'edd_top_downloads', 'table', $data );
		$this->assertSame( 'Plugin A', $table['rows'][0]['name'] );
		$this->assertSame( 'easy-digital-downloads', Tile_Source_Registry::get( 'edd_top_downloads' )['group'] );

		$none = $data;
		unset( $none['top_downloads'] );
		$this->assertSame( 'no_data', $this->normalize( 'edd_top_downloads', 'bar', $none )['state'] );
	}

	/**
	 * SureCart shares the sales shape; it has revenue, orders and sales by source, and the Woo-only funnel and average order value do not exist for it.
	 */
	public function test_surecart_sources(): void {
		$data          = $this->fixture( 'get-sales-by-source' );
		$data['store'] = 'surecart';

		$this->assertSame( 2200, $this->normalize( 'surecart_revenue', 'kpi', $data )['value'] );
		$this->assertSame( 40, $this->normalize( 'surecart_orders', 'kpi', $data )['value'] );
		$this->assertSame( 'bar', $this->normalize( 'surecart_sales_by_source', 'bar', $data )['shape'] );

		foreach ( array( 'surecart_revenue', 'surecart_orders', 'surecart_sales_by_source' ) as $id ) {
			$source = Tile_Source_Registry::get( $id );
			$this->assertSame( 'surecart', $source['group'] );
			$this->assertSame( 'surecart', $source['default_args']['store'], 'Reads the SureCart store, not the first one active.' );
			$this->assertSame( 'marketing-analytics/get-sales-by-source', $source['ability'] );
			$this->assertFalse( Tile_Source_Registry::is_available( $source ), 'Not listed until SureCart is connected, so Not connected without it.' );
		}

		$this->assertStringContainsString( 'SureCart', Tile_Source_Registry::get( 'surecart_revenue' )['label'] );
		$this->assertNull( Tile_Source_Registry::get( 'surecart_funnel' ) );
		$this->assertNull( Tile_Source_Registry::get( 'surecart_average_order_value' ) );
		$this->assertSame( 'SureCart sales (Beta)', Tile_Source_Registry::group_label( 'surecart' ) );
	}

	/**
	 * Average order value is no data when the ability had no orders to average.
	 */
	public function test_woo_average_order_value(): void {
		$funnel = $this->fixture( 'get-store-funnel' );

		$this->assertSame( 55, $this->normalize( 'woo_average_order_value', 'kpi', $funnel )['value'] );

		$funnel['average_order_value'] = null;
		$this->assertSame( 'no_data', $this->normalize( 'woo_average_order_value', 'kpi', $funnel )['state'] );
	}

	/**
	 * Funnel: orders_only has no funnel, so it is "Not tracked" (observed on a site without GA4).
	 */
	public function test_funnel_orders_only_is_not_tracked(): void {
		$payload = $this->normalize( 'woo_funnel', 'funnel', $this->fixture( 'get-store-funnel' ) );

		$this->assertSame( 'not_tracked', $payload['state'] );
		$this->assertSame( 'no_session_data', $payload['reason'] );
	}

	/**
	 * Funnel from GA4 shop events keeps the ability's basis and leaves unreported stages out.
	 */
	public function test_funnel_with_ga4_events(): void {
		$payload = $this->normalize(
			'woo_funnel',
			'funnel',
			array(
				'basis'  => 'ga4_ecommerce_events',
				'stages' => array(
					array( 'stage' => 'Product views', 'event' => 'view_item', 'events' => 1000, 'rate_from_previous_pct' => null ),
					array( 'stage' => 'Added to cart', 'event' => 'add_to_cart', 'events' => 100, 'rate_from_previous_pct' => 10.0 ),
					array( 'stage' => 'Purchases', 'event' => 'purchase', 'events' => 20, 'rate_from_previous_pct' => 20.0 ),
				),
				'note'   => 'GA4 counts events.',
			)
		);

		$this->assertSame( 'ok', $payload['state'] );
		$this->assertSame( 'ga4_ecommerce_events', $payload['basis'] );
		$this->assertSame( array( 'Product views', 'Added to cart', 'Purchases' ), array_column( $payload['stages'], 'label' ) );
		$this->assertSame( 10.0, $payload['stages'][1]['rate_from_previous'] );
		$this->assertSame( 'GA4 counts events.', $payload['note'] );
	}

	/**
	 * Funnel from sessions to orders is two stages.
	 */
	public function test_funnel_sessions_to_orders(): void {
		$payload = $this->normalize( 'woo_funnel', 'funnel', array( 'basis' => 'sessions_to_orders', 'sessions' => 800, 'paid_orders' => 40 ) );

		$this->assertSame( 'sessions_to_orders', $payload['basis'] );
		$this->assertSame( array( 800, 40 ), array_column( $payload['stages'], 'value' ) );
		$this->assertSame( 5.0, $payload['stages'][1]['rate_from_previous'] );
	}

	/**
	 * Funnel without a basis, or with a basis nobody knows, is refused; GA4 events with a single stage is no data.
	 */
	public function test_funnel_without_basis(): void {
		$stages = array(
			array( 'stage' => 'Product views', 'events' => 1000 ),
			array( 'stage' => 'Purchases', 'events' => 20 ),
		);

		$missing = $this->normalize( 'woo_funnel', 'funnel', array( 'stages' => $stages ) );
		$this->assertSame( 'error', $missing['state'] );
		$this->assertSame( 'missing_basis', $missing['reason'] );

		$one = $this->normalize( 'woo_funnel', 'funnel', array( 'basis' => 'ga4_ecommerce_events', 'stages' => array( $stages[0] ) ) );
		$this->assertSame( 'no_data', $one['state'] );
	}

	// ----- WordPress content and SEO (observed) ----------------------------------

	/**
	 * Content inventory is a table.
	 */
	public function test_content_inventory(): void {
		$data  = $this->fixture( 'get-content-inventory' );
		$table = $this->normalize( 'content_inventory', 'table', $data );

		$this->assertSame( array( 'title', 'type', 'published', 'word_count' ), array_column( $table['columns'], 'key' ) );
		$this->assertSame( $data['items'][0]['title'], $table['rows'][0]['title'] );
		$this->assertSame( 4, $table['total_rows'] );
	}

	/**
	 * Content performance with neither GA4 nor Search Console is "not connected" (observed), not a table of nulls.
	 */
	public function test_content_performance_without_analytics(): void {
		$data = $this->fixture( 'get-content-performance' );

		$payload = $this->normalize( 'content_performance', 'table', $data );

		$this->assertSame( 'not_connected', $payload['state'] );
		$this->assertSame( 'analytics_not_connected', $payload['reason'] );
	}

	/**
	 * Content performance with figures keeps rows without them as null and out of the bar.
	 */
	public function test_content_performance_with_figures(): void {
		$data                                    = $this->fixture( 'get-content-performance' );
		$data['data_status']                     = array( 'ga4' => 'ok', 'gsc' => 'not_connected' );
		$data['items'][0]['metrics']['views']    = 120;
		$data['items'][1]['metrics']['views']    = 80;
		$data['items'][1]['metrics']['clicks']   = 6;
		$data['items'][1]['metrics']['ctr']      = 0.05;

		$table = $this->normalize( 'content_performance', 'table', $data );
		$this->assertSame( 120, $table['rows'][0]['views'] );
		$this->assertNull( $table['rows'][2]['views'], 'A page without figures is null, not 0.' );
		$this->assertSame( 5.0, $table['rows'][1]['ctr'] );

		$bar = $this->normalize( 'content_performance', 'bar', $data );
		$this->assertCount( 2, $bar['labels'], 'Only pages with views are in the bar.' );

		$data['data_status']['ga4'] = 'error';
		foreach ( $data['items'] as &$item ) {
			$item['metrics'] = array( 'views' => null, 'clicks' => null, 'impressions' => null, 'position' => null, 'ctr' => null );
		}
		unset( $item );
		$this->assertSame( 'no_data', $this->normalize( 'content_performance', 'table', $data )['state'], 'Connected but nothing came back.' );
	}

	/**
	 * SEO issues: no SEO plugin and no Search Console means no check ran, so zero issues is "Not tracked" (observed).
	 */
	public function test_seo_issues_not_tracked_when_no_check_ran(): void {
		$data = $this->fixture( 'find-seo-issues' );

		$payload = $this->normalize( 'seo_issues', 'kpi', $data );

		$this->assertSame( 'not_tracked', $payload['state'] );
		$this->assertSame( 'no_checks_ran', $payload['reason'] );
	}

	/**
	 * SEO issues with a check that ran: a kpi, a bar by type and a zero that is real.
	 */
	public function test_seo_issues_with_checks(): void {
		$data                   = $this->fixture( 'find-seo-issues' );
		$data['seo_plugin']     = 'Yoast SEO';
		$data['total_issues']   = 7;
		$data['counts_by_type'] = array( 'missing_meta_description' => 4, 'title_too_long' => 3 );

		$this->assertSame( 7, $this->normalize( 'seo_issues', 'kpi', $data )['value'] );

		$bar = $this->normalize( 'seo_issues', 'bar', $data );
		$this->assertSame( array( 'Missing meta description', 'Title too long' ), $bar['labels'] );

		$data['total_issues']   = 0;
		$data['counts_by_type'] = array();
		$zero                   = $this->normalize( 'seo_issues', 'kpi', $data );
		$this->assertSame( 0, $zero['value'], 'With a check that ran, 0 issues is a real answer.' );

		$data['pages_scanned'] = 0;
		$this->assertSame( 'no_data', $this->normalize( 'seo_issues', 'kpi', $data )['state'] );
	}

	// ----- Forms (observed) --------------------------------------------------------

	/**
	 * Form entries: kpi with native previous and daily series, trend summed over forms, bar and table per form.
	 */
	public function test_form_entries(): void {
		$data = $this->fixture( 'get-form-entries' );

		$kpi = $this->normalize( 'forms_entries', 'kpi', $data );
		$this->assertSame( 14, $kpi['value'] );
		$this->assertSame( 0, $kpi['previous'] );
		$this->assertNull( $kpi['delta_pct'], 'Growth from 0 is undefined, not infinite.' );
		$this->assertCount( 14, $kpi['series'] );

		$trend = $this->normalize( 'forms_entries', 'trend', $data );
		$this->assertCount( 14, $trend['series'] );
		$this->assertSame( 1, $trend['series'][0]['value'] );

		$bar = $this->normalize( 'forms_entries', 'bar', $data );
		$this->assertSame( array( 'Contact Form 7 (unassigned)' ), $bar['labels'] );
		$this->assertSame( array( 14 ), $bar['values'] );

		$table = $this->normalize( 'forms_entries', 'table', $data );
		$this->assertNull( $table['rows'][0]['change_pct'] );
	}

	/**
	 * Two forms on the same day add up in the trend.
	 */
	public function test_form_entries_trend_sums_forms(): void {
		$data           = $this->fixture( 'get-form-entries' );
		$data['forms'][] = array(
			'title'   => 'Second',
			'entries' => 2,
			'series'  => array( array( 'date' => '2026-11-22', 'entries' => 2 ) ),
		);

		$trend = $this->normalize( 'forms_entries', 'trend', $data );

		$this->assertSame( 3, $trend['series'][0]['value'] );
	}

	/**
	 * No entries is no data.
	 */
	public function test_form_entries_none(): void {
		$data                  = $this->fixture( 'get-form-entries' );
		$data['total_entries'] = 0;
		$data['forms']         = array();

		$this->assertSame( 'no_data', $this->normalize( 'forms_entries', 'kpi', $data )['state'] );
	}

	/**
	 * Lead sources and leads by page.
	 */
	public function test_lead_sources_and_pages(): void {
		$sources = $this->normalize( 'forms_lead_sources', 'table', $this->fixture( 'get-lead-sources' ) );
		$this->assertSame( 'newsletter / email', $sources['rows'][0]['label'] );
		$this->assertSame( 4, $sources['rows'][0]['entries'] );

		$bar = $this->normalize( 'forms_lead_sources', 'bar', $this->fixture( 'get-lead-sources' ) );
		$this->assertSame( array( 4, 3 ), $bar['values'] );

		$pages = $this->normalize( 'forms_leads_by_page', 'table', $this->fixture( 'get-leads-by-page' ) );
		$this->assertSame( '/contact', $pages['rows'][0]['path'] );
		$this->assertNull( $pages['rows'][0]['ga4_views'], 'GA4 not connected: views are null, not 0.' );
		$this->assertNull( $pages['rows'][0]['conversion_rate_pct'] );
		$this->assertSame( 'no_data', $this->normalize( 'forms_leads_by_page', 'bar', array( 'pages' => array() ) )['state'] );
	}

	// ----- GiveWP (observed) ---------------------------------------------------------

	/**
	 * Donations: amount and count kpis, and a bar by source in the primary currency.
	 */
	public function test_givewp(): void {
		$data = $this->fixture( 'get-donations-by-source' );

		$amount = $this->normalize( 'give_donations_amount', 'kpi', $data );
		$this->assertSame( 210, $amount['value'] );
		$this->assertSame( 'USD', $amount['unit'] );
		$this->assertNull( $amount['delta_pct'] );

		$this->assertSame( 6, $this->normalize( 'give_donations_count', 'kpi', $data )['value'] );

		$bar = $this->normalize( 'give_by_source', 'bar', $data );
		$this->assertSame( array( 'Not tracked', 'Paid Search' ), $bar['labels'] );
		$this->assertSame( 'USD', $bar['unit'] );

		$data['currencies'][] = array( 'currency' => 'EUR', 'donations' => 1, 'amount' => 5, 'rows' => array() );
		$this->assertNotSame( '', $this->normalize( 'give_donations_amount', 'kpi', $data )['note'], 'A second currency is mentioned, not added in.' );

		$this->assertSame( 'no_data', $this->normalize( 'give_donations_amount', 'kpi', array( 'currencies' => array() ) )['state'] );
	}

	// ----- Site analytics plugin (observed) -------------------------------------------

	/**
	 * Local analytics: kpi with native previous, a trend, top pages and referrers.
	 */
	public function test_local_analytics(): void {
		$traffic = $this->fixture( 'get-site-traffic' );

		$kpi = $this->normalize( 'site_visitors', 'kpi', $traffic );
		$this->assertSame( 1032, $kpi['value'] );
		$this->assertSame( 760, $kpi['previous'] );
		$this->assertSame( 35.8, $kpi['delta_pct'] );
		$this->assertCount( 6, $kpi['series'] );
		$this->assertSame( 'Koko Analytics', $kpi['note'] );

		$trend = $this->normalize( 'site_pageviews', 'trend', $traffic );
		$this->assertSame( '2026-11-13', $trend['series'][0]['date'] );
		$this->assertSame( 42, $trend['series'][0]['value'] );

		$pages = $this->normalize( 'site_top_pages', 'table', $this->fixture( 'get-site-top-pages' ) );
		$this->assertSame( '/', $pages['rows'][0]['path'] );

		$referrers = $this->normalize( 'site_referrers', 'bar', $this->fixture( 'get-site-referrers' ) );
		$this->assertSame( array( 'google.com', 'news.example' ), $referrers['labels'] );

		$traffic['totals']['pageviews'] = null;
		$this->assertSame( 'no_data', $this->normalize( 'site_pageviews', 'kpi', $traffic )['state'] );
	}

	// ----- Google Analytics 4 (from code) ----------------------------------------------

	/**
	 * GA4 returns every metric as a string; a rate becomes a percentage.
	 */
	public function test_ga4_kpis(): void {
		$report = array(
			'rows'      => array( array( 'sessions' => '1250', 'engagementRate' => '0.5634' ) ),
			'totals'    => array(),
			'row_count' => 1,
		);

		$sessions = $this->normalize( 'ga4_sessions', 'kpi', $report );
		$this->assertSame( 1250, $sessions['value'] );

		$previous = array( 'rows' => array( array( 'sessions' => '1000' ) ) );
		$this->assertSame( 25.0, $this->normalize( 'ga4_sessions', 'kpi', $report, $previous )['delta_pct'] );

		$rate = $this->normalize( 'ga4_engagement_rate', 'kpi', $report );
		$this->assertSame( 56.3, $rate['value'] );
		$this->assertSame( '%', $rate['unit'] );

		$this->assertSame( 'no_data', $this->normalize( 'ga4_sessions', 'kpi', array( 'rows' => array(), 'totals' => array(), 'row_count' => 0 ) )['state'] );
		$this->assertSame( 'no_data', $this->normalize( 'ga4_sessions', 'kpi', array( 'rows' => array( array( 'users' => '4' ) ) ) )['state'], 'The metric is absent: no data, not 0.' );
	}

	/**
	 * GA4 trend: dates are YYYYMMDD and arrive in any order; a comparison run gives the comparison series.
	 */
	public function test_ga4_trend(): void {
		$report   = array(
			'rows' => array(
				array( 'date' => '20261203', 'sessions' => '30' ),
				array( 'date' => '20261201', 'sessions' => '10' ),
				array( 'date' => '20261202', 'sessions' => '20' ),
			),
		);
		$previous = array( 'rows' => array( array( 'date' => '20261125', 'sessions' => '8' ) ) );

		$trend = $this->normalize( 'ga4_sessions', 'trend', $report, $previous );

		$this->assertSame( array( '2026-12-01', '2026-12-02', '2026-12-03' ), array_column( $trend['series'], 'date' ) );
		$this->assertSame( array( 10, 20, 30 ), array_column( $trend['series'], 'value' ) );
		$this->assertSame( '2026-11-25', $trend['comparison'][0]['date'] );
		$this->assertSame( array( 'dimensions' => array( 'date' ) ), Tile_Source_Registry::get( 'ga4_sessions' )['shape_args']['trend'] );
	}

	/**
	 * GA4 breakdowns sort biggest first and cap at 25 rows.
	 */
	public function test_ga4_breakdowns(): void {
		$rows = array();
		for ( $i = 1; $i <= 40; $i++ ) {
			$rows[] = array( 'deviceCategory' => 'Device ' . $i, 'sessions' => (string) $i );
		}

		$bar = $this->normalize( 'ga4_sessions_by_device', 'bar', array( 'rows' => $rows ) );
		$this->assertCount( 25, $bar['labels'] );
		$this->assertSame( 'Device 40', $bar['labels'][0] );

		$table = $this->normalize( 'ga4_sessions_by_device', 'table', array( 'rows' => $rows ) );
		$this->assertCount( 25, $table['rows'] );
		$this->assertSame( 40, $table['total_rows'] );
		$this->assertTrue( $table['truncated'] );
	}

	/**
	 * GA4 traffic sources and realtime.
	 */
	public function test_ga4_traffic_sources_and_realtime(): void {
		$sources = $this->normalize(
			'ga4_traffic_sources',
			'bar',
			array(
				'rows' => array(
					array( 'sessionSource' => 'newsletter', 'sessionMedium' => 'email', 'sessionCampaignName' => 'x', 'sessions' => '5', 'activeUsers' => '4' ),
					array( 'sessionSource' => 'google', 'sessionMedium' => 'organic', 'sessionCampaignName' => '(not set)', 'sessions' => '50', 'activeUsers' => '40' ),
				),
			)
		);
		$this->assertSame( array( 'google / organic', 'newsletter / email' ), $sources['labels'] );

		$this->assertSame( 7, $this->normalize( 'ga4_realtime_users', 'kpi', array( 'rows' => array( array( 'activeUsers' => '7' ) ) ) )['value'] );
		$this->assertSame( 'no_data', $this->normalize( 'ga4_realtime_users', 'kpi', array( 'rows' => array() ) )['state'] );
	}

	// ----- Search Console (from code) ----------------------------------------------------

	/**
	 * Search Console kpis read the single overall row; CTR becomes a percentage.
	 */
	public function test_gsc_kpis(): void {
		$report = array( 'rows' => array( array( 'clicks' => 120, 'impressions' => 4000, 'ctr' => 0.03, 'position' => 14.2567 ) ), 'row_count' => 1 );

		$this->assertSame( 120, $this->normalize( 'gsc_clicks', 'kpi', $report )['value'] );
		$this->assertSame( 3.0, $this->normalize( 'gsc_ctr', 'kpi', $report )['value'] );
		$this->assertSame( 14.3, $this->normalize( 'gsc_position', 'kpi', $report )['value'] );
		$this->assertSame( 'no_data', $this->normalize( 'gsc_clicks', 'kpi', array( 'rows' => array(), 'row_count' => 0 ) )['state'] );
		$this->assertSame( array( 'kpi' ), Tile_Source_Registry::get( 'gsc_clicks' )['shapes'], 'No trend: the ability cannot group by date.' );
	}

	/**
	 * Search Console query and page lists read the `key`, biggest clicks first.
	 */
	public function test_gsc_lists(): void {
		$report = array(
			'rows' => array(
				array( 'key' => 'small', 'keys' => array( 'small' ), 'clicks' => 2, 'impressions' => 90, 'ctr' => 0.0222, 'position' => 8.1 ),
				array( 'keys' => array( 'big' ), 'clicks' => 20, 'impressions' => 200, 'ctr' => 0.1, 'position' => 3.04 ),
			),
		);

		$table = $this->normalize( 'gsc_top_queries', 'table', $report );

		$this->assertSame( 'big', $table['rows'][0]['key'] );
		$this->assertSame( 10.0, $table['rows'][0]['ctr'] );
		$this->assertSame( array( 20, 2 ), $this->normalize( 'gsc_top_pages', 'bar', $report )['values'] );

		$sitemaps = $this->normalize( 'gsc_sitemaps', 'table', array( array( 'path' => 'https://x.test/sitemap.xml', 'last_submitted' => '2026-12-01T10:00:00.000Z', 'warnings' => '0', 'errors' => '2' ) ) );
		$this->assertSame( '2026-12-01', $sitemaps['rows'][0]['last_submitted'] );
		$this->assertSame( 2, $sitemaps['rows'][0]['errors'] );
		$this->assertSame( 'no_data', $this->normalize( 'gsc_sitemaps', 'table', array() )['state'] );
	}

	// ----- Clarity (from code) ------------------------------------------------------------

	/**
	 * Clarity kpis find their metric by name; a response of `false` (what the ability returns on failure) is an error.
	 */
	public function test_clarity(): void {
		$insights = array(
			array( 'metricName' => 'Traffic', 'information' => array( array( 'totalSessionCount' => '128', 'distinctUserCount' => '100', 'pagesPerSessionPercentage' => 1.84 ) ) ),
			array( 'metricName' => 'ScrollDepth', 'information' => array( array( 'averageScrollDepth' => 52.37 ) ) ),
			array( 'metricName' => 'RageClickCount', 'information' => array( array( 'sessionsWithMetricPercentage' => 3.2 ) ) ),
		);

		$this->assertSame( 128, $this->normalize( 'clarity_sessions', 'kpi', $insights )['value'] );
		$this->assertSame( 52.4, $this->normalize( 'clarity_scroll_depth', 'kpi', $insights )['value'] );
		$this->assertSame( '%', $this->normalize( 'clarity_rage_clicks', 'kpi', $insights )['unit'] );
		$this->assertSame( 'no_data', $this->normalize( 'clarity_dead_clicks', 'kpi', $insights )['state'], 'Metric absent from the response.' );
		$this->assertSame( 'error', $this->normalize( 'clarity_sessions', 'kpi', false )['state'] );
	}

	/**
	 * Clarity by device reads one Traffic row per device.
	 */
	public function test_clarity_by_device(): void {
		$insights = array(
			array(
				'metricName'  => 'Traffic',
				'information' => array(
					array( 'Device' => 'Mobile', 'totalSessionCount' => '90', 'distinctUserCount' => '70' ),
					array( 'Device' => 'PC', 'totalSessionCount' => '40', 'distinctUserCount' => '35' ),
				),
			),
		);

		$bar = $this->normalize( 'clarity_sessions_by_device', 'bar', $insights );

		$this->assertSame( array( 'Mobile', 'PC' ), $bar['labels'] );
		$this->assertSame( array( 90, 40 ), $bar['values'] );
	}

	// ----- Cross-platform, Bing, Matomo, PageSpeed (from code) ----------------------------

	/**
	 * Top content merges GA4 and Search Console; a page without a figure from one side has null, not 0.
	 */
	public function test_top_content(): void {
		$data = array(
			'date_range' => '28daysAgo',
			'total'      => 2,
			'pages'      => array(
				array( 'path' => '/b/', 'title' => '', 'clicks' => 4, 'impressions' => 90, 'ctr' => 0.04, 'position' => 7 ),
				array( 'path' => '/a/', 'title' => 'Page A', 'screenPageViews' => '300', 'bounceRate' => '0.41', 'averageSessionDuration' => '55' ),
			),
		);

		$table = $this->normalize( 'top_content', 'table', $data );

		$this->assertSame( 'Page A', $table['rows'][0]['title'] );
		$this->assertSame( 300, $table['rows'][0]['views'] );
		$this->assertSame( 41.0, $table['rows'][0]['bounce_rate'] );
		$this->assertNull( $table['rows'][0]['clicks'], 'Not in Search Console: null, not 0.' );
		$this->assertSame( '/b/', $table['rows'][1]['title'], 'No title falls back to the path.' );
		$this->assertNull( $table['rows'][1]['views'] );
		$this->assertCount( 1, $this->normalize( 'top_content', 'bar', $data )['labels'] );
	}

	/**
	 * Bing: totals for the kpi, daily rows for the trend, and an empty period is not a 0 total.
	 */
	public function test_bing(): void {
		$data = array(
			'period'    => array( 'start_date' => '2026-11-01', 'end_date' => '2026-11-28' ),
			'totals'    => array( 'clicks' => 30, 'impressions' => 900, 'ctr' => 0.0333 ),
			'rows'      => array(
				array( 'date' => '2026-11-02', 'clicks' => 10, 'impressions' => 300 ),
				array( 'date' => '2026-11-01', 'clicks' => 20, 'impressions' => 600 ),
			),
			'row_count' => 2,
		);

		$this->assertSame( 30, $this->normalize( 'bing_clicks', 'kpi', $data )['value'] );
		$trend = $this->normalize( 'bing_impressions', 'trend', $data );
		$this->assertSame( array( 600, 300 ), array_column( $trend['series'], 'value' ), 'Oldest day first.' );

		$empty = array( 'totals' => array( 'clicks' => 0, 'impressions' => 0, 'ctr' => 0 ), 'rows' => array(), 'row_count' => 0 );
		$this->assertSame( 'no_data', $this->normalize( 'bing_clicks', 'kpi', $empty )['state'] );
		$this->assertSame( 'no_data', $this->normalize( 'bing_clicks', 'trend', $empty )['state'] );

		$queries = $this->normalize( 'bing_top_queries', 'table', array( 'rows' => array( array( 'query' => 'blue widgets', 'clicks' => 5, 'impressions' => 50, 'ctr' => 0.1 ) ) ) );
		$this->assertSame( 'blue widgets', $queries['rows'][0]['key'] );
		$this->assertSame( 10.0, $queries['rows'][0]['ctr'] );

		$crawl = array( 'rows' => array( array( 'date' => '2026-11-01', 'in_index' => 90, 'crawl_errors' => 2 ), array( 'date' => '2026-11-02', 'in_index' => 95, 'crawl_errors' => 0 ) ) );
		$this->assertSame( 95, $this->normalize( 'bing_indexed_pages', 'kpi', $crawl )['value'], 'The latest day.' );
		$this->assertSame( 0, $this->normalize( 'bing_crawl_errors', 'kpi', $crawl )['value'], 'Bing reported 0 errors that day: a real zero.' );
	}

	/**
	 * Matomo: native previous and change, percentage rates, and its all-zero "no data" answer.
	 */
	public function test_matomo(): void {
		$traffic = array(
			'period'   => array( 'start_date' => '2026-11-01', 'end_date' => '2026-11-28' ),
			'totals'   => array( 'visits' => 300, 'unique_visitors' => null, 'actions' => 900, 'bounce_rate' => 0.4567, 'avg_time_on_site_sec' => 75 ),
			'previous' => array( 'start_date' => '2026-10-04', 'end_date' => '2026-10-31', 'visits' => 200, 'unique_visitors' => null, 'actions' => 700, 'bounce_rate' => 0.5, 'avg_time_on_site_sec' => 70 ),
			'change'   => array(),
		);

		$visits = $this->normalize( 'matomo_visits', 'kpi', $traffic );
		$this->assertSame( 300, $visits['value'] );
		$this->assertSame( 200, $visits['previous'] );
		$this->assertSame( 50.0, $visits['delta_pct'] );
		$this->assertSame( 45.7, $this->normalize( 'matomo_bounce_rate', 'kpi', $traffic )['value'] );
		$this->assertSame( 's', $this->normalize( 'matomo_avg_time_on_site', 'kpi', $traffic )['unit'] );
		$this->assertSame( 'no_data', $this->normalize( 'matomo_unique_visitors', 'kpi', $traffic )['state'], 'Matomo did not provide uniques for this range.' );

		$zeros = $traffic;
		$zeros['totals'] = array( 'visits' => 0, 'unique_visitors' => null, 'actions' => 0, 'bounce_rate' => null, 'avg_time_on_site_sec' => 0 );
		$this->assertSame( 'no_data', $this->normalize( 'matomo_visits', 'kpi', $zeros )['state'] );
	}

	/**
	 * Matomo lists and goals.
	 */
	public function test_matomo_lists(): void {
		$pages = $this->normalize( 'matomo_top_pages', 'bar', array( 'rows' => array( array( 'page' => '/x', 'pageviews' => 40, 'visits' => 30, 'bounce_rate' => 0.2 ) ) ) );
		$this->assertSame( array( 40 ), $pages['values'] );

		$sources = array(
			'referrer_types' => array( array( 'name' => 'Search Engines', 'visits' => 50, 'actions' => 80 ), array( 'name' => 'Direct Entry', 'visits' => 90, 'actions' => 100 ) ),
			'websites'       => array(),
		);
		$this->assertSame( array( 'Direct Entry', 'Search Engines' ), $this->normalize( 'matomo_referrer_types', 'bar', $sources )['labels'] );
		$this->assertSame( 'no_data', $this->normalize( 'matomo_referring_sites', 'bar', $sources )['state'] );

		$goals = array( 'totals' => array( 'conversions' => 9 ), 'goals' => array( array( 'goal_id' => 2, 'name' => '', 'conversions' => 9, 'revenue' => 90.0, 'conversion_rate' => 0.03 ) ) );
		$this->assertSame( 9, $this->normalize( 'matomo_conversions', 'kpi', $goals )['value'] );
		$this->assertSame( 'Goal 2', $this->normalize( 'matomo_goals', 'table', $goals )['rows'][0]['name'] );
	}

	/**
	 * PageSpeed: a queued run is "no data, pending" and never a score of 0; a score is a kpi out of 100.
	 */
	public function test_pagespeed(): void {
		$queued = array( 'status' => 'queued', 'url' => 'https://x.test/', 'strategy' => 'mobile', 'retry_after_seconds' => 60 );
		foreach ( array( 'pagespeed_score' => 'kpi', 'pagespeed_lab_metrics' => 'table', 'core_web_vitals' => 'table' ) as $id => $shape ) {
			$payload = $this->normalize( $id, $shape, $queued );
			$this->assertSame( 'no_data', $payload['state'], $id );
			$this->assertSame( 'pending', $payload['reason'], $id );
		}

		$summary = array( 'url' => 'https://x.test/', 'strategy' => 'mobile', 'score' => 87, 'lab' => array( 'lcp' => array( 'value' => 2100, 'display_value' => '2.1 s' ), 'cls' => array( 'value' => 0.02, 'display_value' => '0.02' ) ) );
		$score   = $this->normalize( 'pagespeed_score', 'kpi', $summary );
		$this->assertSame( 87, $score['value'] );
		$this->assertSame( '/100', $score['unit'] );
		$this->assertSame( 'LCP', $this->normalize( 'pagespeed_lab_metrics', 'table', $summary )['rows'][0]['metric'] );

		$summary['score'] = null;
		$this->assertSame( 'no_data', $this->normalize( 'pagespeed_score', 'kpi', $summary )['state'] );
	}

	/**
	 * Speed of the top pages: scores per page; pages still being measured are said so; with none measured yet it is no data.
	 */
	public function test_pagespeed_top_pages(): void {
		$data = array(
			'source'   => 'ga4_top_pages_28d',
			'strategy' => 'mobile',
			'rows'     => array(
				array( 'url' => 'https://x.test/', 'views_28d' => 900, 'score' => 71, 'lcp' => '3.1 s', 'cls' => '0.01', 'tbt' => '120 ms' ),
				array( 'url' => 'https://x.test/old/', 'error' => 'Page not found' ),
			),
			'complete' => false,
			'queued'   => array( 'https://x.test/a/' ),
		);

		$table = $this->normalize( 'pagespeed_top_pages', 'table', $data );

		$this->assertSame( 71, $table['rows'][0]['score'] );
		$this->assertNull( $table['rows'][1]['score'], 'A page that errored has no score, not 0.' );
		$this->assertNotSame( '', $table['note'] );

		$none = array( 'rows' => array(), 'complete' => false, 'queued' => array( 'https://x.test/' ) );
		$this->assertSame( 'no_data', $this->normalize( 'pagespeed_top_pages', 'table', $none )['state'] );
	}

	/**
	 * Core Web Vitals: page data if present, else the origin's with a note; neither is "Not tracked".
	 */
	public function test_core_web_vitals(): void {
		$origin = array(
			'url'               => 'https://x.test/',
			'strategy'          => 'mobile',
			'page_field_data'   => null,
			'origin_field_data' => array( 'metrics' => array( 'lcp_ms' => array( 'percentile' => 2400, 'category' => 'AVERAGE' ), 'cls' => array( 'percentile' => 0.05, 'category' => 'FAST' ) ) ),
			'page_assessment'   => 'no_data',
		);

		$table = $this->normalize( 'core_web_vitals', 'table', $origin );
		$this->assertSame( 'Largest Contentful Paint', $table['rows'][0]['metric'] );
		$this->assertSame( '2400 ms', $table['rows'][0]['value'] );
		$this->assertSame( 'Average', $table['rows'][0]['rating'] );
		$this->assertSame( '0.05', $table['rows'][1]['value'] );
		$this->assertNotSame( '', $table['note'] );

		$none = $this->normalize( 'core_web_vitals', 'table', array( 'page_field_data' => null, 'origin_field_data' => null ) );
		$this->assertSame( 'not_tracked', $none['state'] );
	}
}
