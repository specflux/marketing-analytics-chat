<?php
/**
 * Tests for the SureCart sales reader, platform, ability, attribution capture and weekly row.
 *
 * SureCart is simulated at the two seams that call its model layer, so no SureCart
 * code or network is needed. The real data path is unverified (needs a SureCart
 * test-mode store).
 *
 * @package Specflux_Marketing_Analytics
 */

namespace {
	if ( ! function_exists( 'wp_has_consent' ) ) {
		/**
		 * Stand-in for the WP Consent API (same contract as SourceCaptureTest's).
		 *
		 * @param string $category Category.
		 * @return bool
		 */
		function wp_has_consent( $category ) {
			return ! isset( $GLOBALS['a0_consent'] ) || ( $GLOBALS['a0_consent'] && 'statistics' === $category );
		}
	}
	if ( ! class_exists( 'WP_REST_Request' ) ) {
		/**
		 * Minimal stand-in for WP_REST_Request.
		 */
		class WP_REST_Request {

			/**
			 * Params.
			 *
			 * @var array
			 */
			public $params = array();

			/**
			 * Method.
			 *
			 * @var string
			 */
			private $method;

			/**
			 * Route.
			 *
			 * @var string
			 */
			private $route;

			/**
			 * Constructor.
			 *
			 * @param string $method Method.
			 * @param string $route  Route.
			 */
			public function __construct( $method = 'GET', $route = '' ) {
				$this->method = $method;
				$this->route  = $route;
			}

			/**
			 * Method.
			 *
			 * @return string
			 */
			public function get_method() {
				return $this->method;
			}

			/**
			 * Route.
			 *
			 * @return string
			 */
			public function get_route() {
				return $this->route;
			}

			/**
			 * Get a param.
			 *
			 * @param string $key Key.
			 * @return mixed
			 */
			public function get_param( $key ) {
				return $this->params[ $key ] ?? null;
			}

			/**
			 * Set a param.
			 *
			 * @param string $key   Key.
			 * @param mixed  $value Value.
			 */
			public function set_param( $key, $value ) {
				$this->params[ $key ] = $value;
			}
		}
	}
}

namespace Specflux_Marketing_Analytics\Tests\unit {

	use PHPUnit\Framework\TestCase;
	use Specflux_Marketing_Analytics\Abilities\Abilities_Registrar;
	use Specflux_Marketing_Analytics\Abilities\Woo_Abilities;
	use Specflux_Marketing_Analytics\Attribution\Attribution_Hooks;
	use Specflux_Marketing_Analytics\Attribution\Source_Capture;
	use Specflux_Marketing_Analytics\Commerce\Surecart_Platform;
	use Specflux_Marketing_Analytics\Commerce\Surecart_Sales_Reader;
	use Specflux_Marketing_Analytics\Commerce\Woo_Sales_Reader;
	use Specflux_Marketing_Analytics\Reports\Weekly_Summary;

	/**
	 * Reader fed from in-memory orders instead of SureCart's model layer.
	 */
	class Surecart_Reader_Double extends Surecart_Sales_Reader {

		/**
		 * Orders, as SureCart models would return them (stdClass with an expanded checkout).
		 *
		 * @var object[]
		 */
		public $orders = array();

		/**
		 * Whether SureCart counts as active.
		 *
		 * @var bool
		 */
		public $active = true;

		/**
		 * Whether SureCart holds an API token.
		 *
		 * @var bool
		 */
		public $token = true;

		/**
		 * When set, every call returns this WP_Error instead of data.
		 *
		 * @var \WP_Error|null
		 */
		public $error = null;

		/**
		 * Recorded filter calls (rules, page, per_page).
		 *
		 * @var array[]
		 */
		public $calls = array();

		/**
		 * Recorded by-id calls.
		 *
		 * @var array[]
		 */
		public $id_calls = array();

		/**
		 * Simulated clock, seconds added after every filter call.
		 *
		 * @var float
		 */
		public $clock = 1000.0;

		/**
		 * Seconds each page takes.
		 *
		 * @var float
		 */
		public $page_seconds = 0.0;

		/**
		 * Active flag.
		 *
		 * @return bool
		 */
		public function available(): bool {
			return $this->active;
		}

		/**
		 * Token flag.
		 *
		 * @return bool
		 */
		public function connected(): bool {
			return $this->token;
		}

		/**
		 * Clock.
		 *
		 * @return float
		 */
		protected function now(): float {
			return $this->clock;
		}

		/**
		 * Mimic Order::filter(): date rules on created_at (whole dates), status, paging.
		 *
		 * @param array $rules    Rule tree.
		 * @param int   $page     Page.
		 * @param int   $per_page Page size.
		 * @return object|\WP_Error
		 */
		protected function run_filter( array $rules, int $page, int $per_page ) {
			$this->calls[] = array( $rules, $page, $per_page );
			$this->clock  += $this->page_seconds;
			if ( $this->error ) {
				return $this->error;
			}

			$matches = array();
			foreach ( $this->orders as $order ) {
				$ok = true;
				foreach ( $rules['conditions'] ?? array( $rules ) as $cond ) {
					$day = gmdate( 'Y-m-d', (int) $order->created_at );
					if ( 'created_at' === $cond['attribute_name'] && 'is_on_or_after' === $cond['operator_label'] && $day < $cond['comparison_value'] ) {
						$ok = false;
					}
					if ( 'created_at' === $cond['attribute_name'] && 'is_on_or_before' === $cond['operator_label'] && $day > $cond['comparison_value'] ) {
						$ok = false;
					}
					if ( 'status' === $cond['attribute_name'] && $order->status !== $cond['comparison_value'] ) {
						$ok = false;
					}
				}
				if ( $ok ) {
					$matches[] = $order;
				}
			}

			return (object) array(
				'data'       => array_slice( $matches, ( $page - 1 ) * $per_page, $per_page ),
				'pagination' => (object) array(
					'count' => count( $matches ),
					'limit' => $per_page,
					'page'  => $page,
				),
			);
		}

		/**
		 * Mimic Order::where( ids )->paginate().
		 *
		 * @param string[] $ids Ids.
		 * @return object|\WP_Error
		 */
		protected function run_by_ids( array $ids ) {
			$this->id_calls[] = $ids;
			if ( $this->error ) {
				return $this->error;
			}
			$out = array();
			foreach ( $this->orders as $order ) {
				if ( in_array( $order->id, $ids, true ) ) {
					$out[] = $order;
				}
			}

			return (object) array( 'data' => $out );
		}
	}

	/**
	 * SureCart sales tests.
	 */
	class SurecartSalesTest extends TestCase {

		const START = '2026-09-21';
		const END   = '2026-09-27';

		/**
		 * Reset shared state.
		 */
		protected function setUp(): void {
			parent::setUp();
			global $mock_options;
			$GLOBALS['mock_transients'] = array();
			$mock_options               = array();
			unset( $GLOBALS['a0_consent'], $_COOKIE[ Source_Capture::COOKIE ] );
			Abilities_Registrar::reset();
		}

		/**
		 * Restore shared state.
		 */
		protected function tearDown(): void {
			$GLOBALS['mock_transients'] = array();
			unset( $GLOBALS['a0_consent'], $_COOKIE[ Source_Capture::COOKIE ] );
			Abilities_Registrar::reset();
			parent::tearDown();
		}

		/**
		 * An order with its expanded checkout, including personal fields that must never be returned.
		 *
		 * @param string $id       Order id.
		 * @param int    $net      Net paid amount in minor units.
		 * @param string $date     UTC datetime.
		 * @param array  $metadata Checkout metadata.
		 * @param string $currency Lowercase currency.
		 * @param array  $extra    Order overrides.
		 * @return object
		 */
		private function order( string $id, int $net, string $date = '2026-09-23 10:00:00', array $metadata = array(), string $currency = 'usd', array $extra = array() ): object {
			$checkout = (object) array(
				'id'               => 'chk-' . $id,
				'currency'         => $currency,
				'paid_amount'      => $net,
				'refunded_amount'  => 0,
				'net_paid_amount'  => $net,
				'metadata'         => (object) $metadata,
				'email'            => 'bob@example.com',
				'name'             => 'Bob Buyer',
				'ip_address'       => '203.0.113.9',
				'shipping_address' => (object) array( 'line_1' => '1 Secret Street' ),
			);

			return (object) array_merge(
				array(
					'id'         => $id,
					'status'     => 'paid',
					'live_mode'  => true,
					'order_type' => 'checkout',
					'created_at' => (int) strtotime( $date . ' UTC' ),
					'checkout'   => $checkout,
				),
				$extra
			);
		}

		/**
		 * Attribution metadata as the recorder writes it.
		 *
		 * @param string $type     Source type.
		 * @param string $source   Source.
		 * @param string $medium   Medium.
		 * @param string $campaign Campaign.
		 * @param string $landing  Landing path.
		 * @return array
		 */
		private function attr( string $type, string $source = '', string $medium = '', string $campaign = '', string $landing = '' ): array {
			return array_filter(
				array(
					'specflux_mac_source_type'  => $type,
					'specflux_mac_source'       => $source,
					'specflux_mac_medium'       => $medium,
					'specflux_mac_campaign'     => $campaign,
					'specflux_mac_landing_page' => $landing,
				),
				'strlen'
			);
		}

		/**
		 * Fresh double.
		 *
		 * @param array $orders Orders.
		 * @return Surecart_Reader_Double
		 */
		private function reader( array $orders = array() ): Surecart_Reader_Double {
			$reader         = new Surecart_Reader_Double();
			$reader->orders = $orders;

			return $reader;
		}

		/**
		 * SureCart missing: unavailable, no platform, no ability, reads refuse.
		 */
		public function test_surecart_missing(): void {
			$this->assertFalse( Surecart_Sales_Reader::is_available() );

			$reader         = $this->reader();
			$reader->active = false;
			$this->assertSame( array(), ( new Surecart_Platform( $reader ) )->register_platform( array() ) );
			$this->assertFalse( ( new Surecart_Platform( $reader ) )->test_connection()['success'] );

			( new Woo_Abilities( null, null, null, null, $reader ) )->register();
			$this->assertSame( array(), Abilities_Registrar::get_registered_tools() );

			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'SureCart 4.11 or newer is not active' );
			$reader->get_sales_by_source( self::START, self::END );
		}

		/**
		 * Active but no API token: a clear message, no API call.
		 */
		public function test_no_token(): void {
			$reader        = $this->reader( array( $this->order( 'o1', 1000 ) ) );
			$reader->token = false;

			$test = ( new Surecart_Platform( $reader ) )->test_connection();
			$this->assertFalse( $test['success'] );
			$this->assertStringContainsString( 'not connected', $test['message'] );
			$this->assertSame( array(), ( new Surecart_Platform( $reader ) )->register_platform( array() ), 'Keyless platforms always show as connected, so an unconnected store is not listed.' );

			try {
				$reader->get_sales_by_source( self::START, self::END );
				$this->fail( 'Expected an exception.' );
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( 'not connected to a SureCart account', $e->getMessage() );
			}
			$this->assertSame( array(), $reader->calls );

			$tool = ( new Woo_Abilities( null, null, null, null, $reader ) )->execute_get_sales_by_source( array( 'start_date' => self::START, 'end_date' => self::END ) );
			$this->assertTrue( $tool['isError'] );
		}

		/**
		 * Platform and read-only ability are registered when SureCart is present; the label says Beta.
		 */
		public function test_platform_and_ability(): void {
			$reader    = $this->reader();
			$platforms = ( new Surecart_Platform( $reader ) )->register_platform( array() );
			$this->assertArrayHasKey( 'surecart', $platforms );
			$this->assertStringContainsString( 'Beta', $platforms['surecart']['label'] );
			$this->assertStringContainsString( 'Beta', $platforms['surecart']['prompt_hint'] );
			$this->assertSame( 'none', $platforms['surecart']['auth'] );

			$this->assertTrue( ( new Surecart_Platform( $reader ) )->test_connection()['success'] );

			( new Woo_Abilities( null, null, null, null, $reader ) )->register();
			$tools = Abilities_Registrar::get_registered_tools();
			$this->assertArrayHasKey( 'marketing-analytics/get-sales-by-source', $tools );
			$this->assertArrayNotHasKey( 'marketing-analytics/get-store-funnel', $tools );
			$this->assertTrue( $tools['marketing-analytics/get-sales-by-source']['meta']['annotations']['readonly'] );
			$this->assertContains( 'surecart', $tools['marketing-analytics/get-sales-by-source']['input_schema']['properties']['store']['enum'] );
		}

		/**
		 * The connection test makes one real request and reports a failure.
		 */
		public function test_connection_test_reports_api_failure(): void {
			$reader        = $this->reader();
			$reader->error = new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );

			$test = ( new Surecart_Platform( $reader ) )->test_connection();

			$this->assertFalse( $test['success'] );
			$this->assertStringContainsString( 'timed out', $test['message'] );
			$this->assertCount( 1, $reader->calls );
			$this->assertSame( 1, $reader->calls[0][2] );

			$reader->error = null;
			$this->assertTrue( ( new Surecart_Platform( $reader ) )->test_connection()['success'] );
		}

		/**
		 * API errors surface as a short message and are not retried straight away.
		 */
		public function test_api_error_is_reported_and_remembered(): void {
			$reader        = $this->reader( array( $this->order( 'o1', 1000 ) ) );
			$reader->error = new \WP_Error( 'http_request_failed', '<b>cURL error 28</b>: Operation timed out' );

			try {
				$reader->get_sales_by_source( self::START, self::END );
				$this->fail( 'Expected an exception.' );
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( 'SureCart did not return orders', $e->getMessage() );
				$this->assertStringNotContainsString( '<b>', $e->getMessage() );
			}
			$this->assertCount( 1, $reader->calls );

			// Within the failure window the API is not called again.
			$reader->error = null;
			try {
				$reader->get_sales_by_source( self::START, self::END );
				$this->fail( 'Expected an exception.' );
			} catch ( \RuntimeException $e ) {
				$this->assertStringContainsString( 'SureCart did not return orders', $e->getMessage() );
			}
			$this->assertCount( 1, $reader->calls );

			// The connection test bypasses the window and clears it on success.
			$this->assertTrue( ( new Surecart_Platform( $reader ) )->test_connection()['success'] );
			$this->assertSame( 1, $reader->get_sales_by_source( self::START, self::END )['total_orders'] );
		}

		/**
		 * SureCart's own error codes map to plain-language messages.
		 */
		public function test_token_error_codes(): void {
			foreach ( array(
				'missing_token' => 'not connected',
				'invalid_token' => 'rejected the API token',
			) as $code => $expected ) {
				$GLOBALS['mock_transients'] = array();
				$reader                     = $this->reader();
				$reader->error              = new \WP_Error( $code, 'x' );
				try {
					$reader->get_sales_by_source( self::START, self::END );
					$this->fail( 'Expected an exception.' );
				} catch ( \RuntimeException $e ) {
					$this->assertStringContainsString( $expected, $e->getMessage() );
				}
			}
		}

		/**
		 * The date rule tree: created_at on or after / before, padded a day, paid only, 100 per page.
		 */
		public function test_rule_tree_and_page_size(): void {
			$reader = $this->reader();
			$reader->get_sales_by_source( self::START, self::END );

			list( $rules, $page, $per_page ) = $reader->calls[0];

			$this->assertSame( 1, $page );
			$this->assertSame( 100, $per_page );
			$this->assertSame( 'group', $rules['type'] );
			$this->assertSame( 'and', $rules['combinator'] );
			$by_op = array();
			foreach ( $rules['conditions'] as $cond ) {
				$by_op[ $cond['attribute_name'] . ':' . $cond['operator_label'] ] = $cond['comparison_value'];
			}
			// Previous period starts 2026-09-14; padded a day either side of the whole range.
			$this->assertSame( '2026-09-13', $by_op['created_at:is_on_or_after'] );
			$this->assertSame( '2026-09-28', $by_op['created_at:is_on_or_before'] );
			$this->assertSame( 'paid', $by_op['status:is'] );
		}

		/**
		 * Empty period: zero totals, no rows, no invented currency.
		 */
		public function test_empty_period(): void {
			$result = $this->reader()->get_sales_by_source( self::START, self::END );

			$this->assertSame( 'surecart', $result['store'] );
			$this->assertSame( 0, $result['total_orders'] );
			$this->assertSame( array(), $result['rows'] );
			$this->assertSame( array(), $result['currencies'] );
			$this->assertFalse( $result['truncated'] );
		}

		/**
		 * Channels, untracked orders and campaign grouping.
		 */
		public function test_channels_and_untracked(): void {
			$reader = $this->reader(
				array(
					$this->order( 'o1', 10000, '2026-09-23 10:00:00', $this->attr( 'utm', 'google', 'cpc', 'spring', '/pricing/' ) ),
					$this->order( 'o2', 5000, '2026-09-24 10:00:00' ),
					$this->order( 'o3', 2500, '2026-09-25 10:00:00', array( 'wp_user_role' => 'x' ) ),
				)
			);

			$result = $reader->get_sales_by_source( self::START, self::END );
			$labels = array_column( $result['rows'], 'revenue', 'label' );

			$this->assertSame( 100.0, $labels['Paid Search'] );
			$this->assertSame( 75.0, $labels['Not tracked'] );
			$this->assertSame( 3, $result['total_orders'] );
			$this->assertSame( 175.0, $result['total_revenue'] );
			$this->assertSame( 1, $result['tracked_orders'] );
			$this->assertStringContainsString( 'Not tracked', $result['note'] );
			$this->assertStringContainsString( 'Beta', $result['note'] );

			$campaign = $reader->get_sales_by_source( self::START, self::END, 'campaign' );
			$this->assertSame( 'spring', $campaign['rows'][0]['label'] );
			$this->assertSame( 'google', $campaign['rows'][0]['source'] );

			$landing = $reader->get_sales_by_source( self::START, self::END, 'landing_page' );
			$this->assertSame( '/pricing/', $landing['rows'][0]['label'] );
		}

		/**
		 * Previous-period comparison, using orders from both periods in one read.
		 */
		public function test_previous_period_in_one_read(): void {
			$reader = $this->reader(
				array(
					$this->order( 'o1', 15000, '2026-09-23 10:00:00', $this->attr( 'typein' ) ),
					$this->order( 'o2', 10000, '2026-09-16 10:00:00', $this->attr( 'typein' ) ),
				)
			);

			$result = $reader->get_sales_by_source( self::START, self::END );
			$row    = $result['rows'][0];

			$this->assertSame( 150.0, $row['revenue'] );
			$this->assertSame( 100.0, $row['previous_revenue'] );
			$this->assertSame( 50.0, $row['revenue_change'] );
			$this->assertSame( 1, $result['total_orders'] );
			$this->assertCount( 1, $reader->calls, 'Both periods come from a single page read.' );

			$none = $reader->get_sales_by_source( self::START, self::END, 'channel', 20, false );
			$this->assertSame( 0.0, $none['rows'][0]['previous_revenue'] );
		}

		/**
		 * Orders inside the one-day padding but outside the period are not counted.
		 */
		public function test_padding_days_are_clipped(): void {
			$reader = $this->reader(
				array(
					$this->order( 'edge-before', 9900, '2026-09-13 23:59:59' ),
					$this->order( 'edge-after', 9900, '2026-09-28 00:00:01' ),
					$this->order( 'in', 1000, '2026-09-27 23:59:59' ),
				)
			);

			$result = $reader->get_sales_by_source( self::START, self::END );

			$this->assertSame( 1, $result['total_orders'] );
			$this->assertSame( 10.0, $result['total_revenue'] );
			$this->assertSame( 0, array_sum( array_column( $result['rows'], 'previous_orders' ) ) );
		}

		/**
		 * Refunds come off the order (net_paid_amount, or paid minus refunded); test mode and unpaid are skipped.
		 */
		public function test_refunds_test_mode_and_unpaid(): void {
			$partial                                   = $this->order( 'o1', 10000, '2026-09-23 10:00:00', $this->attr( 'typein' ) );
			$partial->checkout->net_paid_amount        = 7000;
			$partial->checkout->refunded_amount        = 3000;
			$fallback                                  = $this->order( 'o2', 4000, '2026-09-23 11:00:00', $this->attr( 'typein' ) );
			unset( $fallback->checkout->net_paid_amount );
			$fallback->checkout->refunded_amount       = 1000;
			$full                                      = $this->order( 'o3', 5000, '2026-09-23 12:00:00', $this->attr( 'typein' ) );
			$full->checkout->net_paid_amount           = 0;
			$full->checkout->refunded_amount           = 5000;

			$reader = $this->reader(
				array(
					$partial,
					$fallback,
					$full,
					$this->order( 'test', 99900, '2026-09-23 10:00:00', array(), 'usd', array( 'live_mode' => false ) ),
					$this->order( 'draft', 88800, '2026-09-23 10:00:00', array(), 'usd', array( 'status' => 'draft' ) ),
				)
			);

			$result = $reader->get_sales_by_source( self::START, self::END );

			$this->assertSame( 3, $result['total_orders'] );
			$this->assertSame( 100.0, $result['total_revenue'] ); // 70 + 30 + 0.
		}

		/**
		 * Currencies are never summed; zero-decimal currencies are not divided by 100.
		 */
		public function test_multi_currency_and_zero_decimal(): void {
			$reader = $this->reader(
				array(
					$this->order( 'o1', 10000, '2026-09-23 10:00:00', $this->attr( 'typein' ), 'usd' ),
					$this->order( 'o2', 5000, '2026-09-23 10:00:00', $this->attr( 'typein' ), 'usd' ),
					$this->order( 'o3', 8000, '2026-09-23 10:00:00', $this->attr( 'typein' ), 'eur' ),
					$this->order( 'o4', 120000, '2026-09-23 10:00:00', $this->attr( 'typein' ), 'jpy' ),
				)
			);

			$result = $reader->get_sales_by_source( self::START, self::END );
			$by_cur = array_column( $result['currencies'], 'total_revenue', 'currency' );

			$this->assertCount( 3, $result['currencies'] );
			$this->assertSame( 150.0, $by_cur['USD'] );
			$this->assertSame( 80.0, $by_cur['EUR'] );
			$this->assertSame( 120000.0, $by_cur['JPY'] );
			$this->assertSame( 'JPY', $result['currency'], 'Top-level figures follow the currency with most revenue.' );
			$this->assertStringContainsString( 'never added together', $result['note'] );
		}

		/**
		 * Minor-unit conversion matches SureCart's own rule.
		 */
		public function test_to_major(): void {
			$this->assertSame( 12.34, Surecart_Sales_Reader::to_major( 1234, 'usd' ) );
			$this->assertSame( 1234.0, Surecart_Sales_Reader::to_major( 1234, 'JPY' ) );
			$this->assertSame( 12.34, Surecart_Sales_Reader::to_major( 1234, 'bhd' ), 'SureCart treats every non-listed currency as two-decimal.' );
		}

		/**
		 * Pagination beyond one page reads every page.
		 */
		public function test_pagination_beyond_one_page(): void {
			$orders = array();
			for ( $i = 1; $i <= 250; $i++ ) {
				$orders[] = $this->order( 'o' . $i, 100, '2026-09-23 10:00:00', $this->attr( 'typein' ) );
			}
			$reader = $this->reader( $orders );

			$result = $reader->get_sales_by_source( self::START, self::END );

			$this->assertSame( 250, $result['total_orders'] );
			$this->assertSame( 250.0, $result['total_revenue'] );
			$this->assertCount( 3, $reader->calls );
			$this->assertSame( array( 1, 2, 3 ), array_column( $reader->calls, 1 ) );
			$this->assertFalse( $result['truncated'] );
		}

		/**
		 * A read that runs too long stops and says totals are incomplete.
		 */
		public function test_time_budget_truncates(): void {
			$orders = array();
			for ( $i = 1; $i <= 250; $i++ ) {
				$orders[] = $this->order( 'o' . $i, 100, '2026-09-23 10:00:00', $this->attr( 'typein' ) );
			}
			$reader               = $this->reader( $orders );
			$reader->page_seconds = Surecart_Sales_Reader::TIME_BUDGET + 1;

			$result = $reader->get_sales_by_source( self::START, self::END );

			$this->assertTrue( $result['truncated'] );
			$this->assertSame( 100, $result['total_orders'] );
			$this->assertCount( 1, $reader->calls );
			$this->assertStringContainsString( 'incomplete', $result['note'] );
		}

		/**
		 * Renewal orders are reported apart and never counted as visit-driven sales.
		 */
		public function test_renewals_reported_separately(): void {
			$reader = $this->reader(
				array(
					$this->order( 'o1', 10000, '2026-09-23 10:00:00', $this->attr( 'typein' ) ),
					$this->order( 'r1', 2900, '2026-09-24 10:00:00', array(), 'usd', array( 'order_type' => 'subscription' ) ),
					$this->order( 'r2', 2900, '2026-09-25 10:00:00', array(), 'usd', array( 'order_type' => 'subscription' ) ),
				)
			);

			$result = $reader->get_sales_by_source( self::START, self::END );

			$this->assertSame( 1, $result['total_orders'] );
			$this->assertSame( 100.0, $result['total_revenue'] );
			$this->assertSame( 2, $result['renewal_orders'] );
			$this->assertSame( 58.0, $result['renewal_revenue'] );
			$this->assertSame( 1, $result['tracked_orders'], 'Renewals do not drag attribution coverage down.' );
		}

		/**
		 * Orders whose checkout was not returned, or has no currency, are counted as skipped, never guessed.
		 */
		public function test_unreadable_orders_are_skipped_honestly(): void {
			$bare           = $this->order( 'o2', 500 );
			$bare->checkout = 'chk-o2';
			$no_currency    = $this->order( 'o3', 500, '2026-09-23 10:00:00', array(), '' );
			$reader         = $this->reader( array( $this->order( 'o1', 1000, '2026-09-23 10:00:00', $this->attr( 'typein' ) ), $bare, $no_currency ) );

			$result = $reader->get_sales_by_source( self::START, self::END );

			$this->assertSame( 1, $result['total_orders'] );
			$this->assertSame( 2, $result['skipped_orders'] );
			$this->assertStringContainsString( '2 orders were returned by SureCart without usable amounts', $result['note'] );
		}

		/**
		 * Results are cached, so a second identical call makes no API request.
		 */
		public function test_results_are_cached(): void {
			$reader = $this->reader( array( $this->order( 'o1', 1000 ) ) );

			$first  = $reader->get_sales_by_source( self::START, self::END );
			$second = $reader->get_sales_by_source( self::START, self::END );

			$this->assertSame( $first, $second );
			$this->assertCount( 1, $reader->calls );
		}

		/**
		 * Nothing personal is ever returned.
		 */
		public function test_no_personal_data_returned(): void {
			$reader = $this->reader(
				array(
					$this->order( 'secret-order-id-1', 10000, '2026-09-23 10:00:00', $this->attr( 'utm', 'google', 'cpc', 'spring', '/p/' ) ),
					$this->order( 'secret-order-id-2', 5000 ),
				)
			);

			foreach ( Surecart_Sales_Reader::GROUPS as $group ) {
				$json = wp_json_encode( $reader->get_sales_by_source( self::START, self::END, $group ) );
				foreach ( array( 'bob@example.com', '203.0.113.9', 'Bob Buyer', '1 Secret Street', 'secret-order-id', 'chk-' ) as $needle ) {
					$this->assertStringNotContainsString( $needle, $json );
				}
			}
		}

		/**
		 * Attribution is read from flat checkout metadata only, and only valid source types count.
		 */
		public function test_attribution_from_metadata(): void {
			$reader = $this->reader();

			$this->assertSame( array(), $reader->attribution_from_metadata( null ) );
			$this->assertSame( array(), $reader->attribution_from_metadata( (object) array( 'specflux_mac_source_type' => 'bogus' ) ) );
			$this->assertSame(
				array(
					'source_type'  => 'utm',
					'source'       => 'google',
					'medium'       => 'cpc',
					'campaign'     => '',
					'landing_page' => '/x/',
				),
				$reader->attribution_from_metadata( (object) $this->attr( 'utm', 'google', 'cpc', '', '/x/' ) )
			);
		}

		/**
		 * Order ids resolve to attribution, other fields are not exposed.
		 */
		public function test_attribution_for_orders(): void {
			$reader = $this->reader(
				array(
					$this->order( 'a', 1000, '2026-09-23 10:00:00', $this->attr( 'organic', 'google', 'organic' ) ),
					$this->order( 'b', 1000 ),
				)
			);

			$map = $reader->attribution_for_orders( array( 'a', 'b', 'missing' ) );

			$this->assertSame( array( 'a' ), array_keys( $map ) );
			$this->assertSame( 'google', $map['a']['source'] );
			$this->assertCount( 1, $reader->id_calls );

			$reader->error = new \WP_Error( 'http_request_failed', 'down' );
			$this->expectException( \RuntimeException::class );
			$reader->attribution_for_orders( array( 'a' ) );
		}

		/**
		 * Ability answers from SureCart when it is the only store, or when asked for.
		 */
		public function test_ability_store_selection(): void {
			$sc  = $this->reader( array( $this->order( 'o1', 12300, '2026-09-23 10:00:00', $this->attr( 'typein' ) ) ) );
			$woo = new class() extends Woo_Sales_Reader {
				/**
				 * Active flag.
				 *
				 * @var bool
				 */
				public static $on = false;

				/**
				 * WooCommerce availability.
				 *
				 * @return bool
				 */
				public function available(): bool {
					return self::$on;
				}

				/**
				 * Marker result.
				 *
				 * @param string $start_date Start.
				 * @param string $end_date   End.
				 * @param string $group_by   Group.
				 * @param int    $limit      Limit.
				 * @param bool   $compare    Compare.
				 * @return array
				 */
				public function get_sales_by_source( string $start_date, string $end_date, string $group_by = 'channel', int $limit = 20, bool $compare = true ): array {
					return array( 'from' => 'woo' );
				}
			};

			$args = array( 'start_date' => self::START, 'end_date' => self::END );

			$only = ( new Woo_Abilities( $woo, null, null, null, $sc ) )->execute_get_sales_by_source( $args );
			$this->assertSame( 'surecart', json_decode( $only['content'][0]['text'], true )['store'] );

			$woo::$on = true;
			$both     = ( new Woo_Abilities( $woo, null, null, null, $sc ) )->execute_get_sales_by_source( $args );
			$this->assertSame( 'woo', json_decode( $both['content'][0]['text'], true )['from'] );

			$picked = ( new Woo_Abilities( $woo, null, null, null, $sc ) )->execute_get_sales_by_source( array_merge( $args, array( 'store' => 'surecart' ) ) );
			$this->assertEquals( 123.0, json_decode( $picked['content'][0]['text'], true )['total_revenue'] );
			$woo::$on = false;
		}

		/**
		 * Weekly summary and widget use SureCart only when WooCommerce and EDD are absent.
		 */
		public function test_weekly_sales_row_uses_surecart_last(): void {
			$sc      = $this->reader(
				array(
					$this->order( 'o1', 30000, '2026-09-23 10:00:00', $this->attr( 'organic', 'google', 'organic' ) ),
					$this->order( 'o2', 10000, '2026-09-16 10:00:00', $this->attr( 'typein' ) ),
				)
			);
			$absent  = new class() extends Woo_Sales_Reader {
				/**
				 * Absent.
				 *
				 * @return bool
				 */
				public function available(): bool {
					return false;
				}
			};
			$no_edd  = new class() extends \Specflux_Marketing_Analytics\Commerce\Edd_Sales_Reader {
				/**
				 * Absent.
				 *
				 * @return bool
				 */
				public function available(): bool {
					return false;
				}
			};
			$summary = new Weekly_Summary( array(), array(), null, $absent, $no_edd, null, $sc );
			$range   = array(
				'current'  => array( self::START, self::END ),
				'previous' => array( '2026-09-14', '2026-09-20' ),
			);

			$sales = $summary->collect_sales( $range );

			$this->assertSame( 'USD', $sales['currency'] );
			$this->assertSame( 300.0, $sales['revenue'] );
			$this->assertSame( 200.0, $sales['change'] );
			$this->assertSame( 'Organic Search', $sales['channels'][0]['label'] );

			$sc->active = false;
			$this->assertNull( ( new Weekly_Summary( array(), array(), null, $absent, $no_edd, null, $sc ) )->collect_sales( $range ) );
		}

		/**
		 * Cookie for the capture tests.
		 */
		private function set_cookie(): void {
			$_COOKIE[ Source_Capture::COOKIE ] = wp_json_encode(
				array(
					'source_type'  => 'utm',
					'source'       => 'newsletter',
					'medium'       => 'email',
					'campaign'     => 'launch',
					'landing_page' => '/pricing/?x=1',
				)
			);
		}

		/**
		 * Creating a checkout through SureCart's REST route gets the source written on its metadata.
		 */
		public function test_checkout_create_gets_attribution_metadata(): void {
			$this->set_cookie();
			$request = new \WP_REST_Request( 'POST', '/surecart/v1/checkouts' );
			$request->set_param( 'metadata', array( 'wp_user_role' => null ) );
			$model = new \stdClass();

			$returned = ( new Attribution_Hooks() )->on_surecart_request( $model, $request );

			$this->assertSame( $model, $returned );
			$meta = $request->get_param( 'metadata' );
			$this->assertSame( 'utm', $meta['specflux_mac_source_type'] );
			$this->assertSame( 'newsletter', $meta['specflux_mac_source'] );
			$this->assertSame( 'email', $meta['specflux_mac_medium'] );
			$this->assertSame( 'launch', $meta['specflux_mac_campaign'] );
			$this->assertSame( '/pricing/', $meta['specflux_mac_landing_page'] );
			$this->assertArrayHasKey( 'wp_user_role', $meta, 'Existing metadata is kept.' );

			// What is written is what the reader recovers.
			$this->assertSame( 'newsletter', ( new Surecart_Sales_Reader() )->attribution_from_metadata( $meta )['source'] );
		}

		/**
		 * Updates to a checkout and draft checkouts are covered; other routes and methods are not.
		 */
		public function test_attribution_only_on_checkout_create_and_update(): void {
			$this->set_cookie();
			$hooks = new Attribution_Hooks();

			foreach ( array(
				array( 'PATCH', '/surecart/v1/checkouts/abc-123', true ),
				array( 'POST', '/surecart/v1/draft-checkouts', true ),
				array( 'GET', '/surecart/v1/checkouts', false ),
				array( 'POST', '/surecart/v1/checkouts/abc-123/finalize', false ),
				array( 'POST', '/surecart/v1/checkouts/abc-123/confirm', false ),
				array( 'POST', '/surecart/v1/orders', false ),
				array( 'POST', '/other/v1/checkouts', false ),
			) as $case ) {
				$request = new \WP_REST_Request( $case[0], $case[1] );
				$hooks->on_surecart_request( new \stdClass(), $request );
				$this->assertSame( $case[2], null !== $request->get_param( 'metadata' ), $case[0] . ' ' . $case[1] );
			}
		}

		/**
		 * Consent denied, capture off, no cookie: nothing is written. Existing keys are never overwritten.
		 */
		public function test_attribution_respects_consent_and_existing_keys(): void {
			global $mock_options;
			$hooks = new Attribution_Hooks();

			$request = new \WP_REST_Request( 'POST', '/surecart/v1/checkouts' );
			$hooks->on_surecart_request( new \stdClass(), $request );
			$this->assertNull( $request->get_param( 'metadata' ), 'No cookie.' );

			$this->set_cookie();
			$GLOBALS['a0_consent'] = false;
			$request               = new \WP_REST_Request( 'POST', '/surecart/v1/checkouts' );
			$hooks->on_surecart_request( new \stdClass(), $request );
			$this->assertNull( $request->get_param( 'metadata' ), 'Consent denied.' );
			unset( $GLOBALS['a0_consent'] );

			$mock_options[ Source_Capture::OPTION_ENABLED ] = 0;
			$request                                        = new \WP_REST_Request( 'POST', '/surecart/v1/checkouts' );
			$hooks->on_surecart_request( new \stdClass(), $request );
			$this->assertNull( $request->get_param( 'metadata' ), 'Capture switched off.' );
			$mock_options[ Source_Capture::OPTION_ENABLED ] = 1;

			$request = new \WP_REST_Request( 'POST', '/surecart/v1/checkouts' );
			$request->set_param( 'metadata', array( 'specflux_mac_source' => 'first-touch' ) );
			$hooks->on_surecart_request( new \stdClass(), $request );
			$this->assertSame( 'first-touch', $request->get_param( 'metadata' )['specflux_mac_source'] );
		}

		/**
		 * A broken request object or a non-request never reaches the checkout.
		 */
		public function test_attribution_never_breaks_checkout(): void {
			$this->set_cookie();
			$hooks = new Attribution_Hooks();
			$model = new \stdClass();

			$this->assertSame( $model, $hooks->on_surecart_request( $model, null ) );
			$this->assertSame( $model, $hooks->on_surecart_request( $model, new \stdClass() ) );

			$throwing = new class( 'POST', '/surecart/v1/checkouts' ) extends \WP_REST_Request {
				/**
				 * Always fails.
				 *
				 * @param string $key   Key.
				 * @param mixed  $value Value.
				 * @throws \RuntimeException Always.
				 */
				public function set_param( $key, $value ) {
					throw new \RuntimeException( 'boom' );
				}
			};
			$this->assertSame( $model, $hooks->on_surecart_request( $model, $throwing ) );
		}
	}
}
