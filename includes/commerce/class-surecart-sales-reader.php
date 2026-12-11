<?php
/**
 * SureCart sales reader
 *
 * Answers "where did my sales come from?" for a SureCart store. SureCart keeps
 * orders in its own cloud, not in the WordPress database, so this reads them
 * through SureCart's own PHP models (SureCart\Models\Order) in-process, using
 * the API token SureCart already stores for this site. Nothing is configured
 * here and no key is asked for.
 *
 * Verified against SureCart 4.14.1 source and the SureCart OpenAPI reference
 * (see .scratch/integrations-roadmap/research/verify-c7.md): orders are listed
 * by date through the filter endpoint (`created_at`, operators `is_on_or_after`
 * and `is_on_or_before`), 100 per page at most; money fields are integers in the
 * currency's minor unit; refunds appear as `refunded_amount` on the checkout.
 * NOT verified against a live account: the real API answers (needs a SureCart
 * test-mode store), so the feature is labelled Beta.
 *
 * Aggregates only: customer names, emails, addresses, IPs and order IDs are
 * never read into the result.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Commerce;

use Specflux_Marketing_Analytics\Attribution\Source_Capture;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Groups paid SureCart orders by traffic source.
 */
class Surecart_Sales_Reader {

	const GROUPS = array( 'channel', 'source', 'source_medium', 'campaign', 'source_campaign', 'landing_page' );

	/**
	 * Checkout metadata keys the attribution recorder writes (flat strings, so
	 * no JSON length assumption is made about SureCart's metadata).
	 */
	const META_KEYS = array(
		'source_type'  => 'specflux_mac_source_type',
		'source'       => 'specflux_mac_source',
		'medium'       => 'specflux_mac_medium',
		'campaign'     => 'specflux_mac_campaign',
		'landing_page' => 'specflux_mac_landing_page',
	);

	/**
	 * Zero-decimal currencies: amounts are already whole units. This is the list
	 * SureCart itself uses (app/src/Support/Currency.php, getZeroDecicalCurrencies);
	 * every other currency is divided by 100, exactly as SureCart displays it.
	 */
	const ZERO_DECIMAL = array( 'BIF', 'BYR', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XAG', 'XAU', 'XBA', 'XBB', 'XBC', 'XBD', 'XDR', 'XOF', 'XPD', 'XPF', 'XPT', 'XTS' );

	const PAGE_SIZE   = 100;
	const MAX_PAGES   = 50;
	const TIME_BUDGET = 40;
	const CACHE_TTL   = 900;
	const ERROR_TTL   = 300;
	const ID_CHUNK    = 100;

	/**
	 * Transient holding the last failure, so a broken connection is not retried on every call.
	 */
	const ERROR_TRANSIENT = 'specflux_mac_surecart_error';

	/**
	 * Channel mapper.
	 *
	 * @var Woo_Sales_Reader
	 */
	private $channels;

	/**
	 * Constructor.
	 *
	 * @param Woo_Sales_Reader|null $channels Optional channel mapper.
	 */
	public function __construct( $channels = null ) {
		$this->channels = $channels ? $channels : new Woo_Sales_Reader();
	}

	/**
	 * Whether SureCart's order model can be filtered by date (SureCart 4.11 or newer).
	 *
	 * @return bool
	 */
	public static function is_available(): bool {
		return class_exists( '\SureCart\Models\Order' ) && method_exists( '\SureCart\Models\Order', 'filter' );
	}

	/**
	 * Instance wrapper around is_available() so callers and tests can override it.
	 *
	 * @return bool
	 */
	public function available(): bool {
		return self::is_available();
	}

	/**
	 * Whether SureCart holds an API token for this site (it is connected to a SureCart account).
	 *
	 * The token itself is never read into a variable that leaves this method.
	 *
	 * @return bool
	 */
	public function connected(): bool {
		if ( ! class_exists( '\SureCart\Models\ApiToken' ) ) {
			return false;
		}
		try {
			return '' !== (string) \SureCart\Models\ApiToken::get();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Confirm SureCart answers: one tiny order list request.
	 *
	 * @return void
	 * @throws \RuntimeException When SureCart is missing, not connected or does not answer.
	 */
	public function ping(): void {
		$this->guard( false );
		$this->fetch_page(
			array(
				'type'             => 'condition',
				'attribute_name'   => 'status',
				'operator_label'   => 'is',
				'comparison_value' => 'paid',
			),
			1,
			1
		);
		delete_transient( self::ERROR_TRANSIENT );
	}

	/**
	 * Paid orders grouped by traffic source, per currency, with the previous period.
	 *
	 * @param string $start_date Y-m-d, inclusive.
	 * @param string $end_date   Y-m-d, inclusive.
	 * @param string $group_by   One of GROUPS.
	 * @param int    $limit      Most rows returned per currency.
	 * @param bool   $compare    Also read the previous period of the same length.
	 * @return array
	 * @throws \RuntimeException When SureCart is missing, not connected or does not answer.
	 */
	public function get_sales_by_source( string $start_date, string $end_date, string $group_by = 'channel', int $limit = 20, bool $compare = true ): array {
		$group_by = in_array( $group_by, self::GROUPS, true ) ? $group_by : 'channel';
		$limit    = max( 1, min( 100, $limit ) );

		$this->guard();

		$cache_key = 'specflux_mac_surecart_sales_' . md5( wp_json_encode( array( $start_date, $end_date, $group_by, $limit, $compare ) ) );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$read = $this->read_periods( $start_date, $end_date, $compare, $group_by );

		$current  = $read['current'];
		$previous = $compare ? $read['previous'] : null;

		$currencies = array();
		foreach ( $current['currencies'] as $code => $bucket ) {
			$prev_bucket  = $previous['currencies'][ $code ] ?? null;
			$currencies[] = $this->build_currency( $code, $bucket, $prev_bucket, $limit, $group_by );
		}
		usort(
			$currencies,
			static function ( $a, $b ) {
				return $b['total_revenue'] <=> $a['total_revenue'];
			}
		);

		$primary = $currencies[0] ?? array(
			'currency'        => $this->default_currency(),
			'total_orders'    => 0,
			'total_revenue'   => 0.0,
			'tracked_orders'  => 0,
			'renewal_orders'  => 0,
			'renewal_revenue' => 0.0,
			'rows'            => array(),
		);

		$result = array_merge(
			array(
				'store'      => 'surecart',
				'start_date' => $start_date,
				'end_date'   => $end_date,
				'group_by'   => $group_by,
			),
			$primary,
			array(
				'currencies'     => $currencies,
				'skipped_orders' => $read['skipped'],
				'truncated'      => $read['truncated'],
				'note'           => $this->build_note( $currencies, $read['truncated'], $read['skipped'] ),
			)
		);

		set_transient( $cache_key, $result, self::CACHE_TTL );

		return $result;
	}

	/**
	 * Attribution recorded on specific orders' checkouts, by order id.
	 *
	 * Used by the Pro add-on to place a subscription's first order. Returns only
	 * the five attribution fields; orders without a recorded source are absent.
	 *
	 * @param string[] $order_ids SureCart order ids.
	 * @return array<string,array> Order id => attribution.
	 * @throws \RuntimeException When SureCart is missing, not connected or does not answer.
	 */
	public function attribution_for_orders( array $order_ids ): array {
		$this->guard();

		$out = array();
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'strval', $order_ids ) ) ) ), self::ID_CHUNK ) as $chunk ) {
			foreach ( $this->fetch_orders_by_ids( $chunk ) as $order ) {
				$checkout = $this->prop( $order, 'checkout' );
				$attr     = is_object( $checkout ) || is_array( $checkout ) ? $this->attribution_from_metadata( $this->prop( $checkout, 'metadata' ) ) : array();
				$id       = (string) $this->prop( $order, 'id', '' );
				if ( '' !== $id && array() !== $attr ) {
					$out[ $id ] = $attr;
				}
			}
		}

		return $out;
	}

	/**
	 * Convert a minor-unit amount to whole currency units, the way SureCart does.
	 *
	 * @param int|float $amount   Minor units.
	 * @param string    $currency ISO code.
	 * @return float
	 */
	public static function to_major( $amount, string $currency ): float {
		$divisor = in_array( strtoupper( $currency ), self::ZERO_DECIMAL, true ) ? 1 : 100;

		return (float) $amount / $divisor;
	}

	/**
	 * Throw unless SureCart is present, connected and not recently failing.
	 *
	 * @param bool $check_recent_failure Whether a failure within the last few minutes blocks the call.
	 * @return void
	 * @throws \RuntimeException With a plain-language reason.
	 */
	private function guard( bool $check_recent_failure = true ): void {
		if ( ! $this->available() ) {
			throw new \RuntimeException( 'SureCart 4.11 or newer is not active on this site.' );
		}
		if ( ! $this->connected() ) {
			throw new \RuntimeException( 'SureCart is active but not connected to a SureCart account, so its orders cannot be read. Connect it under SureCart > Settings.' );
		}
		if ( $check_recent_failure ) {
			$failed = get_transient( self::ERROR_TRANSIENT );
			if ( is_string( $failed ) && '' !== $failed ) {
				throw new \RuntimeException( $failed ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not rendered as HTML.
			}
		}
	}

	/**
	 * Read every order of the period (and the previous one) page by page and group them.
	 *
	 * @param string $start_date Y-m-d.
	 * @param string $end_date   Y-m-d.
	 * @param bool   $compare    Also read the previous period.
	 * @param string $group_by   Grouping.
	 * @return array{current:array,previous:array,truncated:bool,skipped:int}
	 */
	private function read_periods( string $start_date, string $end_date, bool $compare, string $group_by ): array {
		list( $cur_from, $cur_to ) = $this->bounds( $start_date, $end_date );
		$prev_from                 = $cur_from;
		$prev_to                   = $cur_to;
		if ( $compare ) {
			list( $prev_start, $prev_end ) = $this->previous_period( $start_date, $end_date );
			list( $prev_from, $prev_to )   = $this->bounds( $prev_start, $prev_end );
		}
		$from = min( $cur_from, $prev_from );
		$to   = max( $cur_to, $prev_to );

		// The API compares whole dates in a time zone the docs do not state, so ask for a day either side
		// and clip precisely on each order's own timestamp below.
		$rules = array(
			'type'       => 'group',
			'combinator' => 'and',
			'conditions' => array(
				array(
					'type'             => 'condition',
					'attribute_name'   => 'created_at',
					'operator_label'   => 'is_on_or_after',
					'comparison_value' => gmdate( 'Y-m-d', $from - DAY_IN_SECONDS ),
				),
				array(
					'type'             => 'condition',
					'attribute_name'   => 'created_at',
					'operator_label'   => 'is_on_or_before',
					'comparison_value' => gmdate( 'Y-m-d', $to + DAY_IN_SECONDS ),
				),
				array(
					'type'             => 'condition',
					'attribute_name'   => 'status',
					'operator_label'   => 'is',
					'comparison_value' => 'paid',
				),
			),
		);

		$out     = array(
			'current'   => array( 'currencies' => array() ),
			'previous'  => array( 'currencies' => array() ),
			'truncated' => false,
			'skipped'   => 0,
		);
		$page    = 1;
		$started = $this->now();

		do {
			$result = $this->fetch_page( $rules, $page, self::PAGE_SIZE );
			foreach ( $result['rows'] as $order ) {
				$this->fold_order( $out, $order, array( $cur_from, $cur_to ), $compare ? array( $prev_from, $prev_to ) : null, $group_by );
			}

			++$page;
			$more = $result['has_more'];
			if ( $more && ( $page > self::MAX_PAGES || ( $this->now() - $started ) > self::TIME_BUDGET ) ) {
				$out['truncated'] = true;
				break;
			}
		} while ( $more );

		return $out;
	}

	/**
	 * Fold one order into the matching period's per-currency aggregate.
	 *
	 * @param array      $out      Result (by reference).
	 * @param mixed      $order    Order model or object.
	 * @param int[]      $current  Current period bounds (timestamps).
	 * @param int[]|null $previous Previous period bounds, or null.
	 * @param string     $group_by Grouping.
	 * @return void
	 */
	private function fold_order( array &$out, $order, array $current, ?array $previous, string $group_by ): void {
		// Test-mode and unpaid orders never count.
		if ( ! $this->prop( $order, 'live_mode', true ) || 'paid' !== (string) $this->prop( $order, 'status', 'paid' ) ) {
			return;
		}

		$created = $this->prop( $order, 'created_at' );
		if ( ! is_numeric( $created ) ) {
			++$out['skipped'];
			return;
		}
		$created = (int) $created;

		$which = null;
		if ( $created >= $current[0] && $created <= $current[1] ) {
			$which = 'current';
		} elseif ( null !== $previous && $created >= $previous[0] && $created <= $previous[1] ) {
			$which = 'previous';
		}
		if ( null === $which ) {
			return; // Inside the one-day padding but outside both periods.
		}

		$checkout = $this->prop( $order, 'checkout' );
		if ( ! is_object( $checkout ) && ! is_array( $checkout ) ) {
			// SureCart returned no checkout details for this order: its amount is unknown, so it is left out, not guessed.
			++$out['skipped'];
			return;
		}

		$code = strtoupper( trim( (string) $this->prop( $checkout, 'currency', '' ) ) );
		if ( '' === $code ) {
			++$out['skipped']; // No currency: the amount cannot be read honestly.
			return;
		}

		$net = $this->prop( $checkout, 'net_paid_amount' );
		if ( ! is_numeric( $net ) ) {
			$net = max( 0, (int) $this->prop( $checkout, 'paid_amount', 0 ) - (int) $this->prop( $checkout, 'refunded_amount', 0 ) );
		}
		$revenue = max( 0.0, self::to_major( $net, $code ) );

		$bucket = &$out[ $which ]['currencies'];
		if ( ! isset( $bucket[ $code ] ) ) {
			$bucket[ $code ] = array(
				'groups'          => array(),
				'orders'          => 0,
				'revenue'         => 0.0,
				'tracked'         => 0,
				'renewal_orders'  => 0,
				'renewal_revenue' => 0.0,
			);
		}
		$cur = &$bucket[ $code ];

		// Renewal orders are created by SureCart on a schedule, never by a visit, so they cannot carry a source.
		if ( 'subscription' === (string) $this->prop( $order, 'order_type', 'checkout' ) ) {
			$cur['renewal_orders']  += 1;
			$cur['renewal_revenue'] += $revenue;
			unset( $cur, $bucket );
			return;
		}

		$attr    = $this->attribution_from_metadata( $this->prop( $checkout, 'metadata' ) );
		$type    = (string) ( $attr['source_type'] ?? '' );
		$source  = (string) ( $attr['source'] ?? '' );
		$medium  = (string) ( $attr['medium'] ?? '' );
		$channel = $this->channels->channel_for( $type, $source, $medium );
		$tracked = Woo_Sales_Reader::CHANNEL_NOT_TRACKED !== $channel;

		list( $key, $label ) = $this->group_key( $attr, $tracked, $channel, $type, $source, $medium, $group_by );

		if ( ! isset( $cur['groups'][ $key ] ) ) {
			$cur['groups'][ $key ] = array(
				'label'    => $label,
				'orders'   => 0,
				'revenue'  => 0.0,
				'channels' => array(),
				'sources'  => array(),
				'mediums'  => array(),
			);
		}
		$group             = &$cur['groups'][ $key ];
		$group['orders']  += 1;
		$group['revenue'] += $revenue;
		$group['channels'][ $channel ] = ( $group['channels'][ $channel ] ?? 0.0 ) + $revenue;
		$src                           = '' === trim( $source ) ? '(none)' : strtolower( trim( $source ) );
		$mdm                           = '' === trim( $medium ) ? '(none)' : strtolower( trim( $medium ) );
		$group['sources'][ $src ]      = ( $group['sources'][ $src ] ?? 0.0 ) + $revenue;
		$group['mediums'][ $mdm ]      = ( $group['mediums'][ $mdm ] ?? 0.0 ) + $revenue;
		unset( $group );

		$cur['orders']  += 1;
		$cur['revenue'] += $revenue;
		if ( $tracked ) {
			$cur['tracked'] += 1;
		}
		unset( $cur, $bucket );
	}

	/**
	 * Finished rows for one currency.
	 *
	 * @param string     $code        Currency code.
	 * @param array      $bucket      Current aggregate.
	 * @param array|null $prev_bucket Previous aggregate.
	 * @param int        $limit       Row limit.
	 * @param string     $group_by    Grouping.
	 * @return array
	 */
	private function build_currency( string $code, array $bucket, ?array $prev_bucket, int $limit, string $group_by ): array {
		$total = $bucket['revenue'];
		$rows  = array();

		foreach ( $bucket['groups'] as $key => $group ) {
			$prev_orders  = 0;
			$prev_revenue = 0.0;
			if ( null !== $prev_bucket && isset( $prev_bucket['groups'][ $key ] ) ) {
				$prev_orders  = $prev_bucket['groups'][ $key ]['orders'];
				$prev_revenue = round( $prev_bucket['groups'][ $key ]['revenue'], 2 );
			}

			$row = array(
				'key'              => (string) $key,
				'label'            => $group['label'],
				'channel'          => 'channel' === $group_by ? $group['label'] : $this->dominant( $group['channels'] ),
				'orders'           => $group['orders'],
				'revenue'          => round( $group['revenue'], 2 ),
				'share'            => $total > 0 ? round( $group['revenue'] / $total * 100, 1 ) : 0.0,
				'previous_orders'  => $prev_orders,
				'previous_revenue' => $prev_revenue,
				'revenue_change'   => $prev_revenue > 0 ? round( ( $group['revenue'] - $prev_revenue ) / $prev_revenue * 100, 1 ) : null,
			);
			if ( 'campaign' === $group_by || 'source_campaign' === $group_by ) {
				$row['source'] = $this->dominant( $group['sources'] );
				$row['medium'] = $this->dominant( $group['mediums'] );
			}
			$rows[] = $row;
		}

		usort(
			$rows,
			static function ( $a, $b ) {
				return $b['revenue'] <=> $a['revenue'];
			}
		);

		return array(
			'currency'        => $code,
			'total_orders'    => $bucket['orders'],
			'total_revenue'   => round( $total, 2 ),
			'tracked_orders'  => $bucket['tracked'],
			'renewal_orders'  => $bucket['renewal_orders'],
			'renewal_revenue' => round( $bucket['renewal_revenue'], 2 ),
			'rows'            => array_slice( $rows, 0, $limit ),
		);
	}

	/**
	 * Group key and label for one order.
	 *
	 * @param array  $attr     Attribution.
	 * @param bool   $tracked  Whether the order has attribution.
	 * @param string $channel  Channel.
	 * @param string $type     Source type.
	 * @param string $source   Source.
	 * @param string $medium   Medium.
	 * @param string $group_by Grouping.
	 * @return array{0:string,1:string}
	 */
	private function group_key( array $attr, bool $tracked, string $channel, string $type, string $source, string $medium, string $group_by ): array {
		if ( 'channel' === $group_by ) {
			return array( $channel, $channel );
		}

		if ( 'landing_page' === $group_by ) {
			$entry = trim( (string) ( $attr['landing_page'] ?? '' ) );
			if ( '' === $entry ) {
				return array( '(unknown)', 'Unknown' );
			}
			$path = wp_parse_url( $entry, PHP_URL_PATH );
			$path = is_string( $path ) && '' !== $path ? $path : '/';
			return array( $path, $path );
		}

		if ( ! $tracked ) {
			return array( '(not tracked)', 'Not tracked' );
		}

		$src = strtolower( trim( $source ) );
		$mdm = strtolower( trim( $medium ) );
		if ( '' === $src ) {
			$src = 'typein' === strtolower( trim( $type ) ) ? 'direct' : '(none)';
		}
		$campaign = trim( (string) ( $attr['campaign'] ?? '' ) );
		$campaign = '(none)' === $campaign ? '' : $campaign;

		if ( 'campaign' === $group_by ) {
			return '' === $campaign ? array( '(no campaign)', 'No campaign' ) : array( $campaign, $campaign );
		}
		if ( 'source_campaign' === $group_by ) {
			$pair = $src . ' / ' . ( '' === $campaign ? '(no campaign)' : $campaign );
			return array( $pair, $pair );
		}
		if ( 'source' === $group_by ) {
			return array( $src, ucfirst( $src ) );
		}

		$pair = $src . ' / ' . ( '' === $mdm ? '(none)' : $mdm );

		return array( $pair, $pair );
	}

	/**
	 * The attribution this plugin wrote on a checkout's metadata.
	 *
	 * @param mixed $metadata Checkout metadata (object or array).
	 * @return array Attribution with the five keys, or an empty array when none was recorded.
	 */
	public function attribution_from_metadata( $metadata ): array {
		$meta = is_object( $metadata ) ? get_object_vars( $metadata ) : ( is_array( $metadata ) ? $metadata : array() );

		$type = isset( $meta[ self::META_KEYS['source_type'] ] ) ? strtolower( trim( (string) $meta[ self::META_KEYS['source_type'] ] ) ) : '';
		if ( ! in_array( $type, Source_Capture::SOURCE_TYPES, true ) ) {
			return array();
		}

		$out = array( 'source_type' => $type );
		foreach ( array( 'source', 'medium', 'campaign', 'landing_page' ) as $key ) {
			$value       = isset( $meta[ self::META_KEYS[ $key ] ] ) && is_scalar( $meta[ self::META_KEYS[ $key ] ] ) ? (string) $meta[ self::META_KEYS[ $key ] ] : '';
			$out[ $key ] = substr( trim( $value ), 0, 'landing_page' === $key ? Source_Capture::MAX_PATH_LENGTH : Source_Capture::MAX_LENGTH );
		}

		return $out;
	}

	/**
	 * Key with the highest summed revenue.
	 *
	 * @param array $totals Key => revenue.
	 * @return string
	 */
	private function dominant( array $totals ): string {
		if ( empty( $totals ) ) {
			return '';
		}
		arsort( $totals );

		return (string) array_key_first( $totals );
	}

	/**
	 * Plain-language caveats.
	 *
	 * @param array $currencies Finished per-currency results.
	 * @param bool  $truncated  Whether the read was cut short.
	 * @param int   $skipped    Orders SureCart returned without usable amounts.
	 * @return string
	 */
	private function build_note( array $currencies, bool $truncated, int $skipped ): string {
		$notes = array( 'Source: SureCart (Beta: not yet checked against a live store). Attribution is last-click as recorded by this plugin on each checkout, not Google Analytics attribution. Paid live-mode orders only (test orders skipped); refunds are subtracted from the order they belong to. Order dates follow SureCart\'s own order timestamps.' );

		$orders  = 0;
		$tracked = 0;
		$renewal = 0;
		foreach ( $currencies as $c ) {
			$orders  += $c['total_orders'];
			$tracked += $c['tracked_orders'];
			$renewal += $c['renewal_orders'];
		}
		if ( $orders > $tracked ) {
			$notes[] = sprintf(
				'%1$d%% of orders (%2$d of %3$d) have no attribution data (placed before tracking, or tracking off) and show as Not tracked.',
				(int) round( ( $orders - $tracked ) / $orders * 100 ),
				$orders - $tracked,
				$orders
			);
		}
		if ( $renewal > 0 ) {
			$notes[] = sprintf( '%d subscription renewal orders are reported separately as renewal_orders and renewal_revenue; they are not in the totals or rows because a renewal is not caused by a visit.', $renewal );
		}
		if ( count( $currencies ) > 1 ) {
			$notes[] = 'Several currencies were sold in; each is reported separately in "currencies" and is never added together. Top-level figures are for the currency with the most revenue.';
		}
		if ( $skipped > 0 ) {
			$notes[] = sprintf( '%d orders were returned by SureCart without usable amounts and are not counted.', $skipped );
		}
		if ( $truncated ) {
			$notes[] = sprintf( 'Only the first %d pages of orders were read, so totals are incomplete. Use a shorter period.', self::MAX_PAGES );
		}

		return implode( ' ', $notes );
	}

	/**
	 * Start and end timestamps of two site-time-zone dates, inclusive.
	 *
	 * @param string $start_date Y-m-d.
	 * @param string $end_date   Y-m-d.
	 * @return int[] Start, end.
	 */
	private function bounds( string $start_date, string $end_date ): array {
		$zone  = wp_timezone();
		$start = \DateTimeImmutable::createFromFormat( '!Y-m-d', $start_date, $zone );
		$end   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $end_date, $zone );

		return array(
			$start ? $start->getTimestamp() : (int) strtotime( $start_date . ' 00:00:00 UTC' ),
			$end ? $end->setTime( 23, 59, 59 )->getTimestamp() : (int) strtotime( $end_date . ' 23:59:59 UTC' ),
		);
	}

	/**
	 * The period of the same length immediately before.
	 *
	 * @param string $start_date Y-m-d.
	 * @param string $end_date   Y-m-d.
	 * @return array{0:string,1:string}
	 */
	private function previous_period( string $start_date, string $end_date ): array {
		$days     = (int) round( ( strtotime( $end_date ) - strtotime( $start_date ) ) / DAY_IN_SECONDS ) + 1;
		$prev_end = gmdate( 'Y-m-d', strtotime( $start_date . ' -1 day' ) );
		$prev_beg = gmdate( 'Y-m-d', strtotime( $prev_end . ' -' . ( max( 1, $days ) - 1 ) . ' days' ) );

		return array( $prev_beg, $prev_end );
	}

	/**
	 * Property of an object or key of an array.
	 *
	 * @param mixed  $source  Object, SureCart model or array.
	 * @param string $key     Name.
	 * @param mixed  $fallback Value when absent.
	 * @return mixed
	 */
	private function prop( $source, string $key, $fallback = null ) {
		if ( is_array( $source ) ) {
			return $source[ $key ] ?? $fallback;
		}
		if ( is_object( $source ) && isset( $source->$key ) ) {
			return $source->$key;
		}

		return $fallback;
	}

	/**
	 * Current time, for the time budget (overridable in tests).
	 *
	 * @return float
	 */
	protected function now(): float {
		return microtime( true );
	}

	/**
	 * Fetch one page of orders matching a rule tree, with the checkout expanded.
	 *
	 * @param array $rules    Rule tree.
	 * @param int   $page     Page number.
	 * @param int   $per_page Orders per page (1 to 100).
	 * @return array{rows:array,has_more:bool}
	 * @throws \RuntimeException When SureCart returns an error.
	 */
	protected function fetch_page( array $rules, int $page, int $per_page ): array {
		$result = $this->run_filter( $rules, $page, $per_page );

		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}

		$rows  = $result->data ?? array();
		$rows  = is_array( $rows ) ? array_values( $rows ) : array();
		$total = isset( $result->pagination->count ) ? (int) $result->pagination->count : 0;

		return array(
			'rows'     => $rows,
			'has_more' => count( $rows ) >= $per_page && ( 0 === $total || $page * $per_page < $total ),
		);
	}

	/**
	 * Fetch specific orders (checkout expanded), up to 100 ids.
	 *
	 * @param string[] $ids Order ids.
	 * @return array
	 * @throws \RuntimeException When SureCart returns an error.
	 */
	protected function fetch_orders_by_ids( array $ids ): array {
		$result = $this->run_by_ids( $ids );

		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}

		$rows = $result->data ?? array();

		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * The one call into SureCart's own model for a filtered order page.
	 *
	 * `Order::with( [ 'checkout' ] )->filter( $rules, [ page, per_page ] )` is the same
	 * call SureCart's own "filter-orders" ability makes (app/src/Abilities/Abilities/FilterOrders.php).
	 * It runs in-process and sends the site's stored token to the SureCart API.
	 *
	 * @param array $rules    Rule tree.
	 * @param int   $page     Page number.
	 * @param int   $per_page Orders per page.
	 * @return object|\WP_Error SureCart Collection (data, pagination) or WP_Error.
	 */
	protected function run_filter( array $rules, int $page, int $per_page ) {
		$model = \SureCart\Models\Order::with( array( 'checkout' ) );

		return $model->filter(
			$rules,
			array(
				'page'     => $page,
				'per_page' => $per_page,
			)
		);
	}

	/**
	 * The one call into SureCart's own model for orders by id.
	 *
	 * @param string[] $ids Order ids.
	 * @return object|\WP_Error SureCart Collection or WP_Error.
	 */
	protected function run_by_ids( array $ids ) {
		return \SureCart\Models\Order::where( array( 'ids' => $ids ) )->with( array( 'checkout' ) )->paginate(
			array(
				'page'     => 1,
				'per_page' => self::ID_CHUNK,
			)
		);
	}

	/**
	 * Turn a SureCart WP_Error into a short exception, and remember it briefly.
	 *
	 * @param \WP_Error $error Error from SureCart's model layer.
	 * @return void
	 * @throws \RuntimeException Always.
	 */
	private function fail( $error ): void {
		$code = (string) $error->get_error_code();
		if ( 'missing_token' === $code ) {
			$message = 'SureCart is active but not connected to a SureCart account, so its orders cannot be read. Connect it under SureCart > Settings.';
		} elseif ( 'invalid_token' === $code ) {
			$message = 'SureCart rejected the API token stored on this site. Reconnect SureCart under SureCart > Settings.';
		} else {
			$message = 'SureCart did not return orders: ' . substr( wp_strip_all_tags( (string) $error->get_error_message() ), 0, 160 );
		}

		set_transient( self::ERROR_TRANSIENT, $message, self::ERROR_TTL );

		throw new \RuntimeException( $message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Not rendered as HTML.
	}

	/**
	 * Currency shown when the period has no orders at all.
	 *
	 * @return string
	 */
	protected function default_currency(): string {
		return '';
	}
}
