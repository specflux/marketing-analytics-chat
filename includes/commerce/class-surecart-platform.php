<?php
/**
 * SureCart sales platform
 *
 * Registers the keyless "surecart" platform with the platform registry, but only
 * when SureCart 4.11 or newer is active and connected to a SureCart account.
 * SureCart orders live in SureCart's cloud, so the connection test makes one
 * small real request through SureCart's own model.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Commerce;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Registers the SureCart sales platform through `specflux_mac_platforms`.
 */
class Surecart_Platform {

	const SLUG = 'surecart';

	/**
	 * Sales reader.
	 *
	 * @var Surecart_Sales_Reader
	 */
	private $reader;

	/**
	 * Constructor.
	 *
	 * @param Surecart_Sales_Reader|null $reader Optional reader.
	 */
	public function __construct( $reader = null ) {
		$this->reader = $reader ? $reader : new Surecart_Sales_Reader();
	}

	/**
	 * Hook into the registry.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_filter( 'specflux_mac_platforms', array( $this, 'register_platform' ) );
	}

	/**
	 * Add the platform definition when SureCart is active and connected to a SureCart account.
	 *
	 * Keyless platforms always show as connected, so an unconnected SureCart is left out rather
	 * than shown as working; its abilities still explain what is missing when asked.
	 *
	 * @param array $platforms Map of slug => definition.
	 * @return array
	 */
	public function register_platform( $platforms ) {
		$platforms = is_array( $platforms ) ? $platforms : array();

		if ( ! $this->reader->available() || ! $this->reader->connected() ) {
			return $platforms;
		}

		$platforms[ self::SLUG ] = array(
			'slug'            => self::SLUG,
			'label'           => __( 'SureCart sales (Beta)', 'specflux-marketing-analytics-chat' ),
			'auth'            => 'none',
			'description'     => __( 'Beta. Shows where your SureCart sales came from, using the source this plugin records on each checkout. Orders are read through SureCart on this site, using the connection SureCart already has, so no key is needed. Only totals per channel, source, campaign and landing page are read, never customer names, emails, addresses or order numbers. Test-mode orders are skipped. Not yet checked against a live store.', 'specflux-marketing-analytics-chat' ),
			'connection_test' => array( $this, 'test_connection' ),
			'prompt_hint'     => 'This site\'s SureCart orders, read through SureCart (live-mode paid orders only, refunds subtracted, each currency reported separately and never added together). This source is in Beta: say so. Use get-sales-by-source (store "surecart") for any question about sales, revenue or "where did my sales come from", by channel, source, source / medium, campaign or landing page. Always say that attribution is last-click as recorded by this plugin, not Google Analytics attribution, and mention how many orders are "Not tracked" when the note says so. Subscription renewals are reported separately as renewal_orders and renewal_revenue. Say which store answered (the "store" field).',
		);

		return $platforms;
	}

	/**
	 * Connection test: SureCart is active, connected, and answers one order request.
	 *
	 * @return array{success:bool,message:string}
	 */
	public function test_connection() {
		if ( ! $this->reader->available() ) {
			return array(
				'success' => false,
				'message' => __( 'SureCart 4.11 or newer is not active on this site.', 'specflux-marketing-analytics-chat' ),
			);
		}

		if ( ! $this->reader->connected() ) {
			return array(
				'success' => false,
				'message' => __( 'SureCart is active but not connected to a SureCart account. Connect it under SureCart > Settings.', 'specflux-marketing-analytics-chat' ),
			);
		}

		try {
			$this->reader->ping();
		} catch ( \Throwable $e ) {
			return array(
				'success' => false,
				'message' => $e->getMessage(),
			);
		}

		return array(
			'success' => true,
			'message' => __( 'SureCart is connected. Sales are read from your SureCart orders (Beta).', 'specflux-marketing-analytics-chat' ),
		);
	}
}
